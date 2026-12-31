<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Verification;

use Baylox\WorkflowHistoryBundle\Exception\InvalidArgumentException;

/**
 * @internal
 */
interface ChainVerifierInterface
{
    /**
     * Reads the chain in order of position and stops at the first faulty record.
     *
     * @param string|null $expectedHash a hash the chain must still contain, to detect that its latest records were deleted
     *
     * @throws InvalidArgumentException when the expected hash is malformed
     */
    public function verify(?string $expectedHash = null): VerificationResult;
}
