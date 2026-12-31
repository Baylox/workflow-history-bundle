<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Verification;

/**
 * @internal
 */
final readonly class ChainFault
{
    /**
     * @param int|null $position null when the expected hash is missing
     */
    public function __construct(
        public ?int $position,
        public FaultReason $reason,
    ) {
    }
}
