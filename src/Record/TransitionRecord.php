<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Record;

use Baylox\WorkflowHistoryBundle\Exception\InvalidRecordException;

final readonly class TransitionRecord
{
    /**
     * @param list<string> $from
     * @param list<string> $to
     *
     * @throws InvalidRecordException when the places are not lists of strings
     */
    public function __construct(
        public string $workflowName,
        public string $subjectClass,
        public string $subjectId,
        public string $transitionName,
        public array $from,
        public array $to,
        public ?string $actor,
        public \DateTimeImmutable $occurredAt,
        public ?string $comment,
    ) {
        self::assertListOfStrings('from', $from);
        self::assertListOfStrings('to', $to);
    }

    /**
     * An appended record is never corrected: invalid places would leave the chain unverifiable for good.
     *
     * @param array<mixed> $places
     */
    private static function assertListOfStrings(string $field, array $places): void
    {
        if (!array_is_list($places) || $places !== array_filter($places, \is_string(...))) {
            throw new InvalidRecordException('The "'.$field.'" places of a record must be a list of strings.');
        }
    }
}
