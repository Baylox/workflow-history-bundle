<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Integration\EventListener;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\EventListener\RecordTransitionListener;
use Baylox\WorkflowHistoryBundle\Exception\MissingTransactionException;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Baylox\WorkflowHistoryBundle\Tests\App\Entity\GeneratedIdSubject;
use Baylox\WorkflowHistoryBundle\Tests\App\EventListener\PayOnceSubmittedListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Workflow\WorkflowInterface;

final class RecordTransitionListenerTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private WorkflowInterface $workflow;
    private GeneratedIdSubject $subject;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $schemaTool = new SchemaTool($entityManager);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $workflow = self::getContainer()->get('test.state_machine.order');
        self::assertInstanceOf(WorkflowInterface::class, $workflow);

        $this->entityManager = $entityManager;
        $this->workflow = $workflow;
        $this->subject = new GeneratedIdSubject();
        $entityManager->persist($this->subject);
        $entityManager->flush();
        Clock::set(new MockClock('2026-01-15 10:30:00 UTC'));
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());

        parent::tearDown();
    }

    #[Test]
    public function appliedTransitionWritesExactlyOneRecord(): void
    {
        $this->entityManager->wrapInTransaction(function (): void {
            $this->workflow->apply($this->subject, 'submit', [RecordTransitionListener::COMMENT_CONTEXT_KEY => 'Ready']);
        });

        self::assertEquals([new TransitionRecord(
            workflowName: 'order',
            subjectClass: GeneratedIdSubject::class,
            subjectId: '1',
            transitionName: 'submit',
            from: ['cart'],
            to: ['review'],
            actor: null,
            occurredAt: new \DateTimeImmutable('2026-01-15 10:30:00 UTC'),
            comment: 'Ready',
        )], $this->transitionRecords());
    }

    #[Test]
    public function rolledBackTransitionLeavesNoRecord(): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        $this->workflow->apply($this->subject, 'submit');
        $recordedBeforeTheRollback = $this->recordedTransitions();

        $connection->rollBack();

        self::assertSame(['submit'], $recordedBeforeTheRollback);
        self::assertSame([], $this->recordedTransitions());
    }

    #[Test]
    public function everyTransitionOfATransactionIsRecordedInOrder(): void
    {
        $this->entityManager->wrapInTransaction(function (): void {
            $this->workflow->apply($this->subject, 'submit');
            $this->workflow->apply($this->subject, 'pay');
        });

        self::assertSame(['submit', 'pay'], $this->recordedTransitions());
    }

    #[Test]
    public function transitionAppliedByAnotherListenerIsRecordedAfterTheOneThatTriggeredIt(): void
    {
        $this->entityManager->wrapInTransaction(function (): void {
            $this->workflow->apply($this->subject, 'submit', [PayOnceSubmittedListener::CONTEXT_KEY => true]);
        });

        self::assertSame(['submit', 'pay'], $this->recordedTransitions());
    }

    #[Test]
    public function transitionAppliedOutsideOfATransactionIsNotRecorded(): void
    {
        $caught = null;

        try {
            $this->workflow->apply($this->subject, 'submit');
        } catch (\LogicException $caught) {
        }

        self::assertInstanceOf(MissingTransactionException::class, $caught);
        self::assertSame([], $this->recordedTransitions());
    }

    /**
     * @return list<string>
     */
    private function recordedTransitions(): array
    {
        return array_column($this->transitionRecords(), 'transitionName');
    }

    /**
     * @return list<TransitionRecord>
     */
    private function transitionRecords(): array
    {
        $historyRecords = $this->entityManager->getRepository(HistoryRecord::class)->findBy([], ['position' => 'ASC']);

        return array_map(static fn (HistoryRecord $historyRecord): TransitionRecord => $historyRecord->toTransitionRecord(), $historyRecords);
    }
}
