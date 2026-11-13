<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Chain;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Hashing\RecordHasherInterface;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ChainAppender
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private RecordHasherInterface $hasher,
    ) {
    }

    public function append(TransitionRecord $record): HistoryRecord
    {
        [$lastPosition, $lastHash] = $this->lastPositionAndHash();

        $historyRecord = new HistoryRecord(
            position: $lastPosition + 1,
            record: $record,
            hash: $this->hasher->hash($record, $lastHash),
            hashVersion: $this->hasher->version(),
        );
        $this->insert($historyRecord);

        return $historyRecord;
    }

    /**
     * @return array{int, string|null}
     */
    private function lastPositionAndHash(): array
    {
        $metadata = $this->entityManager->getClassMetadata(HistoryRecord::class);

        /** @var array{int|numeric-string, string}|false $last */
        $last = $this->entityManager->getConnection()->createQueryBuilder()
            ->select($metadata->getColumnName('position'), $metadata->getColumnName('hash'))
            ->from($metadata->getTableName())
            ->orderBy($metadata->getColumnName('position'), 'DESC')
            ->setMaxResults(1)
            ->fetchNumeric();
        [$position, $hash] = $last ?: [0, null];

        return [(int) $position, $hash];
    }

    private function insert(HistoryRecord $historyRecord): void
    {
        $metadata = $this->entityManager->getClassMetadata(HistoryRecord::class);

        $row = [];
        $types = [];
        foreach ($metadata->fieldMappings as $field => $mapping) {
            $row[$mapping->columnName] = $metadata->getFieldValue($historyRecord, $field);
            $types[$mapping->columnName] = $mapping->type;
        }
        $this->entityManager->getConnection()->insert($metadata->getTableName(), $row, $types);
    }
}
