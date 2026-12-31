<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Record;

use Baylox\WorkflowHistoryBundle\Exception\InvalidRecordException;

final readonly class TransitionRecord
{
    /**
     * @internal
     *
     * @param list<string> $from
     * @param list<string> $to
     *
     * @throws InvalidRecordException when the places are not lists of strings, or when a text contains a null byte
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
        self::assertNoNullByte('workflow name', $workflowName);
        self::assertNoNullByte('subject class', $subjectClass);
        self::assertNoNullByte('subject identifier', $subjectId);
        self::assertNoNullByte('transition name', $transitionName);
        self::assertNoNullByte('actor', $actor);
        self::assertNoNullByte('comment', $comment);
    }

    /**
     * @param array<mixed> $places
     */
    private static function assertListOfStrings(string $field, array $places): void
    {
        if (!array_is_list($places) || $places !== array_filter($places, \is_string(...))) {
            throw new InvalidRecordException('The "'.$field.'" places of a record must be a list of strings.');
        }
    }

    private static function assertNoNullByte(string $field, ?string $text): void
    {
        if (str_contains($text ?? '', "\0")) {
            throw new InvalidRecordException('The '.$field.' of a record cannot contain a null byte: PostgreSQL would store only the text before it.');
        }
    }
}
