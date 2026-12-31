<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Chain;

use Baylox\WorkflowHistoryBundle\Exception\ChainLockedException;

/**
 * @internal
 */
interface ChainLockInterface
{
    /**
     * @throws ChainLockedException when another writer still holds the chain once the timeout has elapsed
     */
    public function acquire(): void;
}
