<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Repository;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Exception\ChainConflictException;
use Baylox\WorkflowHistoryBundle\Exception\UnreadableRecordException;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HistoryRecord>
 */
final class HistoryRecordRepository extends ServiceEntityRepository implements HistoryRecordRepositoryInterface, ChainLockStoreInterface, ChainReaderInterface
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

        try {
            $this->getEntityManager()->getConnection()->insert($metadata->getTableName(), $row, $types);
        } catch (UniqueConstraintViolationException $exception) {
            throw new ChainConflictException('Position '.$historyRecord->getPosition().' of the history chain is already taken. Another writer most likely appended first: on PostgreSQL, the transaction isolation level is stricter than READ COMMITTED; on other platforms, the bundle does not lock the chain yet. Retry the whole transaction.', previous: $exception);
        }
    }

    public function transactional(\Closure $operation): mixed
    {
        return $this->getEntityManager()->getConnection()->transactional(static fn () => $operation());
    }

    public function tryLockChain(): bool
    {
        $connection = $this->getEntityManager()->getConnection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return true;
        }

        return false !== $connection->fetchOne('SELECT 1 WHERE pg_try_advisory_xact_lock(?)', [crc32($this->getClassMetadata()->getTableName())]);
    }

    public function recordsFrom(?int $position, int $limit): iterable
    {
        $metadata = $this->getClassMetadata();
        $positionColumn = $metadata->getColumnName('position');

        $query = $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->select(...$metadata->getColumnNames())
            ->from($metadata->getTableName())
            ->orderBy($positionColumn, 'ASC')
            ->setMaxResults($limit);
        if (null === $position) {
            $this->rejectRecordWithoutPosition();
        } else {
            // Bound as text, it would be greater than every integer of a SQLite column recreated without a type: the batch would be empty.
            $query->where($positionColumn.' >= :position')->setParameter('position', $position, ParameterType::INTEGER);
        }
        $rows = $query->fetchAllAssociative();

        foreach ($rows as $row) {
            yield $this->hydrate($row);
        }
    }

    /**
     * A null position sorts first or last depending on the platform: read in order, such a record could stay past the last batch.
     *
     * @throws UnreadableRecordException
     */
    private function rejectRecordWithoutPosition(): void
    {
        $metadata = $this->getClassMetadata();

        $found = $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->select('1')
            ->from($metadata->getTableName())
            ->where($metadata->getColumnName('position').' IS NULL')
            ->setMaxResults(1)
            ->fetchOne();
        if (false !== $found) {
            throw new UnreadableRecordException(0);
        }
    }

    /**
     * Bypasses the entity manager: a long chain must not fill its identity map.
     *
     * @param array<string, mixed> $row
     *
     * @throws UnreadableRecordException
     */
    private function hydrate(array $row): HistoryRecord
    {
        $metadata = $this->getClassMetadata();
        $connection = $this->getEntityManager()->getConnection();
        $historyRecord = $metadata->newInstance();
        \assert($historyRecord instanceof HistoryRecord);

        try {
            foreach ($metadata->fieldMappings as $field => $mapping) {
                $value = $connection->convertToPHPValue($row[$mapping->columnName], $mapping->type);
                $isUnexpectedNull = null === $value && true !== $mapping->nullable;
                if ($isUnexpectedNull || (\is_array($value) && !self::isListOfStrings($value))) {
                    throw $this->unreadable($row);
                }
                $metadata->setFieldValue($historyRecord, $field, $value);
            }
        } catch (ConversionException|\TypeError $exception) {
            throw $this->unreadable($row, $exception);
        }

        return $historyRecord;
    }

    /**
     * The only arrays of a record are its lists of places, which the hasher sorts as strings.
     *
     * @param array<mixed> $value
     */
    private static function isListOfStrings(array $value): bool
    {
        return array_is_list($value) && $value === array_filter($value, \is_string(...));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function unreadable(array $row, ?\Throwable $previous = null): UnreadableRecordException
    {
        /** @var int|numeric-string $position */
        $position = $row[$this->getClassMetadata()->getColumnName('position')];

        return new UnreadableRecordException((int) $position, $previous);
    }
}
