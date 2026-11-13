<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Repository;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HistoryRecord>
 */
final class HistoryRecordRepository extends ServiceEntityRepository implements HistoryRecordRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HistoryRecord::class);
    }

    public function lastPositionAndHash(): array
    {
        $metadata = $this->getClassMetadata();

        /** @var array{int|numeric-string, string}|false $last */
        $last = $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->select($metadata->getColumnName('position'), $metadata->getColumnName('hash'))
            ->from($metadata->getTableName())
            ->orderBy($metadata->getColumnName('position'), 'DESC')
            ->setMaxResults(1)
            ->fetchNumeric();
        [$position, $hash] = $last ?: [0, null];

        return [(int) $position, $hash];
    }

    public function insert(HistoryRecord $historyRecord): void
    {
        $metadata = $this->getClassMetadata();

        $row = [];
        $types = [];
        foreach ($metadata->fieldMappings as $field => $mapping) {
            $row[$mapping->columnName] = $metadata->getFieldValue($historyRecord, $field);
            $types[$mapping->columnName] = $mapping->type;
        }
        $this->getEntityManager()->getConnection()->insert($metadata->getTableName(), $row, $types);
    }
}
