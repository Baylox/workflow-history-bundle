<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Repository;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Exception\ChainConflictException;
use Baylox\WorkflowHistoryBundle\Exception\NonStrictSqlModeException;
use Baylox\WorkflowHistoryBundle\Exception\UnreadableRecordException;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HistoryRecord>
 *
 * @internal
 */
final class HistoryRecordRepository extends ServiceEntityRepository implements HistoryRecordRepositoryInterface, ChainLockStoreInterface, ChainReaderInterface, TransactionStateInterface
{
    private const CURSOR = 'baylox_workflow_history_chain';
    private const FETCH_SIZE = 1000;
    private const INTEGER_TYPES = [Types::BIGINT, Types::SMALLINT];
    private const MYSQL_LOCK_REFUSED = [1205, 3572];
    private const WITHOUT_SNAPSHOT_ISOLATION = '/*M!110602 SET STATEMENT innodb_snapshot_isolation = OFF FOR */ ';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HistoryRecord::class);
    }

    public function lastPositionAndHash(): array
    {
        $metadata = $this->getClassMetadata();
        $connection = $this->getEntityManager()->getConnection();
        $query = $connection->createQueryBuilder()
            ->select($metadata->getColumnName('position'), $metadata->getColumnName('hash'))
            ->from($metadata->getTableName())
            ->orderBy($metadata->getColumnName('position'), 'DESC')
            ->setMaxResults(1);
        $sql = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform
            ? self::WITHOUT_SNAPSHOT_ISOLATION.$query->forUpdate()->getSQL()
            : $query->getSQL();

        /** @var array{int|numeric-string, string}|false $last */
        $last = $connection->fetchNumeric($sql);
        [$position, $hash] = $last ?: [0, null];

        return [(int) $position, $hash];
    }

    public function insert(HistoryRecord $historyRecord): void
    {
        $metadata = $this->getClassMetadata();
        $connection = $this->getEntityManager()->getConnection();
        if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::assertStrictSqlMode($connection);
        }

        $row = [];
        $types = [];
        foreach ($metadata->fieldMappings as $field => $mapping) {
            $row[$mapping->columnName] = $metadata->getFieldValue($historyRecord, $field);
            $types[$mapping->columnName] = $mapping->type;
        }

        try {
            $connection->insert($metadata->getTableName(), $row, $types);
        } catch (UniqueConstraintViolationException $exception) {
            throw new ChainConflictException('Position '.$historyRecord->getPosition().' of the history chain is already taken. Another writer most likely appended first: on PostgreSQL, the transaction isolation level is stricter than READ COMMITTED; on MySQL or MariaDB, the chain was still empty; on a platform the bundle does not support, the chain is not locked. Retry the whole transaction.', previous: $exception);
        }
    }

    public function transactional(\Closure $operation): mixed
    {
        if ($this->isTransactionActive()) {
            return $operation();
        }

        return $this->getEntityManager()->getConnection()->transactional(static fn () => $operation());
    }

    public function isTransactionActive(): bool
    {
        return $this->getEntityManager()->getConnection()->isTransactionActive();
    }

    public function tryLockChain(): bool
    {
        $connection = $this->getEntityManager()->getConnection();
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof PostgreSQLPlatform) {
            return false !== $connection->fetchOne('SELECT 1 WHERE pg_try_advisory_xact_lock(?)', [crc32($this->getClassMetadata()->getTableName())]);
        }

        if ($platform instanceof AbstractMySQLPlatform) {
            return $this->tryLockFirstRecord($connection);
        }

        $this->startWriting($connection);

        return true;
    }

    public function read(\Closure $operation): mixed
    {
        $connection = $this->getEntityManager()->getConnection();
        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return $connection->transactional(fn (): mixed => $this->readThroughCursor($connection, $operation));
        }

        $pdo = $connection->getNativeConnection();
        if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform && $pdo instanceof \PDO) {
            return self::withoutBuffer($pdo, fn (): mixed => $this->readThroughResult($connection, $operation));
        }

        return $this->readThroughResult($connection, $operation);
    }

    private static function assertStrictSqlMode(Connection $connection): void
    {
        if (!$connection->fetchOne("SELECT @@SESSION.sql_mode LIKE '%STRICT%'")) {
            throw new NonStrictSqlModeException();
        }
    }

    private function tryLockFirstRecord(Connection $connection): bool
    {
        $metadata = $this->getClassMetadata();
        $position = $metadata->getColumnName('position');
        $query = $connection->createQueryBuilder()
            ->select($position)
            ->from($metadata->getTableName())
            ->where($position.' = 1')
            ->forUpdate();
        $lock = self::WITHOUT_SNAPSHOT_ISOLATION.$query->getSQL();

        if (self::isTransactionCancelledWhenALockIsRefused($connection)) {
            $connection->fetchOne($lock);

            return true;
        }

        try {
            $connection->fetchOne($lock.' NOWAIT');
        } catch (DriverException $exception) {
            if (!\in_array($exception->getCode(), self::MYSQL_LOCK_REFUSED, true)) {
                throw $exception;
            }

            return false;
        }

        return true;
    }

    private static function isTransactionCancelledWhenALockIsRefused(Connection $connection): bool
    {
        return (bool) $connection->fetchOne('SELECT @@innodb_rollback_on_timeout');
    }

    private function startWriting(Connection $connection): void
    {
        $metadata = $this->getClassMetadata();
        $table = $metadata->getTableName();
        $columns = implode(', ', $metadata->getColumnNames());
        $connection->executeStatement('INSERT INTO '.$table.' ('.$columns.') SELECT '.$columns.' FROM '.$table.' WHERE 1 = 0');
    }

    /**
     * @template T
     *
     * @param \Closure(iterable<HistoryRecord>): T $operation
     *
     * @return T
     */
    private function readThroughCursor(Connection $connection, \Closure $operation): mixed
    {
        self::leaveSerializableIsolation($connection);
        $this->waitForOngoingMigration($connection);
        $connection->executeStatement('DECLARE '.self::CURSOR.' NO SCROLL CURSOR FOR '.$this->wholeTableQuery());
        $result = $operation($this->hydrateAll(self::fetchFromCursor($connection)));
        $connection->executeStatement('CLOSE '.self::CURSOR);

        return $result;
    }

    /**
     * @template T
     *
     * @param \Closure(iterable<HistoryRecord>): T $operation
     *
     * @return T
     */
    private function readThroughResult(Connection $connection, \Closure $operation): mixed
    {
        $rows = $connection->executeQuery($this->wholeTableQuery());
        try {
            return $operation($this->hydrateAll($rows->iterateAssociative()));
        } finally {
            $rows->free();
        }
    }

    /**
     * @template T
     *
     * @param \Closure(): T $reading
     *
     * @return T
     */
    private static function withoutBuffer(\PDO $pdo, \Closure $reading): mixed
    {
        /** @var int $attribute */
        $attribute = \constant(\PHP_VERSION_ID >= 80400 ? 'Pdo\Mysql::ATTR_USE_BUFFERED_QUERY' : 'PDO::MYSQL_ATTR_USE_BUFFERED_QUERY');
        $buffered = $pdo->getAttribute($attribute);
        $pdo->setAttribute($attribute, false);
        try {
            return $reading();
        } finally {
            $pdo->setAttribute($attribute, $buffered);
        }
    }

    private static function leaveSerializableIsolation(Connection $connection): void
    {
        if (1 === $connection->getTransactionNestingLevel() && 'serializable' === $connection->fetchOne('SHOW transaction_isolation')) {
            $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
    }

    private function waitForOngoingMigration(Connection $connection): void
    {
        $connection->executeStatement('LOCK TABLE '.$this->getClassMetadata()->getTableName().' IN ACCESS SHARE MODE');
    }

    /**
     * @return \Generator<array<string, mixed>>
     */
    private static function fetchFromCursor(Connection $connection): \Generator
    {
        do {
            $fetched = 0;
            foreach ($connection->iterateAssociative('FETCH '.self::FETCH_SIZE.' FROM '.self::CURSOR) as $row) {
                ++$fetched;
                yield $row;
            }
        } while (self::FETCH_SIZE === $fetched);
    }

    private function wholeTableQuery(): string
    {
        $metadata = $this->getClassMetadata();

        return $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->select(...$metadata->getColumnNames())
            ->from($metadata->getTableName())
            ->orderBy($metadata->getColumnName('position'), 'ASC')
            ->getSQL();
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     *
     * @return \Generator<HistoryRecord>
     *
     * @throws UnreadableRecordException
     */
    private function hydrateAll(iterable $rows): \Generator
    {
        foreach ($rows as $row) {
            yield $this->hydrate($row);
        }
    }

    /**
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
                $databaseValue = $row[$mapping->columnName];
                if (\in_array($mapping->type, self::INTEGER_TYPES, true) && !self::isInteger($databaseValue)) {
                    throw $this->unreadable($row);
                }
                $value = $connection->convertToPHPValue($databaseValue, $mapping->type);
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

    private static function isInteger(mixed $value): bool
    {
        return \is_int($value) || (\is_string($value) && (string) (int) $value === $value);
    }

    /**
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
        /** @var int|float|string|null $position */
        $position = $row[$this->getClassMetadata()->getColumnName('position')];

        return new UnreadableRecordException((int) (string) ceil((float) $position), $previous);
    }
}
