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
     * Locks the chain until the transaction ends, unless another transaction holds it.
     */
    public function tryLockChain(): bool;
}
