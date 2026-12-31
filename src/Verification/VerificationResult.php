<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Verification;

/**
 * @internal
 */
final readonly class VerificationResult
{
    /**
     * @param int         $verifiedRecords number of records found intact before the fault, if any
     * @param string|null $lastHash        null when the chain is empty or broken
     */
    private function __construct(
        public int $verifiedRecords,
        public ?string $lastHash,
        public ?ChainFault $fault,
    ) {
    }

    public static function intact(int $verifiedRecords, ?string $lastHash): self
    {
        return new self($verifiedRecords, $lastHash, null);
    }

    public static function broken(int $verifiedRecords, ChainFault $fault): self
    {
        return new self($verifiedRecords, null, $fault);
    }

    public function isIntact(): bool
    {
        return null === $this->fault;
    }
}
