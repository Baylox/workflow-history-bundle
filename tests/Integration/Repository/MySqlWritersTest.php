<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Integration\Repository;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Exception\NonStrictSqlModeException;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Baylox\WorkflowHistoryBundle\Repository\HistoryRecordRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\KernelInterface;

final class MySqlWritersTest extends KernelTestCase
{
    private const SERVER_TIMEOUT_SECONDS = 1;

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
        self::connection($this->otherKernel->getContainer()->get('doctrine'))->executeStatement('SET innodb_lock_wait_timeout = '.self::SERVER_TIMEOUT_SECONDS);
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
        $this->requireRollbackOnTimeout(false);
        $this->writer->insert(self::historyRecord(position: 1));

        $locks = $this->writer->transactional(fn (): array => [
            $this->writer->tryLockChain(),
            $this->otherWriter->transactional($this->otherWriter->tryLockChain(...)),
        ]);

        self::assertSame([true, false], $locks);
    }

    #[Test]
    public function writerLearnsAtOnceThatTheChainIsLocked(): void
    {
        $this->requireRollbackOnTimeout(false);
        $this->writer->insert(self::historyRecord(position: 1));

        $seconds = $this->writer->transactional(function (): float {
            $this->writer->tryLockChain();
            $start = microtime(true);
            $this->otherWriter->transactional($this->otherWriter->tryLockChain(...));

            return microtime(true) - $start;
        });

        self::assertLessThan(self::SERVER_TIMEOUT_SECONDS, $seconds);
    }

    #[Test]
    public function chainWhoseFirstRecordIsNotCommittedYetIsClosedToTheOtherWriters(): void
    {
        $this->requireRollbackOnTimeout(false);

        $locked = $this->writer->transactional(function (): bool {
            $this->writer->insert(self::historyRecord(position: 1));

            return $this->otherWriter->transactional($this->otherWriter->tryLockChain(...));
        });

        self::assertFalse($locked);
    }

    #[Test]
    public function writerThatWaitsForTheChainDoesNotBlockTheOneThatHoldsIt(): void
    {
        $this->requireRollbackOnTimeout(false);
        $this->writer->insert(self::historyRecord(position: 1));

        $this->writer->transactional(function (): void {
            $this->writer->tryLockChain();
            $this->otherWriter->transactional(function (): void {
                $this->otherWriter->tryLockChain();
                $this->writer->insert(self::historyRecord(position: 2));
            });
        });

        self::assertSame(2, $this->writer->count());
    }

    #[Test]
    public function refusedLockIsAnErrorWhenItCancelsTheTransaction(): void
    {
        $this->requireRollbackOnTimeout(true);
        $this->writer->insert(self::historyRecord(position: 1));

        $this->expectException(LockWaitTimeoutException::class);

        $this->writer->transactional(function (): void {
            $this->writer->tryLockChain();
            $this->otherWriter->transactional($this->otherWriter->tryLockChain(...));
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

    #[Test]
    #[DataProvider('nonStrictSqlModes')]
    public function recordIsRefusedWhenTheServerCouldShortenIt(string $sqlMode): void
    {
        self::connection(self::getContainer()->get('doctrine'))->executeStatement('SET SESSION sql_mode = ?', [$sqlMode]);

        try {
            $this->writer->insert(self::historyRecord(position: 1));
            self::fail('The record was not refused.');
        } catch (NonStrictSqlModeException) {
            self::assertSame(0, $this->writer->count());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonStrictSqlModes(): iterable
    {
        yield 'no mode' => [''];
        yield 'other modes only' => ['NO_ZERO_IN_DATE,NO_ZERO_DATE'];
    }

    #[Test]
    #[DataProvider('strictSqlModes')]
    public function recordIsAcceptedUnderEveryStrictSqlMode(string $sqlMode): void
    {
        self::connection(self::getContainer()->get('doctrine'))->executeStatement('SET SESSION sql_mode = ?', [$sqlMode]);

        $this->writer->insert(self::historyRecord(position: 1));

        self::assertSame(1, $this->writer->count());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function strictSqlModes(): iterable
    {
        yield 'transactional tables' => ['STRICT_TRANS_TABLES'];
        yield 'all tables' => ['ANSI,STRICT_ALL_TABLES'];
        yield 'without backslash escapes' => ['NO_BACKSLASH_ESCAPES,STRICT_TRANS_TABLES'];
    }

    private function requireRollbackOnTimeout(bool $enabled): void
    {
        if ($enabled !== (bool) self::connection(self::getContainer()->get('doctrine'))->fetchOne('SELECT @@innodb_rollback_on_timeout')) {
            self::markTestSkipped('Needs a server that runs '.($enabled ? 'with' : 'without').' innodb_rollback_on_timeout.');
        }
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
