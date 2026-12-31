<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Verification;

/**
 * @internal
 */
enum FaultReason: string
{
    case AlteredRecord = 'altered_record';
    case InvalidPosition = 'invalid_position';
    case MissingExpectedHash = 'missing_expected_hash';
    case MissingRecord = 'missing_record';
    case RepeatedPosition = 'repeated_position';
    case UnknownHashVersion = 'unknown_hash_version';
    case UnreadableRecord = 'unreadable_record';

    public function description(): string
    {
        return match ($this) {
            self::AlteredRecord => 'the record or its hash was altered',
            self::InvalidPosition => 'the position is below 1',
            self::MissingExpectedHash => 'no record has the expected hash',
            self::MissingRecord => 'the record is missing',
            self::RepeatedPosition => 'the position appears more than once',
            self::UnknownHashVersion => 'no hasher is registered for the hash version of the record',
            self::UnreadableRecord => 'the record cannot be read',
        };
    }
}
