<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Chain;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Hashing\RecordHasherInterface;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Baylox\WorkflowHistoryBundle\Repository\HistoryRecordRepositoryInterface;

/**
 * @internal
 */
final readonly class ChainAppender implements ChainAppenderInterface
{
    public function __construct(
        private HistoryRecordRepositoryInterface $repository,
        private RecordHasherInterface $hasher,
        private ChainLockInterface $lock,
    ) {
    }

    public function append(TransitionRecord $record): HistoryRecord
    {
        return $this->repository->transactional(fn (): HistoryRecord => $this->appendToLockedChain($record));
    }

    private function appendToLockedChain(TransitionRecord $record): HistoryRecord
    {
        $this->lock->acquire();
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
