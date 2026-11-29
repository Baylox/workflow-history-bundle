<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Chain;

use Baylox\WorkflowHistoryBundle\Exception\ChainLockedException;
use Baylox\WorkflowHistoryBundle\Repository\HistoryRecordRepositoryInterface;
use Symfony\Component\Clock\ClockInterface;

final readonly class ChainLock implements ChainLockInterface
{
    public function __construct(
        private HistoryRecordRepositoryInterface $repository,
        private ClockInterface $clock,
        private int $timeoutMilliseconds,
        private int $retryDelayMilliseconds,
    ) {
    }

    public function acquire(): void
    {
        $deadline = $this->currentMilliseconds() + $this->timeoutMilliseconds;

        while (!$this->repository->tryLockChain()) {
            $remainingMilliseconds = $deadline - $this->currentMilliseconds();
            if ($remainingMilliseconds <= 0) {
                throw new ChainLockedException('The history chain is still locked by another writer after '.$this->timeoutMilliseconds.' milliseconds.');
            }
            $this->clock->sleep(min($this->retryDelayMilliseconds, $remainingMilliseconds) / 1000);
        }
    }

    private function currentMilliseconds(): int
    {
        return (int) $this->clock->now()->format('Uv');
    }
}
