<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Integration\Chain;

use Baylox\WorkflowHistoryBundle\Chain\ChainAppender;
use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Exception\InvalidRecordException;
use Baylox\WorkflowHistoryBundle\Hashing\HmacSha256RecordHasher;
use Baylox\WorkflowHistoryBundle\Hashing\RecordHasherInterface;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ChainAppenderTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private HmacSha256RecordHasher $hasher;
    private ChainAppender $appender;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $schemaTool = new SchemaTool($entityManager);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->entityManager = $entityManager;
        $this->hasher = new HmacSha256RecordHasher('test-key');
        $this->appender = new ChainAppender($entityManager, $this->hasher);
    }

    #[Test]
    public function firstRecordStartsTheChainAtPositionOne(): void
    {
        $appended = $this->appender->append(self::record());

        self::assertSame(1, $appended->getPosition());
        self::assertSame($this->hasher->hash(self::record(), null), $appended->getHash());
    }

    #[Test]
    public function eachRecordIsChainedToTheLastOne(): void
    {
        $this->appender->append(self::record());
        $second = $this->appender->append(self::record());

        $third = $this->appender->append(self::record());

        self::assertSame(3, $third->getPosition());
        self::assertSame($this->hasher->hash(self::record(), $second->getHash()), $third->getHash());
    }

    #[Test]
    public function recordCarriesTheVersionOfItsHasher(): void
    {
        $hasher = self::createStub(RecordHasherInterface::class);
        $hasher->method('version')->willReturn(2);
        $hasher->method('hash')->willReturn(str_repeat('ab', 32));
        $appender = new ChainAppender($this->entityManager, $hasher);

        $appended = $appender->append(self::record());

        self::assertSame(2, $appended->getHashVersion());
    }

    #[Test]
    public function recordIsStoredAsReturned(): void
    {
        $appended = $this->appender->append(self::record());

        $stored = $this->entityManager->find(HistoryRecord::class, 1);
        self::assertEquals($appended, $stored);
    }

    #[Test]
    public function recordIsUndoneWithTheSurroundingTransaction(): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        $this->appender->append(self::record());

        $connection->rollBack();

        self::assertSame(0, $this->countStoredRecords());
    }

    #[Test]
    public function appendingDoesNotFlushTheEntityManager(): void
    {
        $pendingEntity = new HistoryRecord(position: 99, record: self::record(), hash: str_repeat('ab', 32), hashVersion: 1);
        $this->entityManager->persist($pendingEntity);

        $this->appender->append(self::record());

        self::assertSame(1, $this->countStoredRecords());
    }

    #[Test]
    public function nothingIsWrittenWhenTheRecordCannotBeHashed(): void
    {
        $record = self::record(comment: "\xFF");

        try {
            $this->appender->append($record);
            self::fail('A record that is not valid UTF-8 must be refused.');
        } catch (InvalidRecordException) {
        }

        self::assertSame(0, $this->countStoredRecords());
    }

    private function countStoredRecords(): int
    {
        return $this->entityManager->getRepository(HistoryRecord::class)->count();
    }

    private static function record(?string $comment = 'Payé par carte / 3DS'): TransitionRecord
    {
        return new TransitionRecord(
            workflowName: 'order',
            subjectClass: 'App\Entity\Order',
            subjectId: '42',
            transitionName: 'pay',
            from: ['review', 'cart'],
            to: ['paid'],
            actor: 'alice',
            occurredAt: new \DateTimeImmutable('2026-01-15T10:30:00+00:00'),
            comment: $comment,
        );
    }
}
