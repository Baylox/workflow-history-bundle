<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Integration;

use Baylox\WorkflowHistoryBundle\BayloxWorkflowHistoryBundle;
use Baylox\WorkflowHistoryBundle\Chain\ChainAppenderInterface;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Baylox\WorkflowHistoryBundle\Tests\App\TestKernel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

final class BundleBootTest extends KernelTestCase
{
    #[Test]
    public function kernelBootsWithTheBundleRegistered(): void
    {
        $kernel = self::bootKernel();

        self::assertInstanceOf(BayloxWorkflowHistoryBundle::class, $kernel->getBundle('BayloxWorkflowHistoryBundle'));
    }

    #[Test]
    public function appendedRecordIsSignedWithTheConfiguredSecret(): void
    {
        self::createSchema();
        $appender = self::getContainer()->get('test.baylox_workflow_history.chain_appender');
        self::assertInstanceOf(ChainAppenderInterface::class, $appender);

        $appended = $appender->append(new TransitionRecord(
            workflowName: 'order',
            subjectClass: 'App\Entity\Order',
            subjectId: '42',
            transitionName: 'pay',
            from: ['review', 'cart'],
            to: ['paid'],
            actor: 'alice',
            occurredAt: new \DateTimeImmutable('2026-01-15T10:30:00+00:00'),
            comment: 'Payé par carte / 3DS',
        ));

        self::assertSame('a1e0d7782ac6baaf537c385589b69ca511a12f1ba4f41f0a0bdbeebe1a871260', $appended->getHash());
    }

    #[Test]
    public function kernelRefusesAWorkflowThatDisablesTheCompletedEvent(): void
    {
        $kernel = new TestKernel('without_completed_event', false, static function (ContainerConfigurator $container): void {
            $container->extension('framework', ['workflows' => ['order' => ['events_to_dispatch' => ['workflow.entered']]]]);
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must not disable the "workflow.completed" event');

        $kernel->boot();
    }

    private static function createSchema(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $schemaTool = new SchemaTool($entityManager);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }
}
