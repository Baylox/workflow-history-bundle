<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Integration\Repository;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Baylox\WorkflowHistoryBundle\Repository\HistoryRecordRepository;
use Doctrine\DBAL\Connection;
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
