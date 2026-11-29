<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Unit\Chain;

use Baylox\WorkflowHistoryBundle\Chain\ChainAppender;
use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Exception\ChainLockedException;
use Baylox\WorkflowHistoryBundle\Exception\ExceptionInterface;
use Baylox\WorkflowHistoryBundle\Exception\InvalidRecordException;
use Baylox\WorkflowHistoryBundle\Hashing\HmacSha256RecordHasher;
use Baylox\WorkflowHistoryBundle\Hashing\RecordHasherInterface;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Baylox\WorkflowHistoryBundle\Repository\HistoryRecordRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ChainAppenderTest extends TestCase
{
    private HmacSha256RecordHasher $hasher;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->hasher = new HmacSha256RecordHasher('test-key');
        $this->clock = new MockClock('2026-01-15T10:30:00.980+00:00');
    }

    #[Test]
    #[DataProvider('chains')]
    public function recordContinuesTheChain(int $lastPosition, ?string $lastHash, int $expectedPosition): void
    {
        $repository = self::createStub(HistoryRecordRepositoryInterface::class);
        $this->chain($repository, $lastPosition, $lastHash);
        $appender = $this->appender($repository);

        $appended = $appender->append(self::record());

        self::assertSame($expectedPosition, $appended->getPosition());
        self::assertSame($this->hasher->hash(self::record(), $lastHash), $appended->getHash());
    }

    /**
     * @return iterable<string, array{int, string|null, int}>
     */
    public static function chains(): iterable
    {
        yield 'empty chain' => [0, null, 1];
        yield 'chain of seven records' => [7, str_repeat('ab', 32), 8];
    }

    #[Test]
    public function recordCarriesTheVersionOfItsHasher(): void
    {
        $repository = self::createStub(HistoryRecordRepositoryInterface::class);
        $this->chain($repository);
        $hasher = self::createStub(RecordHasherInterface::class);
        $hasher->method('version')->willReturn(2);
        $hasher->method('hash')->willReturn(str_repeat('ab', 32));
        $appender = $this->appender($repository, $hasher);

        $appended = $appender->append(self::record());

        self::assertSame(2, $appended->getHashVersion());
    }

    #[Test]
    public function returnedRecordIsTheOneThatWasInserted(): void
    {
        $repository = $this->createMock(HistoryRecordRepositoryInterface::class);
        $this->chain($repository);
        $inserted = null;
        $repository->expects(self::once())->method('insert')->willReturnCallback(static function (HistoryRecord $historyRecord) use (&$inserted): void {
            $inserted = $historyRecord;
        });
        $appender = $this->appender($repository);

        $appended = $appender->append(self::record());

        self::assertSame($appended, $inserted);
    }

    #[Test]
    public function nothingIsInsertedWhenTheRecordCannotBeHashed(): void
    {
        $repository = $this->createMock(HistoryRecordRepositoryInterface::class);
        $this->chain($repository);
        $repository->expects(self::never())->method('insert');
        $appender = $this->appender($repository);

        $this->expectException(InvalidRecordException::class);

        $appender->append(self::record(comment: "\xFF"));
    }

    #[Test]
    public function chainIsLockedInsideTheTransactionBeforeItIsRead(): void
    {
        $steps = [];
        $repository = self::createStub(HistoryRecordRepositoryInterface::class);
        $repository->method('transactional')->willReturnCallback(static function (\Closure $operation) use (&$steps): mixed {
            $steps[] = 'begin';
            $result = $operation();
            $steps[] = 'commit';

            return $result;
        });
        $repository->method('tryLockChain')->willReturnCallback(static function () use (&$steps): bool {
            $steps[] = 'lock';

            return true;
        });
        $repository->method('lastPositionAndHash')->willReturnCallback(static function () use (&$steps): array {
            $steps[] = 'read';

            return [0, null];
        });
        $repository->method('insert')->willReturnCallback(static function () use (&$steps): void {
            $steps[] = 'insert';
        });
        $appender = $this->appender($repository);

        $appender->append(self::record());

        self::assertSame(['begin', 'lock', 'read', 'insert', 'commit'], $steps);
    }

    #[Test]
    #[DataProvider('releases')]
    public function writerWaitsOnlyUntilTheChainIsReleased(int $lockedForMilliseconds, int $retryDelayMilliseconds, int $expectedWaitMilliseconds): void
    {
        $repository = self::createStub(HistoryRecordRepositoryInterface::class);
        $this->chain($repository, lockedForMilliseconds: $lockedForMilliseconds);
        $startedAt = $this->clock->now();
        $appender = $this->appender($repository, retryDelayMilliseconds: $retryDelayMilliseconds);

        $appended = $appender->append(self::record());

        self::assertSame(1, $appended->getPosition());
        self::assertEquals($startedAt->modify('+'.$expectedWaitMilliseconds.' milliseconds'), $this->clock->now());
    }

    /**
     * @return iterable<string, array{int, int, int}>
     */
    public static function releases(): iterable
    {
        yield 'free from the start' => [0, 10, 0];
        yield 'released before the timeout' => [30, 10, 30];
        yield 'released at the timeout, sooner than the next retry' => [50, 20, 50];
    }

    /**
     * @param class-string<\Throwable> $expectedException
     */
    #[Test]
    #[DataProvider('lockFailures')]
    public function writerGivesUpOnceTheTimeoutHasElapsed(string $expectedException): void
    {
        $repository = $this->createMock(HistoryRecordRepositoryInterface::class);
        $this->chain($repository, lockedForMilliseconds: 60);
        $repository->expects(self::never())->method('insert');
        $appender = $this->appender($repository);

        $this->expectException($expectedException);
        $this->expectExceptionMessage('The history chain is still locked by another writer after 50 milliseconds.');

        $appender->append(self::record());
    }

    /**
     * @return iterable<string, array{class-string<\Throwable>}>
     */
    public static function lockFailures(): iterable
    {
        yield 'its own exception' => [ChainLockedException::class];
        yield 'a bundle exception' => [ExceptionInterface::class];
    }

    #[Test]
    public function waitNeverExceedsTheTimeout(): void
    {
        $repository = self::createStub(HistoryRecordRepositoryInterface::class);
        $this->chain($repository, lockedForMilliseconds: 60);
        $startedAt = $this->clock->now();
        $appender = $this->appender($repository);

        try {
            $appender->append(self::record());
        } catch (ChainLockedException) {
        }

        self::assertEquals($startedAt->modify('+50 milliseconds'), $this->clock->now());
    }

    private function chain(Stub&HistoryRecordRepositoryInterface $repository, int $lastPosition = 0, ?string $lastHash = null, int $lockedForMilliseconds = 0): void
    {
        $releasedAt = $this->clock->now()->modify('+'.$lockedForMilliseconds.' milliseconds');
        $repository->method('transactional')->willReturnCallback(static fn (\Closure $operation): mixed => $operation());
        $repository->method('tryLockChain')->willReturnCallback(fn (): bool => $this->clock->now() >= $releasedAt);
        $repository->method('lastPositionAndHash')->willReturn([$lastPosition, $lastHash]);
    }

    private function appender(HistoryRecordRepositoryInterface $repository, ?RecordHasherInterface $hasher = null, int $retryDelayMilliseconds = 10): ChainAppender
    {
        return new ChainAppender($repository, $hasher ?? $this->hasher, $this->clock, lockTimeoutMilliseconds: 50, retryDelayMilliseconds: $retryDelayMilliseconds);
    }

    private static function record(?string $comment = 'Payé par carte / 3DS'): TransitionRecord
    {
        return new TransitionRecord(
            workflowName: 'order',
            subjectClass: 'App\Entity\Order',
            subjectId: '42',
            transitionName: 'pay',
            from: ['review', 'cart'],
            to: ['paid'],
            actor: 'alice',
            occurredAt: new \DateTimeImmutable('2026-01-15T10:30:00+00:00'),
            comment: $comment,
        );
    }
}
