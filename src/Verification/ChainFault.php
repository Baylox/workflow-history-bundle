<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Verification;

final readonly class ChainFault
{
    public function __construct(
        public int $position,
        public FaultReason $reason,
    ) {
    }
}
