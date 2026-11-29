<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Chain;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Exception\ChainLockedException;
use Baylox\WorkflowHistoryBundle\Hashing\RecordHasherInterface;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Baylox\WorkflowHistoryBundle\Repository\HistoryRecordRepositoryInterface;
use Symfony\Component\Clock\ClockInterface;

final readonly class ChainAppender implements ChainAppenderInterface
{
    public function __construct(
        private HistoryRecordRepositoryInterface $repository,
        private RecordHasherInterface $hasher,
        private ClockInterface $clock,
        private int $lockTimeoutMilliseconds,
        private int $retryDelayMilliseconds,
    ) {
    }

    public function append(TransitionRecord $record): HistoryRecord
    {
        return $this->repository->transactional(function () use ($record): HistoryRecord {
            $this->waitForTheChain();
            [$lastPosition, $lastHash] = $this->repository->lastPositionAndHash();

            $historyRecord = new HistoryRecord(
                position: $lastPosition + 1,
                record: $record,
                hash: $this->hasher->hash($record, $lastHash),
                hashVersion: $this->hasher->version(),
            );
            $this->repository->insert($historyRecord);

            return $historyRecord;
        });
    }

    private function waitForTheChain(): void
    {
        $deadline = $this->currentMilliseconds() + $this->lockTimeoutMilliseconds;

        while (!$this->repository->tryLockChain()) {
            $remainingMilliseconds = $deadline - $this->currentMilliseconds();
            if ($remainingMilliseconds <= 0) {
                throw new ChainLockedException('The history chain is still locked by another writer after '.$this->lockTimeoutMilliseconds.' milliseconds.');
            }
            $this->clock->sleep(min($this->retryDelayMilliseconds, $remainingMilliseconds) / 1000);
        }
    }

    private function currentMilliseconds(): int
    {
        return (int) $this->clock->now()->format('Uv');
    }
}
