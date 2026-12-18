<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Unit\Chain;

use Baylox\WorkflowHistoryBundle\Chain\ChainAppender;
use Baylox\WorkflowHistoryBundle\Chain\ChainLockInterface;
use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Exception\ChainConflictException;
use Baylox\WorkflowHistoryBundle\Exception\ChainLockedException;
use Baylox\WorkflowHistoryBundle\Exception\InvalidRecordException;
use Baylox\WorkflowHistoryBundle\Hashing\HmacSha256RecordHasher;
use Baylox\WorkflowHistoryBundle\Hashing\RecordHasherInterface;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Baylox\WorkflowHistoryBundle\Repository\HistoryRecordRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

final class ChainAppenderTest extends TestCase
{
    private HmacSha256RecordHasher $hasher;

    protected function setUp(): void
    {
        $this->hasher = new HmacSha256RecordHasher(str_repeat('k', 32));
    }

    #[Test]
    #[DataProvider('chains')]
    public function recordContinuesTheChain(int $lastPosition, ?string $lastHash, int $expectedPosition): void
    {
        $repository = self::createStub(HistoryRecordRepositoryInterface::class);
        self::configureRepository($repository, $lastPosition, $lastHash);
        $appender = $this->createAppender($repository);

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
        self::configureRepository($repository);
        $hasher = self::createStub(RecordHasherInterface::class);
        $hasher->method('version')->willReturn(2);
        $hasher->method('hash')->willReturn(str_repeat('ab', 32));
        $appender = $this->createAppender($repository, $hasher);

        $appended = $appender->append(self::record());

        self::assertSame(2, $appended->getHashVersion());
    }

    #[Test]
    public function returnedRecordIsTheOneThatWasInserted(): void
    {
        $repository = $this->createMock(HistoryRecordRepositoryInterface::class);
        self::configureRepository($repository);
        $inserted = null;
        $repository->expects(self::once())->method('insert')->willReturnCallback(static function (HistoryRecord $historyRecord) use (&$inserted): void {
            $inserted = $historyRecord;
        });
        $appender = $this->createAppender($repository);

        $appended = $appender->append(self::record());

        self::assertSame($appended, $inserted);
    }

    #[Test]
    public function nothingIsInsertedWhenTheRecordCannotBeHashed(): void
    {
        $repository = $this->createMock(HistoryRecordRepositoryInterface::class);
        self::configureRepository($repository);
        $repository->expects(self::never())->method('insert');
        $appender = $this->createAppender($repository);

        $this->expectException(InvalidRecordException::class);

        $appender->append(self::record(comment: "\xFF"));
    }

    #[Test]
    public function nothingIsInsertedWhileAnotherWriterHoldsTheChain(): void
    {
        $repository = $this->createMock(HistoryRecordRepositoryInterface::class);
        self::configureRepository($repository);
        $repository->expects(self::never())->method('insert');
        $locked = new ChainLockedException('The chain is locked.');
        $lock = self::createStub(ChainLockInterface::class);
        $lock->method('acquire')->willThrowException($locked);
        $appender = new ChainAppender($repository, $this->hasher, $lock);

        $this->expectExceptionObject($locked);

        $appender->append(self::record());
    }

    #[Test]
    public function conflictingInsertIsNeitherHiddenNorRetried(): void
    {
        $repository = $this->createMock(HistoryRecordRepositoryInterface::class);
        self::configureRepository($repository);
        $conflict = new ChainConflictException('Position 1 of the history chain is already taken.');
        $repository->expects(self::once())->method('insert')->willThrowException($conflict);
        $appender = $this->createAppender($repository);

        $this->expectExceptionObject($conflict);

        $appender->append(self::record());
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
        $repository->method('lastPositionAndHash')->willReturnCallback(static function () use (&$steps): array {
            $steps[] = 'read';

            return [0, null];
        });
        $repository->method('insert')->willReturnCallback(static function () use (&$steps): void {
            $steps[] = 'insert';
        });
        $lock = self::createStub(ChainLockInterface::class);
        $lock->method('acquire')->willReturnCallback(static function () use (&$steps): void {
            $steps[] = 'lock';
        });
        $appender = new ChainAppender($repository, $this->hasher, $lock);

        $appender->append(self::record());

        self::assertSame(['begin', 'lock', 'read', 'insert', 'commit'], $steps);
    }

    private static function configureRepository(Stub&HistoryRecordRepositoryInterface $repository, int $lastPosition = 0, ?string $lastHash = null): void
    {
        $repository->method('transactional')->willReturnCallback(static fn (\Closure $operation): mixed => $operation());
        $repository->method('lastPositionAndHash')->willReturn([$lastPosition, $lastHash]);
    }

    private function createAppender(HistoryRecordRepositoryInterface $repository, ?RecordHasherInterface $hasher = null): ChainAppender
    {
        return new ChainAppender($repository, $hasher ?? $this->hasher, self::createStub(ChainLockInterface::class));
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
