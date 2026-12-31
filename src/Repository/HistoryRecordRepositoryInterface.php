<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Repository;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Exception\ChainConflictException;
use Baylox\WorkflowHistoryBundle\Exception\NonStrictSqlModeException;

/**
 * @internal
 */
interface HistoryRecordRepositoryInterface
{
    /**
     * @return array{int, string|null} [0, null] when the chain is empty
     */
    public function lastPositionAndHash(): array;

    /**
     * @throws ChainConflictException    when another writer already appended a record at this position
     * @throws NonStrictSqlModeException when MySQL or MariaDB could store another value than the one that was hashed
     */
    public function insert(HistoryRecord $historyRecord): void;

    /**
     * @template T
     *
     * @param \Closure(): T $operation
     *
     * @return T
     */
    public function transactional(\Closure $operation): mixed;
}
