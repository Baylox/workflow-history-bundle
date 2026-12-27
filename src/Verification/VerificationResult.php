<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Verification;

final readonly class VerificationResult
{
    /**
     * @param int $verifiedRecords number of records found intact before the fault, if any
     */
    private function __construct(
        public int $verifiedRecords,
        public ?ChainFault $fault,
    ) {
    }

    public static function intact(int $verifiedRecords): self
    {
        return new self($verifiedRecords, null);
    }

    public static function broken(int $verifiedRecords, ChainFault $fault): self
    {
        return new self($verifiedRecords, $fault);
    }

    public function isIntact(): bool
    {
        return null === $this->fault;
    }
}
