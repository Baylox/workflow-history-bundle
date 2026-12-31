<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Hashing;

use Baylox\WorkflowHistoryBundle\Exception\InvalidRecordException;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;

/**
 * A released implementation must never change its output: existing chains are verified with it.
 * A new format or algorithm is a new implementation with a new version.
 *
 * @internal
 */
interface RecordHasherInterface
{
    public function version(): int;

    /**
     * @param string|null $previousHash null for the first record of a chain
     *
     * @throws InvalidRecordException when the record cannot be hashed
     */
    public function hash(TransitionRecord $record, ?string $previousHash): string;
}
