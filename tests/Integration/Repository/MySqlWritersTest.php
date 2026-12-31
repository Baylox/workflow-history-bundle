<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Integration\Repository;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Baylox\WorkflowHistoryBundle\Repository\HistoryRecordRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\KernelInterface;

final class MySqlWritersTest extends KernelTestCase
{
    private KernelInterface $otherKernel;
    private HistoryRecordRepository $writer;
    private HistoryRecordRepository $otherWriter;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        if (!$entityManager->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('Needs MySQL or MariaDB.');
        }
        $schemaTool = new SchemaTool($entityManager);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->otherKernel = self::createKernel();
        $this->otherKernel->boot();
        $this->writer = self::repository(self::getContainer()->get('doctrine'));
        $this->otherWriter = self::repository($this->otherKernel->getContainer()->get('doctrine'));
        self::connection($this->otherKernel->getContainer()->get('doctrine'))->executeStatement('SET innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        if (isset($this->otherKernel)) {
            $this->otherKernel->shutdown();
        }

        parent::tearDown();
    }

    #[Test]
    public function lockedChainIsClosedToTheOtherWriters(): void
    {
        $this->writer->insert(self::historyRecord(position: 1));

        $this->expectException(LockWaitTimeoutException::class);

        $this->writer->transactional(function (): void {
            $this->writer->tryLockChain();
            $this->otherWriter->tryLockChain();
        });
    }

    #[Test]
    public function chainIsLockedThroughItsFirstRecord(): void
    {
        $this->writer->insert(self::historyRecord(position: 1));
        $this->writer->insert(self::historyRecord(position: 2));

        $freePositions = $this->writer->transactional(function (): array {
            $this->writer->tryLockChain();

            return self::connection($this->otherKernel->getContainer()->get('doctrine'))->fetchFirstColumn('SELECT position FROM baylox_workflow_history ORDER BY position FOR UPDATE SKIP LOCKED');
        });

        self::assertEquals([2], $freePositions);
    }

    #[Test]
    public function chainIsOpenAgainOnceTheTransactionEnds(): void
    {
        $this->writer->insert(self::historyRecord(position: 1));
        $this->writer->transactional($this->writer->tryLockChain(...));

        $locked = $this->otherWriter->transactional($this->otherWriter->tryLockChain(...));

        self::assertTrue($locked);
    }

    #[Test]
    public function emptyChainCanBeLocked(): void
    {
        $locked = $this->writer->transactional($this->writer->tryLockChain(...));

        self::assertTrue($locked);
    }

    #[Test]
    public function endOfTheChainIsUpToDateAfterAnEarlierReadUnderRepeatableRead(): void
    {
        $this->writer->insert(self::historyRecord(position: 1));

        $last = $this->writer->transactional(function (): array {
            $this->writer->count();
            $this->otherWriter->insert(self::historyRecord(position: 2));

            return $this->writer->lastPositionAndHash();
        });

        self::assertSame(2, $last[0]);
    }

    #[Test]
    public function chainCanBeLockedAfterAnEarlierReadUnderRepeatableRead(): void
    {
        $locked = $this->writer->transactional(function (): bool {
            $this->writer->count();
            $this->otherWriter->insert(self::historyRecord(position: 1));

            return $this->writer->tryLockChain();
        });

        self::assertTrue($locked);
    }

    private static function repository(?object $registry): HistoryRecordRepository
    {
        self::assertInstanceOf(ManagerRegistry::class, $registry);

        return new HistoryRecordRepository($registry);
    }

    private static function connection(?object $registry): Connection
    {
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $connection = $registry->getConnection();
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private static function historyRecord(int $position): HistoryRecord
    {
        $record = new TransitionRecord(
            workflowName: 'order',
            subjectClass: 'App\Entity\Order',
            subjectId: '42',
            transitionName: 'pay',
            from: ['review'],
            to: ['paid'],
            actor: null,
            occurredAt: new \DateTimeImmutable('2026-01-15T10:30:00+00:00'),
            comment: null,
        );

        return new HistoryRecord(position: $position, record: $record, hash: str_repeat('ab', 32), hashVersion: 1);
    }
}
