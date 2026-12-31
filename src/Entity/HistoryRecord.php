<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Entity;

use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;

/**
 * @final
 */
class HistoryRecord
{
    private readonly string $workflowName;
    private readonly string $subjectClass;
    private readonly string $subjectId;
    private readonly string $transitionName;
    /** @var list<string> */
    private readonly array $from;
    /** @var list<string> */
    private readonly array $to;
    private readonly ?string $actor;
    private readonly int $occurredAt;
    private readonly ?string $comment;

    /**
     * @internal
     */
    public function __construct(
        private readonly int $position,
        TransitionRecord $record,
        private readonly string $hash,
        private readonly int $hashVersion,
    ) {
        $this->workflowName = $record->workflowName;
        $this->subjectClass = $record->subjectClass;
        $this->subjectId = $record->subjectId;
        $this->transitionName = $record->transitionName;
        $this->from = $record->from;
        $this->to = $record->to;
        $this->actor = $record->actor;
        $this->occurredAt = $record->occurredAt->getTimestamp();
        $this->comment = $record->comment;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getHash(): string
    {
        return $this->hash;
    }

    public function getHashVersion(): int
    {
        return $this->hashVersion;
    }

    public function toTransitionRecord(): TransitionRecord
    {
        return new TransitionRecord(
            workflowName: $this->workflowName,
            subjectClass: $this->subjectClass,
            subjectId: $this->subjectId,
            transitionName: $this->transitionName,
            from: $this->from,
            to: $this->to,
            actor: $this->actor,
            occurredAt: new \DateTimeImmutable('@'.$this->occurredAt),
            comment: $this->comment,
        );
    }
}
