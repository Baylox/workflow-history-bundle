<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Unit\EventListener;

use Baylox\WorkflowHistoryBundle\Actor\ActorResolverInterface;
use Baylox\WorkflowHistoryBundle\Chain\ChainAppenderInterface;
use Baylox\WorkflowHistoryBundle\EventListener\RecordTransitionListener;
use Baylox\WorkflowHistoryBundle\Exception\InvalidArgumentException;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Baylox\WorkflowHistoryBundle\Repository\TransactionStateInterface;
use Baylox\WorkflowHistoryBundle\Subject\SubjectIdentifierInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\Transition;
use Symfony\Component\Workflow\WorkflowInterface;

final class RecordTransitionListenerTest extends TestCase
{
    /**
     * @param array<string, string|null> $context
     */
    #[Test]
    #[DataProvider('comments')]
    public function appliedTransitionIsAppendedToTheChain(array $context, ?string $expectedComment): void
    {
        $chainAppender = $this->createMock(ChainAppenderInterface::class);
        $chainAppender->expects(self::once())->method('append')->with(new TransitionRecord(
            workflowName: 'order',
            subjectClass: \stdClass::class,
            subjectId: '42',
            transitionName: 'pay',
            from: ['cart', 'review'],
            to: ['paid'],
            actor: 'alice',
            occurredAt: new \DateTimeImmutable('2026-01-15 10:30:00 UTC'),
            comment: $expectedComment,
        ));

        self::createListener($chainAppender)(self::completedEvent($context));
    }

    /**
     * @return iterable<string, array{array<string, string|null>, string|null}>
     */
    public static function comments(): iterable
    {
        yield 'comment in the context' => [['workflow_history_comment' => 'Paid by card'], 'Paid by card'];
        yield 'comment left empty' => [['workflow_history_comment' => null], null];
        yield 'no comment' => [['comment' => 'of the application'], null];
    }

    #[Test]
    public function commentThatIsNotAStringIsRefused(): void
    {
        $chainAppender = $this->createMock(ChainAppenderInterface::class);
        $chainAppender->expects(self::never())->method('append');

        $this->expectExceptionObject(new InvalidArgumentException('The "workflow_history_comment" of the context of a transition must be a string, "array" given.'));

        self::createListener($chainAppender)(self::completedEvent(['workflow_history_comment' => ['Paid by card']]));
    }

    #[Test]
    public function actorWithAnEmptyNameIsRecordedAsNull(): void
    {
        $chainAppender = $this->createMock(ChainAppenderInterface::class);
        $chainAppender->expects(self::once())->method('append')->with(self::callback(static fn (TransitionRecord $record): bool => null === $record->actor));

        self::createListener($chainAppender, actor: '')(self::completedEvent([]));
    }

    private static function createListener(ChainAppenderInterface $chainAppender, string $actor = 'alice'): RecordTransitionListener
    {
        $transactionState = self::createStub(TransactionStateInterface::class);
        $transactionState->method('isTransactionActive')->willReturn(true);
        $subjectIdentifier = self::createStub(SubjectIdentifierInterface::class);
        $subjectIdentifier->method('identify')->willReturn([\stdClass::class, '42']);
        $actorResolver = self::createStub(ActorResolverInterface::class);
        $actorResolver->method('resolve')->willReturn($actor);

        return new RecordTransitionListener($transactionState, $subjectIdentifier, $actorResolver, new MockClock('2026-01-15 10:30:00 UTC'), $chainAppender);
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function completedEvent(array $context): CompletedEvent
    {
        $workflow = self::createStub(WorkflowInterface::class);
        $workflow->method('getName')->willReturn('order');

        return new CompletedEvent(new \stdClass(), new Marking(['paid' => 1]), new Transition('pay', ['cart', 'review'], 'paid'), $workflow, $context);
    }
}
