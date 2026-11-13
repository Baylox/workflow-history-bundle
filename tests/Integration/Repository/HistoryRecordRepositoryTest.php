<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Integration\Repository;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Baylox\WorkflowHistoryBundle\Repository\HistoryRecordRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class HistoryRecordRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private HistoryRecordRepository $repository;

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
