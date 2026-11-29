<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Repository;

interface ChainLockStoreInterface
{
    /**
     * Locks the chain until the transaction ends, unless another transaction holds it.
     */
    public function tryLockChain(): bool;
}
