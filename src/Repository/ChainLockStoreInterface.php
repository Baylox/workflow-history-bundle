<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Repository;

/**
 * @internal
 */
interface ChainLockStoreInterface
{
    /**
     * Locks the chain until the transaction ends. Returns false when another transaction holds it, or waits for it if the database cannot tell without cancelling the transaction.
     */
    public function tryLockChain(): bool;
}
