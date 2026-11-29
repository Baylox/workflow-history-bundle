<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Repository;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;

interface HistoryRecordRepositoryInterface
{
    /**
     * @return array{int, string|null} [0, null] when the chain is empty
     */
    public function lastPositionAndHash(): array;

    public function insert(HistoryRecord $historyRecord): void;

    /**
     * @template T
     *
     * @param \Closure(): T $operation
     *
     * @return T
     */
    public function transactional(\Closure $operation): mixed;

    /**
     * Must be called inside a transaction. Never blocks: false means that another transaction holds the chain.
     * Once granted, the lock is held until the outermost transaction ends and is granted again to that transaction.
     * It is always granted on a platform that cannot lock.
     */
    public function tryLockChain(): bool;
}
