<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Chain;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Hashing\RecordHasherInterface;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Baylox\WorkflowHistoryBundle\Repository\HistoryRecordRepositoryInterface;

final readonly class ChainAppender implements ChainAppenderInterface
{
    public function __construct(
        private HistoryRecordRepositoryInterface $repository,
        private RecordHasherInterface $hasher,
    ) {
    }

    public function append(TransitionRecord $record): HistoryRecord
    {
        [$lastPosition, $lastHash] = $this->repository->lastPositionAndHash();

        $historyRecord = new HistoryRecord(
            position: $lastPosition + 1,
            record: $record,
            hash: $this->hasher->hash($record, $lastHash),
            hashVersion: $this->hasher->version(),
        );
        $this->repository->insert($historyRecord);

        return $historyRecord;
    }
}
