<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Integration\Entity;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Hashing\HmacSha256RecordHasher;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\DefaultTypedFieldMapper;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\SchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\NullAdapter;

final class HistoryRecordTest extends KernelTestCase
{
    private const LARGEST_32_BIT_INTEGER = 2_147_483_647;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $schemaTool = new SchemaTool($entityManager);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->entityManager = $entityManager;
    }

    #[Test]
    public function mappingIsValid(): void
    {
        $validator = new SchemaValidator($this->entityManager);

        $errors = $validator->validateMapping();

        self::assertSame([], $errors);
    }

    #[Test]
    public function tableAndColumnNamesDoNotDependOnTheNamingStrategy(): void
    {
        $metadata = $this->entityManager->getClassMetadata(HistoryRecord::class);

        self::assertSame('baylox_workflow_history', $metadata->getTableName());
        self::assertEqualsCanonicalizing([
            'position',
            'workflow_name',
            'subject_class',
            'subject_id',
            'transition_name',
            'from_places',
            'to_places',
            'actor',
            'occurred_at',
            'comment',
            'hash',
            'hash_version',
        ], $metadata->getColumnNames());
    }

    #[Test]
    public function columnTypesDoNotDependOnTheTypedFieldMapper(): void
    {
        $configuration = clone $this->entityManager->getConfiguration();
        $configuration->setMetadataCache(new NullAdapter());
        $configuration->setTypedFieldMapper(new DefaultTypedFieldMapper(['array' => 'simple_array', 'int' => 'string', 'string' => 'text']));
        $entityManager = new EntityManager($this->entityManager->getConnection(), $configuration);

        $metadata = $entityManager->getClassMetadata(HistoryRecord::class);

        self::assertSame([
            'workflowName' => 'string',
            'subjectClass' => 'string',
            'subjectId' => 'string',
            'transitionName' => 'string',
            'from' => 'json',
            'to' => 'json',
            'actor' => 'text',
            'occurredAt' => 'bigint',
            'comment' => 'text',
            'hash' => 'string',
            'hashVersion' => 'smallint',
            'position' => 'bigint',
        ], array_combine($metadata->getFieldNames(), array_map($metadata->getTypeOfField(...), $metadata->getFieldNames())));
    }

    #[Test]
    public function subjectIsIndexed(): void
    {
        $metadata = $this->entityManager->getClassMetadata(HistoryRecord::class);

        self::assertSame(
            ['baylox_workflow_history_subject_idx' => ['columns' => ['subject_class', 'subject_id']]],
            $metadata->table['indexes'] ?? [],
        );
    }

    #[Test]
    public function createdTableNeedsNoMigration(): void
    {
        $validator = new SchemaValidator($this->entityManager);

        $changes = implode("\n", $validator->getUpdateSchemaList());

        self::assertStringNotContainsString('baylox_workflow_history', $changes);
    }

    #[Test]
    #[DataProvider('records')]
    public function recordIsReadBackIdentically(TransitionRecord $record): void
    {
        $this->save(new HistoryRecord(position: 7, record: $record, hash: str_repeat('ab', 32), hashVersion: 1));

        $reloaded = $this->reload(7);

        self::assertSame(7, $reloaded->getPosition());
        self::assertSame(str_repeat('ab', 32), $reloaded->getHash());
        self::assertSame(1, $reloaded->getHashVersion());
        $reloadedRecord = $reloaded->toTransitionRecord();
        self::assertSame($record->workflowName, $reloadedRecord->workflowName);
        self::assertSame($record->subjectClass, $reloadedRecord->subjectClass);
        self::assertSame($record->subjectId, $reloadedRecord->subjectId);
        self::assertSame($record->transitionName, $reloadedRecord->transitionName);
        self::assertSame($record->from, $reloadedRecord->from);
        self::assertSame($record->to, $reloadedRecord->to);
        self::assertSame($record->actor, $reloadedRecord->actor);
        self::assertSame($record->occurredAt->getTimestamp(), $reloadedRecord->occurredAt->getTimestamp());
        self::assertSame($record->comment, $reloadedRecord->comment);
    }

    /**
     * @return iterable<string, array{TransitionRecord}>
     */
    public static function records(): iterable
    {
        yield 'every field set' => [self::record()];
        yield 'no actor and no comment' => [self::record(actor: null, comment: null)];
    }

    #[Test]
    public function hashOfAReloadedRecordIsUnchanged(): void
    {
        $hasher = new HmacSha256RecordHasher(str_repeat('k', 32));
        $record = self::record(occurredAt: new \DateTimeImmutable('2026-01-15T11:30:00.123456+01:00'));
        $hash = $hasher->hash($record, null);
        $this->save(new HistoryRecord(position: 1, record: $record, hash: $hash, hashVersion: $hasher->version()));

        $reloaded = $this->reload(1);

        self::assertSame($hash, $hasher->hash($reloaded->toTransitionRecord(), null));
    }

    #[Test]
    public function occurredAtIsNotLimitedToThirtyTwoBits(): void
    {
        $record = self::record(occurredAt: new \DateTimeImmutable('2038-01-19T03:14:08+00:00'));
        $this->save(new HistoryRecord(position: 1, record: $record, hash: str_repeat('ab', 32), hashVersion: 1));

        $reloaded = $this->reload(1);

        self::assertSame(self::LARGEST_32_BIT_INTEGER + 1, $reloaded->toTransitionRecord()->occurredAt->getTimestamp());
    }

    #[Test]
    public function positionIsNotLimitedToThirtyTwoBits(): void
    {
        $this->save(new HistoryRecord(position: self::LARGEST_32_BIT_INTEGER + 1, record: self::record(), hash: str_repeat('ab', 32), hashVersion: 1));

        $reloaded = $this->reload(self::LARGEST_32_BIT_INTEGER + 1);

        self::assertSame(self::LARGEST_32_BIT_INTEGER + 1, $reloaded->getPosition());
    }

    #[Test]
    public function commentIsNotLimitedTo255Characters(): void
    {
        $comment = str_repeat('a', 256);
        $this->save(new HistoryRecord(position: 1, record: self::record(comment: $comment), hash: str_repeat('ab', 32), hashVersion: 1));

        $reloaded = $this->reload(1);

        self::assertSame($comment, $reloaded->toTransitionRecord()->comment);
    }

    #[Test]
    public function twoRecordsCannotShareAPosition(): void
    {
        $this->save(new HistoryRecord(position: 1, record: self::record(), hash: str_repeat('ab', 32), hashVersion: 1));

        $this->expectException(UniqueConstraintViolationException::class);

        $this->save(new HistoryRecord(position: 1, record: self::record(), hash: str_repeat('cd', 32), hashVersion: 1));
    }

    #[Test]
    public function doctrineNeverUpdatesARecord(): void
    {
        $metadata = $this->entityManager->getClassMetadata(HistoryRecord::class);

        self::assertTrue($metadata->isReadOnly);
    }

    private function save(HistoryRecord $historyRecord): void
    {
        $this->entityManager->persist($historyRecord);
        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    private function reload(int $position): HistoryRecord
    {
        $historyRecord = $this->entityManager->find(HistoryRecord::class, $position);
        self::assertInstanceOf(HistoryRecord::class, $historyRecord);

        return $historyRecord;
    }

    private static function record(
        ?string $actor = 'alice',
        \DateTimeImmutable $occurredAt = new \DateTimeImmutable('2026-01-15T10:30:00+00:00'),
        ?string $comment = 'Payé par carte / 3DS',
    ): TransitionRecord {
        return new TransitionRecord(
            workflowName: 'order',
            subjectClass: 'App\Entity\Order',
            subjectId: '42',
            transitionName: 'pay',
            from: ['review', 'cart'],
            to: ['paid'],
            actor: $actor,
            occurredAt: $occurredAt,
            comment: $comment,
        );
    }
}
