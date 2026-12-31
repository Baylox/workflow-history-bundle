<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Hashing;

use Baylox\WorkflowHistoryBundle\Exception\InvalidArgumentException;
use Baylox\WorkflowHistoryBundle\Exception\InvalidRecordException;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;

/**
 * @internal
 */
final readonly class HmacSha256RecordHasher implements RecordHasherInterface
{
    public const MINIMUM_KEY_BYTES = 32;
    private const VERSION = 1;
    private const GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    public function __construct(
        #[\SensitiveParameter] private string $key,
    ) {
        if (\strlen($key) < self::MINIMUM_KEY_BYTES) {
            throw new InvalidArgumentException('The HMAC key must be at least '.self::MINIMUM_KEY_BYTES.' bytes long, for instance the output of bin2hex(random_bytes(32)).');
        }
    }

    public function version(): int
    {
        return self::VERSION;
    }

    public function hash(TransitionRecord $record, ?string $previousHash): string
    {
        return hash_hmac('sha256', ($previousHash ?? self::GENESIS_HASH)."\n".$this->canonicalize($record), $this->key);
    }

    private function canonicalize(TransitionRecord $record): string
    {
        $from = $record->from;
        sort($from, \SORT_STRING);
        $to = $record->to;
        sort($to, \SORT_STRING);

        try {
            return json_encode([ // key order is part of the format
                'actor' => $record->actor,
                'comment' => $record->comment,
                'from' => $from,
                'occurred_at' => $record->occurredAt->getTimestamp(),
                'subject_class' => $record->subjectClass,
                'subject_id' => $record->subjectId,
                'to' => $to,
                'transition' => $record->transitionName,
                'workflow' => $record->workflowName,
            ], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidRecordException('The record cannot be hashed: its text is not valid UTF-8.', previous: $e);
        }
    }
}
