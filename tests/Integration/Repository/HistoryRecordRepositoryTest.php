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
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\KernelInterface;

final class HistoryRecordRepositoryTest extends KernelTestCase
{
    /** SQLSTATE of PostgreSQL. */
    private const INVALID_TEXT_REPRESENTATION = '22P02';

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
        $this->entityManager->getConnection()->executeStatement('DROP TABLE IF EXISTS baylox_workflow_history');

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
        self::assertSame('Position 2 of the history chain is already taken. Another writer most likely appended first: on PostgreSQL, the transaction isolation level is stricter than READ COMMITTED; on other platforms, the bundle does not lock the chain yet. Retry the whole transaction.', $caught->getMessage());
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
    public function recordsFromAPositionAreReadInOrderUpToTheLimit(): void
    {
        foreach ([4, 2, 5, 1, 3] as $position) {
            $this->repository->insert(self::historyRecord(position: $position, hash: str_repeat((string) $position, 64)));
        }

        $records = iterator_to_array($this->repository->recordsFrom(2, 3), false);

        self::assertEquals([
            self::historyRecord(position: 2, hash: str_repeat('2', 64)),
            self::historyRecord(position: 3, hash: str_repeat('3', 64)),
            self::historyRecord(position: 4, hash: str_repeat('4', 64)),
        ], $records);
    }

    #[Test]
    public function firstBatchStartsAtTheLowestPositionWhateverItIs(): void
    {
        foreach ([1, -3, 0, 2] as $position) {
            $this->repository->insert(self::historyRecord(position: $position));
        }

        $positions = array_map(static fn (HistoryRecord $record): int => $record->getPosition(), iterator_to_array($this->repository->recordsFrom(null, 3), false));

        self::assertSame([-3, 0, 1], $positions);
    }

    #[Test]
    #[TestWith([2, false], 'batch shorter than the chain')]
    #[TestWith([3, false], 'batch as long as the chain')]
    #[TestWith([10, false], 'batch longer than the chain')]
    #[TestWith([2, true], 'values fetched as strings')]
    public function recordWithoutAPositionIsReportedBeforeAnyOtherIsRead(int $limit, bool $valuesFetchedAsStrings): void
    {
        foreach ([1, 2, 3] as $position) {
            $this->repository->insert(self::historyRecord(position: $position));
        }
        $this->recreateTableFrom('SELECT * FROM baylox_workflow_history');
        $this->entityManager->getConnection()->executeStatement('UPDATE baylox_workflow_history SET position = NULL WHERE position = 3');
        self::fetchValuesAsStrings($this->entityManager->getConnection(), $valuesFetchedAsStrings);
        $read = [];
        $caught = null;

        try {
            foreach ($this->repository->recordsFrom(null, $limit) as $record) {
                $read[] = $record->getPosition();
            }
        } catch (UnreadableRecordException $caught) {
        }

        self::assertSame([], $read);
        self::assertInstanceOf(ExceptionInterface::class, $caught);
        self::assertSame(0, $caught->position);
        self::assertSame('The record at position 0 of the history chain cannot be read.', $caught->getMessage());
    }

    #[Test]
    public function nextBatchIsReadFromAPositionColumnWithoutADeclaredType(): void
    {
        foreach ([1, 2, 3] as $position) {
            $this->repository->insert(self::historyRecord(position: $position));
        }
        $this->recreateTableFrom('SELECT workflow_name, subject_class, subject_id, transition_name, from_places, to_places, actor, occurred_at, comment, hash, hash_version, +position AS position FROM baylox_workflow_history');

        $positions = array_map(static fn (HistoryRecord $record): int => $record->getPosition(), iterator_to_array($this->repository->recordsFrom(2, 10), false));

        self::assertSame([2, 3], $positions);
    }

    #[Test]
    public function nothingIsReadPastTheLastPosition(): void
    {
        $this->repository->insert(self::historyRecord(position: 1));

        $records = iterator_to_array($this->repository->recordsFrom(2, 10), false);

        self::assertSame([], $records);
    }

    #[Test]
    #[DataProvider('fetchModes')]
    public function readRecordIsTheOneThatWasInserted(bool $valuesFetchedAsStrings): void
    {
        $historyRecord = self::historyRecord(position: 1);
        $this->repository->insert($historyRecord);
        self::fetchValuesAsStrings($this->entityManager->getConnection(), $valuesFetchedAsStrings);

        $records = iterator_to_array($this->repository->recordsFrom(null, 10), false);

        self::assertEquals([$historyRecord], $records);
        self::assertSame(1, $records[0]->getPosition());
    }

    #[Test]
    #[TestWith([null])]
    #[TestWith([''])]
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

        [$read] = iterator_to_array($this->repository->recordsFrom(null, 10), false);

        self::assertSame($text, $read->toTransitionRecord()->actor);
        self::assertSame($text, $read->toTransitionRecord()->comment);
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

        iterator_to_array($this->repository->recordsFrom(null, 10), false);
    }

    #[Test]
    public function readingDoesNotLoadTheRecordsIntoTheEntityManager(): void
    {
        $this->repository->insert(self::historyRecord(position: 1));

        iterator_to_array($this->repository->recordsFrom(null, 10), false);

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
            foreach ($this->repository->recordsFrom(null, 10) as $record) {
                $read[] = $record->getPosition();
            }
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
     * The copy has neither the primary key nor the NOT NULL constraints of the table.
     */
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
            if (self::INVALID_TEXT_REPRESENTATION !== $exception->getSQLState()) {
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

    private function otherWriter(): HistoryRecordRepository
    {
        if (!$this->entityManager->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('The chain is only locked on PostgreSQL.');
        }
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
