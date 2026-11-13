<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Unit\Chain;

use Baylox\WorkflowHistoryBundle\Chain\ChainAppender;
use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Exception\InvalidRecordException;
use Baylox\WorkflowHistoryBundle\Hashing\HmacSha256RecordHasher;
use Baylox\WorkflowHistoryBundle\Hashing\RecordHasherInterface;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Baylox\WorkflowHistoryBundle\Repository\HistoryRecordRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ChainAppenderTest extends TestCase
{
    private HmacSha256RecordHasher $hasher;

    protected function setUp(): void
    {
        $this->hasher = new HmacSha256RecordHasher('test-key');
    }

    #[Test]
    #[DataProvider('chains')]
    public function recordContinuesTheChain(int $lastPosition, ?string $lastHash, int $expectedPosition): void
    {
        $repository = self::createStub(HistoryRecordRepositoryInterface::class);
        $repository->method('lastPositionAndHash')->willReturn([$lastPosition, $lastHash]);
        $appender = new ChainAppender($repository, $this->hasher);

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
        $repository->method('lastPositionAndHash')->willReturn([0, null]);
        $hasher = self::createStub(RecordHasherInterface::class);
        $hasher->method('version')->willReturn(2);
        $hasher->method('hash')->willReturn(str_repeat('ab', 32));
        $appender = new ChainAppender($repository, $hasher);

        $appended = $appender->append(self::record());

        self::assertSame(2, $appended->getHashVersion());
    }

    #[Test]
    public function returnedRecordIsTheOneThatWasInserted(): void
    {
        $repository = $this->createMock(HistoryRecordRepositoryInterface::class);
        $repository->method('lastPositionAndHash')->willReturn([0, null]);
        $inserted = null;
        $repository->expects(self::once())->method('insert')->willReturnCallback(static function (HistoryRecord $historyRecord) use (&$inserted): void {
            $inserted = $historyRecord;
        });
        $appender = new ChainAppender($repository, $this->hasher);

        $appended = $appender->append(self::record());

        self::assertSame($appended, $inserted);
    }

    #[Test]
    public function nothingIsInsertedWhenTheRecordCannotBeHashed(): void
    {
        $repository = $this->createMock(HistoryRecordRepositoryInterface::class);
        $repository->method('lastPositionAndHash')->willReturn([0, null]);
        $repository->expects(self::never())->method('insert');
        $appender = new ChainAppender($repository, $this->hasher);

        $this->expectException(InvalidRecordException::class);

        $appender->append(self::record(comment: "\xFF"));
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
