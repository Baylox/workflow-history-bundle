<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Record;

final readonly class TransitionRecord
{
    /**
     * @param list<string> $from
     * @param list<string> $to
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
    }
}
