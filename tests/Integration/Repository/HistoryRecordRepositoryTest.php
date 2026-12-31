<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Integration\Repository;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Exception\ChainConflictException;
use Baylox\WorkflowHistoryBundle\Exception\ExceptionInterface;
use Baylox\WorkflowHistoryBundle\Exception\UnreadableRecordException;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Baylox\WorkflowHistoryBundle\Repository\HistoryRecordRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\KernelInterface;

final class HistoryRecordRepositoryTest extends KernelTestCase
{
    /** SQLSTATE of PostgreSQL, MySQL and MariaDB. */
    private const INVALID_JSON = ['22P02', '22032', '23000'];

    private EntityManagerInterface $entityManager;
    private HistoryRecordRepository $repository;
    private ?KernelInterface $otherKernel = null;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $schemaTool = new SchemaTool($entityManager);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);

        $this->entityManager = $entityManager;
        $this->repository = new HistoryRecordRepository($registry);
    }

    protected function tearDown(): void
    {
        $this->otherKernel?->shutdown();

        parent::tearDown();
    }

    #[Test]
    public function emptyChainEndsAtPositionZeroWithoutHash(): void
    {
        $last = $this->repository->lastPositionAndHash();

        self::assertSame([0, null], $last);
    }

    #[Test]
    public function lastPositionAndHashAreThoseOfTheHighestPosition(): void
    {
        $this->repository->insert(self::historyRecord(position: 2, hash: str_repeat('bb', 32)));
        $this->repository->insert(self::historyRecord(position: 3, hash: str_repeat('cc', 32)));
        $this->repository->insert(self::historyRecord(position: 1, hash: str_repeat('aa', 32)));

        $last = $this->repository->lastPositionAndHash();

        self::assertSame([3, str_repeat('cc', 32)], $last);
    }

    #[Test]
    public function insertedRecordIsReadBackIdentically(): void
    {
        $historyRecord = self::historyRecord(position: 1);

        $this->repository->insert($historyRecord);

        $stored = $this->entityManager->find(HistoryRecord::class, 1);
        self::assertEquals($historyRecord, $stored);
    }

    #[Test]
    public function takenPositionIsRefusedWithItsLikelyCauses(): void
    {
        $first = self::historyRecord(position: 2, hash: str_repeat('aa', 32));
        $this->repository->insert($first);
        $caught = null;

        try {
            $this->repository->insert(self::historyRecord(position: 2, hash: str_repeat('bb', 32)));
        } catch (ChainConflictException $caught) {
        }

        self::assertInstanceOf(ExceptionInterface::class, $caught);
        self::assertSame('Position 2 of the history chain is already taken. Another writer most likely appended first: on PostgreSQL, the transaction isolation level is stricter than READ COMMITTED; on MySQL or MariaDB, the chain was still empty; on a platform the bundle does not support, the chain is not locked. Retry the whole transaction.', $caught->getMessage());
        self::assertInstanceOf(UniqueConstraintViolationException::class, $caught->getPrevious());
        $this->entityManager->clear();
        self::assertEquals($first, $this->entityManager->find(HistoryRecord::class, 2));
    }

    /**
     * @param class-string<\Throwable> $expectedException
     */
    #[Test]
    #[DataProvider('otherFailures')]
    public function otherDatabaseFailuresAreNotDisguisedAsAConflict(string $sabotage, string $expectedException): void
    {
        $connection = $this->entityManager->getConnection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform && str_contains($sabotage, 'NOT NULL')) {
            self::markTestSkipped('Only run on PostgreSQL: SQLite cannot add a NOT NULL column without a default value.');
        }
        $connection->executeStatement($sabotage);

        $this->expectException($expectedException);

        $this->repository->insert(self::historyRecord(position: 1));
    }

    /**
     * @return iterable<string, array{string, class-string<\Throwable>}>
     */
    public static function otherFailures(): iterable
    {
        yield 'missing table' => ['DROP TABLE baylox_workflow_history', TableNotFoundException::class];
        yield 'column the record does not fill' => ['ALTER TABLE baylox_workflow_history ADD extra INTEGER NOT NULL', NotNullConstraintViolationException::class];
    }

    #[Test]
    public function writerThatWaitedUnderRepeatableReadIsToldWhyItsInsertFailed(): void
    {
        $failure = $this->raceWithAWriterThatReadTheChainBeforeWaiting('REPEATABLE READ');

        self::assertInstanceOf(ChainConflictException::class, $failure);
        self::assertInstanceOf(UniqueConstraintViolationException::class, $failure->getPrevious());
    }

    #[Test]
    public function serializationFailureIsLeftForTheApplicationToRetry(): void
    {
        $failure = $this->raceWithAWriterThatReadTheChainBeforeWaiting('SERIALIZABLE');

        self::assertInstanceOf(DeadlockException::class, $failure);
    }

    #[Test]
    public function insertIsUndoneWithTheSurroundingTransaction(): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        $this->repository->insert(self::historyRecord(position: 1));

        $connection->rollBack();

        self::assertSame(0, $this->repository->count());
    }

    #[Test]
    public function insertingDoesNotFlushTheEntityManager(): void
    {
        $pendingEntity = self::historyRecord(position: 99);
        $this->entityManager->persist($pendingEntity);

        $this->repository->insert(self::historyRecord(position: 1));

        self::assertSame(1, $this->repository->count());
    }

    #[Test]
    public function operationResultIsReturnedOnceItsTransactionIsCommitted(): void
    {
        $result = $this->repository->transactional(function (): string {
            $this->repository->insert(self::historyRecord(position: 1));

            return 'result';
        });

        self::assertSame('result', $result);
        self::assertFalse($this->entityManager->getConnection()->isTransactionActive());
        self::assertSame(1, $this->repository->count());
    }

    #[Test]
    public function operationJoinsTheTransactionThatIsAlreadyOpen(): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        $nestingLevel = $this->repository->transactional($connection->getTransactionNestingLevel(...));

        $connection->rollBack();
        self::assertSame(1, $nestingLevel);
    }

    #[Test]
    public function operationDoesNotReceiveTheConnection(): void
    {
        $arguments = $this->repository->transactional(static fn (mixed ...$arguments): array => $arguments);

        self::assertCount(0, $arguments);
    }

    #[Test]
    public function failedOperationLeavesNothingInTheChain(): void
    {
        $failure = new \RuntimeException('Operation failed.');
        $caught = null;

        try {
            $this->repository->transactional(function () use ($failure): never {
                $this->repository->insert(self::historyRecord(position: 1));

                throw $failure;
            });
        } catch (\RuntimeException $caught) {
        }

        self::assertSame($failure, $caught);
        self::assertSame(0, $this->repository->count());
    }

    #[Test]
    public function transactionDoesNotFlushTheEntityManager(): void
    {
        $pendingEntity = self::historyRecord(position: 99);
        $this->entityManager->persist($pendingEntity);

        $this->repository->transactional(fn () => $this->repository->insert(self::historyRecord(position: 1)));

        self::assertSame(1, $this->repository->count());
    }

    #[Test]
    public function chainCanBeLockedInsideATransaction(): void
    {
        $locked = $this->repository->transactional($this->repository->tryLockChain(...));

        self::assertTrue($locked);
    }

    #[Test]
    public function chainIsLockedAgainByTheTransactionThatAlreadyHoldsIt(): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        $first = $this->repository->transactional($this->repository->tryLockChain(...));
        $second = $this->repository->transactional($this->repository->tryLockChain(...));

        $connection->rollBack();
        self::assertSame([true, true], [$first, $second]);
    }

    #[Test]
    #[DataProvider('fetchModes')]
    public function chainIsLockedByOneTransactionAtATime(bool $valuesFetchedAsStrings): void
    {
        $otherWriter = $this->otherWriter();
        self::fetchValuesAsStrings($this->entityManager->getConnection(), $valuesFetchedAsStrings);
        self::fetchValuesAsStrings($this->otherConnection(), $valuesFetchedAsStrings);

        $locks = $this->repository->transactional(fn (): array => [
            $this->repository->tryLockChain(),
            $otherWriter->transactional($otherWriter->tryLockChain(...)),
        ]);

        self::assertSame([true, false], $locks);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function fetchModes(): iterable
    {
        yield 'values fetched with their type' => [false];
        yield 'values fetched as strings' => [true];
    }

    #[Test]
    public function chainStaysLockedUntilTheSurroundingTransactionEnds(): void
    {
        $otherWriter = $this->otherWriter();
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        $this->repository->transactional($this->repository->tryLockChain(...));

        $lockedByTheOtherWriter = $otherWriter->transactional($otherWriter->tryLockChain(...));

        $connection->rollBack();
        self::assertFalse($lockedByTheOtherWriter);
    }

    /**
     * @param \Closure(Connection): mixed $endTransaction
     */
    #[Test]
    #[DataProvider('transactionEndings')]
    public function chainIsReleasedWhenTheTransactionEnds(\Closure $endTransaction): void
    {
        $otherWriter = $this->otherWriter();
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        $locked = $this->repository->tryLockChain();

        $endTransaction($connection);

        self::assertTrue($locked);
        self::assertTrue($otherWriter->transactional($otherWriter->tryLockChain(...)));
    }

    /**
     * @return iterable<string, array{\Closure(Connection): mixed}>
     */
    public static function transactionEndings(): iterable
    {
        yield 'commit' => [static fn (Connection $connection) => $connection->commit()];
        yield 'rollback' => [static fn (Connection $connection) => $connection->rollBack()];
    }

    #[Test]
    public function wholeTableIsReadInOrderOfPosition(): void
    {
        foreach ([4, -3, 0, 2] as $position) {
            $this->repository->insert(self::historyRecord(position: $position, hash: str_repeat((string) abs($position), 64)));
        }

        $records = $this->readRecords();

        self::assertEquals([
            self::historyRecord(position: -3, hash: str_repeat('3', 64)),
            self::historyRecord(position: 0, hash: str_repeat('0', 64)),
            self::historyRecord(position: 2, hash: str_repeat('2', 64)),
            self::historyRecord(position: 4, hash: str_repeat('4', 64)),
        ], $records);
    }

    #[Test]
    public function chainIsReadAsItWasWhenTheReadingStarted(): void
    {
        $this->otherWriter();
        $otherConnection = $this->otherConnection();
        $otherConnection->executeStatement("SET lock_timeout = '1s'");
        $this->insertRecords(1500);

        $actors = $this->repository->read(static function (iterable $records) use ($otherConnection): array {
            $actors = [];
            foreach ($records as $record) {
                if ([] === $actors) {
                    $otherConnection->executeStatement("UPDATE baylox_workflow_history SET actor = 'mallory' WHERE position = 1500");
                    $otherConnection->executeStatement('DELETE FROM baylox_workflow_history WHERE position = 1400');
                }
                $actors[] = $record->toTransitionRecord()->actor;
            }

            return $actors;
        });

        self::assertSame(array_fill(0, 1500, 'alice'), $actors);
    }

    #[Test]
    public function tableRewrittenWhileTheReadingWaitsUnderRepeatableReadIsReadEntirely(): void
    {
        $this->skipUnlessPostgreSQL();
        $this->insertRecords(3);
        $this->entityManager->getConnection()->executeStatement("SET default_transaction_isolation = 'repeatable read'");
        $rewriting = $this->rewriteTableOnceAnotherSessionWaitsForIt();

        $records = $this->readRecords();

        self::assertSame(0, pclose($rewriting));
        self::assertSame([1, 2, 3], self::positions($records));
    }

    #[Test]
    public function readingLeavesTheSerializableLevelInItsOwnTransactionOnly(): void
    {
        $this->skipUnlessPostgreSQL();
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement("SET default_transaction_isolation = 'serializable'");
        $isolationLevel = static fn (): mixed => $connection->fetchOne('SHOW transaction_isolation');

        $ownLevel = $this->repository->read($isolationLevel);
        $surroundingLevel = $connection->transactional(function () use ($isolationLevel): mixed {
            $this->repository->count();

            return $this->repository->read($isolationLevel);
        });

        self::assertSame('repeatable read', $ownLevel);
        self::assertSame('serializable', $surroundingLevel);
    }

    #[Test]
    public function readingLeavesTheSurroundingTransactionUsable(): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        $this->insertRecords(2);

        $firstPosition = $this->repository->read(self::firstPosition(...));
        $records = $this->readRecords();
        $connection->commit();

        self::assertSame(1, $firstPosition);
        self::assertSame([1, 2], self::positions($records));
        self::assertSame(2, $this->repository->count());
    }

    #[Test]
    public function readingThatFailsReleasesTheTable(): void
    {
        $this->insertRecords(2);
        $connection = $this->entityManager->getConnection();
        $unfinished = null;
        $caught = null;

        try {
            $this->repository->read(static function (iterable $records) use (&$unfinished): never {
                $unfinished = $records;

                throw new \RuntimeException('Failure at position '.self::firstPosition($records));
            });
        } catch (\RuntimeException $caught) {
        }
        $connection->executeStatement('DROP TABLE baylox_workflow_history');

        self::assertSame('Failure at position 1', $caught->getMessage());
        self::assertFalse($connection->isTransactionActive());
        self::assertFalse($connection->createSchemaManager()->tablesExist(['baylox_workflow_history']));
    }

    #[Test]
    public function failureOfTheDatabaseIsNotTakenForTheEndOfTheChain(): void
    {
        $connection = $this->entityManager->getConnection();
        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform || $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('Only run on SQLite.');
        }
        $this->insertRecords(3);
        $connection->executeStatement('CREATE TEMPORARY VIEW baylox_workflow_history AS SELECT * FROM main.baylox_workflow_history WHERE position < 3 OR json(hash)');

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('malformed JSON');

        $this->readRecords();
    }

    #[Test]
    public function recordsAreNotHeldTogetherInPhpMemory(): void
    {
        $this->insertRecords(8);
        $this->entityManager->getConnection()->executeStatement('UPDATE baylox_workflow_history SET comment = ?', [str_repeat('x', 2 ** 20)]);
        memory_reset_peak_usage();
        $memoryBefore = memory_get_usage();

        $count = $this->repository->read(static fn (iterable $records): int => iterator_count($records));

        self::assertSame(8, $count);
        self::assertLessThan(4 * 2 ** 20, memory_get_peak_usage() - $memoryBefore);
    }

    #[Test]
    public function recordWithoutAPositionIsReported(): void
    {
        $this->insertRecords(3);
        $this->recreateTableFrom('SELECT '.self::columnsWith('position', 'NULLIF(position, 3)').' FROM baylox_workflow_history');

        $this->expectException(UnreadableRecordException::class);
        $this->expectExceptionMessage('The record at position 0 of the history chain cannot be read.');

        $this->readRecords();
    }

    #[Test]
    #[DataProvider('valuesThatAreNotIntegers')]
    public function valueThatIsNotAnExactIntegerIsReported(string $column, string $type, string $value, int $reportedPosition): void
    {
        $this->insertRecords(1);
        $connection = $this->entityManager->getConnection();
        if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $type = ['TEXT' => 'CHAR', 'DOUBLE PRECISION' => 'DOUBLE'][$type];
        }
        $this->recreateTableFrom('SELECT '.self::columnsWith($column, 'CAST('.$column.' AS '.$type.')').' FROM baylox_workflow_history');
        $connection->executeStatement('UPDATE baylox_workflow_history SET '.$column.' = '.$value);

        $this->expectException(UnreadableRecordException::class);
        $this->expectExceptionMessage('The record at position '.$reportedPosition.' of the history chain cannot be read.');

        $this->readRecords();
    }

    /**
     * @return iterable<string, array{string, string, string, int}>
     */
    public static function valuesThatAreNotIntegers(): iterable
    {
        yield 'position padded with zeros' => ['position', 'TEXT', "'01'", 1];
        yield 'position between two integers' => ['position', 'DOUBLE PRECISION', '1.5', 2];
        yield 'position beyond the integers' => ['position', 'DOUBLE PRECISION', '1e30', \PHP_INT_MAX];
        yield 'date followed by text' => ['occurred_at', 'TEXT', "'1768473000x'", 1];
        yield 'hash version with decimals' => ['hash_version', 'DOUBLE PRECISION', '1.5', 1];
    }

    #[Test]
    #[DataProvider('fetchModes')]
    public function readRecordIsTheOneThatWasInserted(bool $valuesFetchedAsStrings): void
    {
        $historyRecord = self::historyRecord(position: 1);
        $this->repository->insert($historyRecord);
        self::fetchValuesAsStrings($this->entityManager->getConnection(), $valuesFetchedAsStrings);

        $records = $this->readRecords();

        self::assertEquals([$historyRecord], $records);
        self::assertSame(1, $records[0]->getPosition());
    }

    #[Test]
    #[DataProvider('optionalTexts')]
    public function optionalTextIsReadBackExactly(?string $text): void
    {
        $record = new TransitionRecord(
            workflowName: 'order',
            subjectClass: 'App\Entity\Order',
            subjectId: '42',
            transitionName: 'pay',
            from: ['cart'],
            to: ['paid'],
            actor: $text,
            occurredAt: new \DateTimeImmutable('2026-01-15T10:30:00+00:00'),
            comment: $text,
        );
        $this->repository->insert(new HistoryRecord(1, $record, str_repeat('ab', 32), 1));

        [$read] = $this->readRecords();

        self::assertSame($text, $read->toTransitionRecord()->actor);
        self::assertSame($text, $read->toTransitionRecord()->comment);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function optionalTexts(): iterable
    {
        yield 'no text' => [null];
        yield 'empty text' => [''];
        yield 'text longer than 255 characters' => [str_repeat('é', 300)];
    }

    #[Test]
    #[DataProvider('fetchModes')]
    public function unreadableRecordIsReportedWhateverTheFetchMode(bool $valuesFetchedAsStrings): void
    {
        $this->repository->insert(self::historyRecord(position: 1));
        $this->corruptFromPlacesOfPosition(1, '"cart"');
        self::fetchValuesAsStrings($this->entityManager->getConnection(), $valuesFetchedAsStrings);

        $this->expectException(UnreadableRecordException::class);
        $this->expectExceptionMessage('The record at position 1 of the history chain cannot be read.');

        $this->readRecords();
    }

    #[Test]
    public function readingDoesNotLoadTheRecordsIntoTheEntityManager(): void
    {
        $this->repository->insert(self::historyRecord(position: 1));

        $this->readRecords();

        self::assertSame([], $this->entityManager->getUnitOfWork()->getIdentityMap());
    }

    #[Test]
    #[DataProvider('unreadableValues')]
    public function unreadableRecordIsReportedAfterTheRecordsBeforeIt(string $fromPlaces): void
    {
        $this->repository->insert(self::historyRecord(position: 1));
        $this->repository->insert(self::historyRecord(position: 2));
        $this->repository->insert(self::historyRecord(position: 3));
        $this->corruptFromPlacesOfPosition(2, $fromPlaces);
        $read = [];
        $caught = null;

        try {
            $this->repository->read(static function (iterable $records) use (&$read): void {
                foreach ($records as $record) {
                    $read[] = $record->getPosition();
                }
            });
        } catch (UnreadableRecordException $caught) {
        }

        self::assertSame([1], $read);
        self::assertInstanceOf(ExceptionInterface::class, $caught);
        self::assertSame(2, $caught->position);
        self::assertSame('The record at position 2 of the history chain cannot be read.', $caught->getMessage());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableValues(): iterable
    {
        yield 'invalid JSON' => ['not json'];
        yield 'JSON that is not a list' => ['"cart"'];
        yield 'list of lists' => ['[["cart"], "review"]'];
        yield 'list of numbers' => ['[1, 2]'];
        yield 'list mixing strings and numbers' => ['["cart", 1]'];
        yield 'JSON null' => ['null'];
        yield 'empty string' => [''];
        yield 'JSON object' => ['{"place": "cart"}'];
    }

    /**
     * @return list<HistoryRecord>
     */
    private function readRecords(): array
    {
        return $this->repository->read(static fn (iterable $records): array => iterator_to_array($records, false));
    }

    /**
     * @param iterable<HistoryRecord> $records
     */
    private static function firstPosition(iterable $records): ?int
    {
        foreach ($records as $record) {
            return $record->getPosition();
        }

        return null;
    }

    /**
     * @param list<HistoryRecord> $records
     *
     * @return list<int>
     */
    private static function positions(array $records): array
    {
        return array_map(static fn (HistoryRecord $record): int => $record->getPosition(), $records);
    }

    private function insertRecords(int $count): void
    {
        $this->repository->transactional(function () use ($count): void {
            foreach (range(1, $count) as $position) {
                $this->repository->insert(self::historyRecord(position: $position));
            }
        });
    }

    /**
     * @return resource
     */
    private function rewriteTableOnceAnotherSessionWaitsForIt()
    {
        $script = <<<'PHP'
            require $argv[1];
            $connection = Doctrine\DBAL\DriverManager::getConnection((new Doctrine\DBAL\Tools\DsnParser(['postgresql' => 'pdo_pgsql']))->parse(getenv('DATABASE_URL')));
            $connection->beginTransaction();
            $connection->executeStatement('ALTER TABLE baylox_workflow_history ALTER COLUMN hash_version TYPE INTEGER');
            echo "rewritten\n";
            $deadline = time() + 10;
            while (false === $connection->fetchOne('SELECT 1 FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY (pg_blocking_pids(pid))')) {
                time() < $deadline || exit(1);
                usleep(10000);
            }
            $connection->commit();
            PHP;
        $process = popen(implode(' ', array_map(escapeshellarg(...), [\PHP_BINARY, '-r', $script, '--', \dirname(__DIR__, 3).'/vendor/autoload.php'])), 'r');
        self::assertIsResource($process);
        self::assertSame("rewritten\n", fgets($process));

        return $process;
    }

    private static function columnsWith(string $column, string $expression): string
    {
        return str_replace($column, $expression.' AS '.$column, 'position, workflow_name, subject_class, subject_id, transition_name, from_places, to_places, actor, occurred_at, comment, hash, hash_version');
    }

    private function recreateTableFrom(string $select): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('CREATE TABLE recreated AS '.$select);
        $connection->executeStatement('DROP TABLE baylox_workflow_history');
        $connection->executeStatement('ALTER TABLE recreated RENAME TO baylox_workflow_history');
    }

    private function corruptFromPlacesOfPosition(int $position, string $fromPlaces): void
    {
        try {
            $this->entityManager->getConnection()->executeStatement('UPDATE baylox_workflow_history SET from_places = ? WHERE position = ?', [$fromPlaces, $position]);
        } catch (DriverException $exception) {
            if (!\in_array($exception->getSQLState(), self::INVALID_JSON, true)) {
                throw $exception;
            }
            self::markTestSkipped('The database refuses this value itself: '.$exception->getMessage());
        }
    }

    private function raceWithAWriterThatReadTheChainBeforeWaiting(string $isolationLevel): ?\Throwable
    {
        $otherWriter = $this->otherWriter();
        $otherConnection = $this->otherConnection();
        $connection = $this->entityManager->getConnection();

        try {
            $otherWriter->transactional(function () use ($otherWriter, $otherConnection, $connection, $isolationLevel): void {
                $otherConnection->executeStatement('SET TRANSACTION ISOLATION LEVEL '.$isolationLevel);
                $connection->beginTransaction();
                $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL '.$isolationLevel);
                $this->repository->tryLockChain();
                $otherWriter->tryLockChain();
                self::appendTo($this->repository);
                $connection->commit();
                $otherWriter->tryLockChain();
                self::appendTo($otherWriter);
            });
        } catch (\Throwable $failure) {
            return $failure;
        }

        return null;
    }

    private static function appendTo(HistoryRecordRepository $writer): void
    {
        [$lastPosition] = $writer->lastPositionAndHash();
        $writer->insert(self::historyRecord(position: $lastPosition + 1));
    }

    private function skipUnlessPostgreSQL(): void
    {
        if (!$this->entityManager->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('Only run on PostgreSQL.');
        }
    }

    private function otherWriter(): HistoryRecordRepository
    {
        $this->skipUnlessPostgreSQL();
        $this->otherKernel = self::createKernel();
        $this->otherKernel->boot();
        $registry = $this->otherKernel->getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);

        return new HistoryRecordRepository($registry);
    }

    private function otherConnection(): Connection
    {
        $connection = $this->otherKernel?->getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private static function fetchValuesAsStrings(Connection $connection, bool $asStrings): void
    {
        $pdo = $connection->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);
        $pdo->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, $asStrings);
    }

    private static function historyRecord(int $position, ?string $hash = null): HistoryRecord
    {
        $record = new TransitionRecord(
            workflowName: 'order',
            subjectClass: 'App\Entity\Order',
            subjectId: '42',
            transitionName: 'pay',
            from: ['review', 'cart'],
            to: ['paid'],
            actor: 'alice',
            occurredAt: new \DateTimeImmutable('2026-01-15T10:30:00+00:00'),
            comment: 'Payé par carte / 3DS',
        );

        return new HistoryRecord(position: $position, record: $record, hash: $hash ?? str_repeat('ab', 32), hashVersion: 1);
    }
}
