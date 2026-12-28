<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Verification;

interface ChainVerifierInterface
{
    /**
     * Reads the chain in order of position and stops at the first faulty record.
     *
     * @param string|null $expectedHash a hash the chain must still contain, to detect that its latest records were deleted
     */
    public function verify(?string $expectedHash = null): VerificationResult;
}
