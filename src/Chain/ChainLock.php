<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Chain;

use Baylox\WorkflowHistoryBundle\Exception\ChainLockedException;
use Baylox\WorkflowHistoryBundle\Exception\InvalidArgumentException;
use Baylox\WorkflowHistoryBundle\Repository\ChainLockStoreInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * @internal
 */
final readonly class ChainLock implements ChainLockInterface
{
    public const MINIMUM_TIMEOUT_MILLISECONDS = 0;
    public const MINIMUM_RETRY_DELAY_MILLISECONDS = 1;

    public function __construct(
        private ChainLockStoreInterface $store,
        private ClockInterface $clock,
        private int $timeoutMilliseconds,
        private int $retryDelayMilliseconds,
    ) {
        if ($timeoutMilliseconds < self::MINIMUM_TIMEOUT_MILLISECONDS) {
            throw new InvalidArgumentException('The lock timeout must be greater than or equal to '.self::MINIMUM_TIMEOUT_MILLISECONDS.', '.$timeoutMilliseconds.' given.');
        }
        if ($retryDelayMilliseconds < self::MINIMUM_RETRY_DELAY_MILLISECONDS) {
            throw new InvalidArgumentException('The lock retry delay must be greater than or equal to '.self::MINIMUM_RETRY_DELAY_MILLISECONDS.', '.$retryDelayMilliseconds.' given.');
        }
    }

    public function acquire(): void
    {
        $deadline = $this->currentMilliseconds() + $this->timeoutMilliseconds;

        while (!$this->store->tryLockChain()) {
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
