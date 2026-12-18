<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Unit\Chain;

use Baylox\WorkflowHistoryBundle\Chain\ChainLock;
use Baylox\WorkflowHistoryBundle\Exception\ChainLockedException;
use Baylox\WorkflowHistoryBundle\Exception\ExceptionInterface;
use Baylox\WorkflowHistoryBundle\Exception\InvalidArgumentException;
use Baylox\WorkflowHistoryBundle\Repository\ChainLockStoreInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ChainLockTest extends TestCase
{
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-01-15T10:30:00.980+00:00');
    }

    #[Test]
    #[DataProvider('releases')]
    public function writerWaitsOnlyUntilTheChainIsReleased(int $lockedForMilliseconds, int $retryDelayMilliseconds, int $timeoutMilliseconds, int $expectedWaitMilliseconds): void
    {
        $startedAt = $this->clock->now();
        $lock = $this->createLock($lockedForMilliseconds, $retryDelayMilliseconds, $timeoutMilliseconds);

        $lock->acquire();

        self::assertEquals($startedAt->modify('+'.$expectedWaitMilliseconds.' milliseconds'), $this->clock->now());
    }

    /**
     * @return iterable<string, array{int, int, int, int}>
     */
    public static function releases(): iterable
    {
        yield 'free from the start' => [0, 10, 50, 0];
        yield 'free without any timeout' => [0, 10, 0, 0];
        yield 'retried every millisecond' => [3, 1, 50, 3];
        yield 'released before the timeout' => [30, 10, 50, 30];
        yield 'released between two retries' => [25, 20, 50, 40];
        yield 'released at the timeout, sooner than the next retry' => [50, 20, 50, 50];
        yield 'released before a longer timeout' => [70, 10, 100, 70];
        yield 'released before a timeout shorter than the retry delay' => [5, 20, 10, 10];
    }

    /**
     * @param class-string<\Throwable> $expectedException
     */
    #[Test]
    #[DataProvider('failures')]
    public function writerGivesUpOnceTheTimeoutHasElapsed(string $expectedException): void
    {
        $lock = $this->createLock(lockedForMilliseconds: 60, timeoutMilliseconds: 40);

        $this->expectException($expectedException);
        $this->expectExceptionMessage('The history chain is still locked by another writer after 40 milliseconds.');

        $lock->acquire();
    }

    /**
     * @return iterable<string, array{class-string<\Throwable>}>
     */
    public static function failures(): iterable
    {
        yield 'its own exception' => [ChainLockedException::class];
        yield 'a bundle exception' => [ExceptionInterface::class];
    }

    #[Test]
    public function waitNeverExceedsTheTimeout(): void
    {
        $startedAt = $this->clock->now();
        $lock = $this->createLock(lockedForMilliseconds: 60);

        try {
            $lock->acquire();
        } catch (ChainLockedException) {
        }

        self::assertEquals($startedAt->modify('+50 milliseconds'), $this->clock->now());
    }

    #[Test]
    #[DataProvider('durationsBelowTheirMinimum')]
    public function lockDurationsBelowTheirMinimumAreRejected(int $timeoutMilliseconds, int $retryDelayMilliseconds, string $expectedMessage): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        new ChainLock(self::createStub(ChainLockStoreInterface::class), $this->clock, $timeoutMilliseconds, $retryDelayMilliseconds);
    }

    /**
     * @return iterable<string, array{int, int, string}>
     */
    public static function durationsBelowTheirMinimum(): iterable
    {
        yield 'negative timeout' => [-1, 10, 'The lock timeout must be greater than or equal to 0, -1 given.'];
        yield 'retry delay of zero' => [50, 0, 'The lock retry delay must be greater than or equal to 1, 0 given.'];
    }

    private function createLock(int $lockedForMilliseconds, int $retryDelayMilliseconds = 10, int $timeoutMilliseconds = 50): ChainLock
    {
        $releasedAt = $this->clock->now()->modify('+'.$lockedForMilliseconds.' milliseconds');
        $store = self::createStub(ChainLockStoreInterface::class);
        $store->method('tryLockChain')->willReturnCallback(fn (): bool => $this->clock->now() >= $releasedAt);

        return new ChainLock($store, $this->clock, $timeoutMilliseconds, $retryDelayMilliseconds);
    }
}
