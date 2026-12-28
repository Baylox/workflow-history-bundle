<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Verification;

interface ChainVerifierInterface
{
    /**
     * Reads the chain in order of position and stops at the first faulty record.
     */
    public function verify(): VerificationResult;
}
