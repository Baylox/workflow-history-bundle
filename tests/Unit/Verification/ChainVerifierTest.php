<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Unit\Verification;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Exception\InvalidArgumentException;
use Baylox\WorkflowHistoryBundle\Exception\UnreadableRecordException;
use Baylox\WorkflowHistoryBundle\Hashing\HmacSha256RecordHasher;
use Baylox\WorkflowHistoryBundle\Hashing\RecordHasherInterface;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Baylox\WorkflowHistoryBundle\Repository\ChainReaderInterface;
use Baylox\WorkflowHistoryBundle\Verification\ChainFault;
use Baylox\WorkflowHistoryBundle\Verification\ChainVerifier;
use Baylox\WorkflowHistoryBundle\Verification\FaultReason;
use Baylox\WorkflowHistoryBundle\Verification\VerificationResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ChainVerifierTest extends TestCase
{
    private HmacSha256RecordHasher $hasher;

    protected function setUp(): void
    {
        $this->hasher = new HmacSha256RecordHasher(str_repeat('k', 32));
    }

    #[Test]
    public function emptyChainIsIntact(): void
    {
        $verifier = new ChainVerifier(self::reader([]), [$this->hasher]);

        $result = $verifier->verify();

        self::assertEquals(VerificationResult::intact(0, null), $result);
        self::assertTrue($result->isIntact());
    }

    #[Test]
    public function chainOfValidRecordsIsIntact(): void
    {
        $chain = $this->chain(5);
        $verifier = new ChainVerifier(self::reader($chain), [$this->hasher]);

        $result = $verifier->verify();

        self::assertEquals(VerificationResult::intact(5, $chain[4]->getHash()), $result);
    }

    /**
     * @param list<array{int|null, int}> $expectedReads
     */
    #[Test]
    #[DataProvider('batchedChains')]
    public function chainIsReadInBatchesUntilOneIsIncomplete(int $length, array $expectedReads): void
    {
        $reads = [];
        $chain = $this->chain($length);
        $reader = self::reader($chain, $reads);
        $verifier = new ChainVerifier($reader, [$this->hasher], batchSize: 3);

        $result = $verifier->verify();

        self::assertEquals(VerificationResult::intact($length, [] === $chain ? null : $chain[$length - 1]->getHash()), $result);
        self::assertSame($expectedReads, $reads);
    }

    /**
     * @return iterable<string, array{int, list<array{int|null, int}>}>
     */
    public static function batchedChains(): iterable
    {
        yield 'chain ends inside a batch' => [6, [[null, 3], [3, 3], [5, 3]]];
        yield 'chain ends on a full batch' => [5, [[null, 3], [3, 3], [5, 3]]];
        yield 'empty chain' => [0, [[null, 3]]];
    }

    #[Test]
    public function verificationStopsAtTheFirstFaultWithoutReadingFurther(): void
    {
        $chain = $this->chain(6);
        $chain[1] = self::withHash($chain[1], str_repeat('00', 32));
        $chain[4] = self::withHash($chain[4], str_repeat('00', 32));
        $reads = [];
        $verifier = new ChainVerifier(self::reader($chain, $reads), [$this->hasher], batchSize: 2);

        $result = $verifier->verify();

        self::assertEquals(VerificationResult::broken(1, new ChainFault(2, FaultReason::AlteredRecord)), $result);
        self::assertFalse($result->isIntact());
        self::assertSame([[null, 2]], $reads);
    }

    #[Test]
    public function recordWhoseDataChangedIsAltered(): void
    {
        $chain = $this->chain(4);
        $chain[2] = self::withRecord($chain[2], self::record(comment: 'Paid in cash'));

        $result = (new ChainVerifier(self::reader($chain), [$this->hasher]))->verify();

        self::assertEquals(VerificationResult::broken(2, new ChainFault(3, FaultReason::AlteredRecord)), $result);
    }

    #[Test]
    public function recordThatCannotBeHashedIsAltered(): void
    {
        $chain = $this->chain(2);
        $chain[1] = self::withRecord($chain[1], self::record(comment: "\xFF"));

        $result = (new ChainVerifier(self::reader($chain), [$this->hasher]))->verify();

        self::assertEquals(VerificationResult::broken(1, new ChainFault(2, FaultReason::AlteredRecord)), $result);
    }

    #[Test]
    public function recordIsCheckedAgainstTheHashOfThePreviousRecord(): void
    {
        $chain = $this->chain(3);
        [$chain[1], $chain[2]] = [self::withPosition($chain[2], 2), self::withPosition($chain[1], 3)];

        $result = (new ChainVerifier(self::reader($chain), [$this->hasher]))->verify();

        self::assertEquals(VerificationResult::broken(1, new ChainFault(2, FaultReason::AlteredRecord)), $result);
    }

    /**
     * @param list<int> $positions
     */
    #[Test]
    #[DataProvider('chainsWithAGap')]
    public function firstMissingPositionIsReported(array $positions, int $expectedVerified, int $expectedPosition): void
    {
        $chain = $this->chain(5);
        $kept = array_values(array_filter($chain, static fn (HistoryRecord $record): bool => \in_array($record->getPosition(), $positions, true)));

        $result = (new ChainVerifier(self::reader($kept), [$this->hasher]))->verify();

        self::assertEquals(VerificationResult::broken($expectedVerified, new ChainFault($expectedPosition, FaultReason::MissingRecord)), $result);
    }

    /**
     * @return iterable<string, array{list<int>, int, int}>
     */
    public static function chainsWithAGap(): iterable
    {
        yield 'first record' => [[2, 3, 4, 5], 0, 1];
        yield 'record in the middle' => [[1, 2, 4, 5], 2, 3];
        yield 'several records' => [[1, 4, 5], 1, 2];
    }

    #[Test]
    #[DataProvider('repeatedPositions')]
    public function repeatedPositionIsReported(int $batchSize): void
    {
        $chain = $this->chain(3);
        $chain[] = $chain[2];

        $result = (new ChainVerifier(self::reader($chain), [$this->hasher], $batchSize))->verify();

        self::assertEquals(VerificationResult::broken(3, new ChainFault(3, FaultReason::RepeatedPosition)), $result);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function repeatedPositions(): iterable
    {
        yield 'in the same batch' => [4];
        yield 'across two batches' => [3];
    }

    #[Test]
    #[TestWith([0])]
    #[TestWith([-1])]
    public function positionBelowOneIsReported(int $position): void
    {
        $chain = $this->chain(2);
        array_unshift($chain, self::withPosition($chain[0], $position));

        $result = (new ChainVerifier(self::reader($chain), [$this->hasher]))->verify();

        self::assertEquals(VerificationResult::broken(0, new ChainFault($position, FaultReason::InvalidPosition)), $result);
    }

    #[Test]
    public function eachRecordIsCheckedWithTheHasherOfItsVersion(): void
    {
        $nextHasher = self::fakeHasher(2);
        $first = $this->chain(2);
        $second = new HistoryRecord(3, self::record(), $nextHasher->hash(self::record(), $first[1]->getHash()), 2);

        $result = (new ChainVerifier(self::reader([...$first, $second]), [$this->hasher, $nextHasher]))->verify();

        self::assertEquals(VerificationResult::intact(3, $second->getHash()), $result);
    }

    #[Test]
    public function recordHashedWithTheHasherOfAnotherVersionIsAltered(): void
    {
        $chain = $this->chain(2);
        $chain[1] = new HistoryRecord(2, $chain[1]->toTransitionRecord(), $chain[1]->getHash(), 2);

        $result = (new ChainVerifier(self::reader($chain), [$this->hasher, self::fakeHasher(2)]))->verify();

        self::assertEquals(VerificationResult::broken(1, new ChainFault(2, FaultReason::AlteredRecord)), $result);
    }

    #[Test]
    public function recordOfAnUnknownHashVersionIsReported(): void
    {
        $chain = $this->chain(3);
        $chain[1] = new HistoryRecord(2, self::record(), $chain[1]->getHash(), 7);

        $result = (new ChainVerifier(self::reader($chain), [$this->hasher]))->verify();

        self::assertEquals(VerificationResult::broken(1, new ChainFault(2, FaultReason::UnknownHashVersion)), $result);
    }

    #[Test]
    #[DataProvider('unreadableRecords')]
    public function positionOfAnUnreadableRecordIsCheckedFirst(int $length, int $unreadablePosition, ChainFault $expectedFault): void
    {
        $reader = self::reader($this->chain($length), unreadablePosition: $unreadablePosition);

        $result = (new ChainVerifier($reader, [$this->hasher]))->verify();

        self::assertEquals(VerificationResult::broken($length, $expectedFault), $result);
    }

    /**
     * @return iterable<string, array{int, int, ChainFault}>
     */
    public static function unreadableRecords(): iterable
    {
        yield 'expected position' => [2, 3, new ChainFault(3, FaultReason::UnreadableRecord)];
        yield 'after a gap' => [2, 5, new ChainFault(3, FaultReason::MissingRecord)];
        yield 'repeated position' => [2, 2, new ChainFault(2, FaultReason::RepeatedPosition)];
        yield 'position below 1' => [0, 0, new ChainFault(0, FaultReason::InvalidPosition)];
    }

    #[Test]
    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([4])]
    public function chainThatContainsTheExpectedHashIsIntact(int $position): void
    {
        $chain = $this->chain(4);

        $result = (new ChainVerifier(self::reader($chain), [$this->hasher]))->verify($chain[$position - 1]->getHash());

        self::assertEquals(VerificationResult::intact(4, $chain[3]->getHash()), $result);
    }

    #[Test]
    #[TestWith([0])]
    #[TestWith([3])]
    public function missingExpectedHashIsReported(int $length): void
    {
        $result = (new ChainVerifier(self::reader($this->chain($length)), [$this->hasher]))->verify(str_repeat('a', 64));

        self::assertEquals(VerificationResult::broken($length, new ChainFault(null, FaultReason::MissingExpectedHash)), $result);
    }

    #[Test]
    public function expectedHashOfAnAlteredRecordDoesNotHideTheAlteration(): void
    {
        $chain = $this->chain(3);
        $chain[1] = self::withHash($chain[1], str_repeat('a', 64));

        $result = (new ChainVerifier(self::reader($chain), [$this->hasher]))->verify(str_repeat('a', 64));

        self::assertEquals(VerificationResult::broken(1, new ChainFault(2, FaultReason::AlteredRecord)), $result);
    }

    #[Test]
    public function missingExpectedHashDoesNotHideAnUnreadableRecord(): void
    {
        $reader = self::reader($this->chain(2), unreadablePosition: 3);

        $result = (new ChainVerifier($reader, [$this->hasher]))->verify(str_repeat('a', 64));

        self::assertEquals(VerificationResult::broken(2, new ChainFault(3, FaultReason::UnreadableRecord)), $result);
    }

    #[Test]
    #[DataProvider('malformedHashes')]
    public function malformedExpectedHashIsRejectedBeforeTheChainIsRead(string $expectedHash): void
    {
        $reader = $this->createMock(ChainReaderInterface::class);
        $reader->expects(self::never())->method('recordsFrom');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The expected hash must be 64 lowercase hexadecimal characters.');

        (new ChainVerifier($reader, [$this->hasher]))->verify($expectedHash);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedHashes(): iterable
    {
        yield 'empty' => [''];
        yield 'one character short' => [str_repeat('a', 63)];
        yield 'one character too long' => [str_repeat('a', 65)];
        yield 'uppercase' => [str_repeat('A', 64)];
        yield 'not hexadecimal' => [str_repeat('g', 64)];
        yield 'followed by a line break' => [str_repeat('a', 64)."\n"];
    }

    #[Test]
    public function batchMustHoldMoreThanTheRecordAlreadyRead(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The batch size must be at least 2, got 1.');

        new ChainVerifier(self::reader([]), [$this->hasher], batchSize: 1);
    }

    #[Test]
    public function twoHashersCannotShareAVersion(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Two hashers are registered for hash version 1.');

        new ChainVerifier(self::reader([]), [$this->hasher, self::fakeHasher(1)]);
    }

    /**
     * @return list<HistoryRecord>
     */
    private function chain(int $length): array
    {
        $chain = [];
        $previousHash = null;
        for ($position = 1; $position <= $length; ++$position) {
            $record = self::record(subjectId: (string) $position);
            $previousHash = $this->hasher->hash($record, $previousHash);
            $chain[] = new HistoryRecord($position, $record, $previousHash, 1);
        }

        return $chain;
    }

    /**
     * Serves the records in the order given, as the repository serves them in order of position.
     *
     * @param array<int, HistoryRecord>  $records
     * @param list<array{int|null, int}> $reads
     */
    private static function reader(array $records, array &$reads = [], ?int $unreadablePosition = null): ChainReaderInterface
    {
        $reader = self::createStub(ChainReaderInterface::class);
        $reader->method('recordsFrom')->willReturnCallback(static function (?int $position, int $limit) use ($records, &$reads, $unreadablePosition): \Generator {
            $reads[] = [$position, $limit];
            $following = array_filter($records, static fn (HistoryRecord $record): bool => null === $position || $record->getPosition() >= $position);
            yield from \array_slice($following, 0, $limit);
            if (null !== $unreadablePosition) {
                throw new UnreadableRecordException($unreadablePosition);
            }
        });

        return $reader;
    }

    private static function fakeHasher(int $version): RecordHasherInterface
    {
        $hasher = self::createStub(RecordHasherInterface::class);
        $hasher->method('version')->willReturn($version);
        $hasher->method('hash')->willReturnCallback(static fn (TransitionRecord $record, ?string $previousHash): string => hash('sha256', $version.$record->subjectId.$previousHash));

        return $hasher;
    }

    private static function withHash(HistoryRecord $historyRecord, string $hash): HistoryRecord
    {
        return new HistoryRecord($historyRecord->getPosition(), $historyRecord->toTransitionRecord(), $hash, $historyRecord->getHashVersion());
    }

    private static function withRecord(HistoryRecord $historyRecord, TransitionRecord $record): HistoryRecord
    {
        return new HistoryRecord($historyRecord->getPosition(), $record, $historyRecord->getHash(), $historyRecord->getHashVersion());
    }

    private static function withPosition(HistoryRecord $historyRecord, int $position): HistoryRecord
    {
        return new HistoryRecord($position, $historyRecord->toTransitionRecord(), $historyRecord->getHash(), $historyRecord->getHashVersion());
    }

    private static function record(string $subjectId = '42', ?string $comment = 'Payé par carte / 3DS'): TransitionRecord
    {
        return new TransitionRecord(
            workflowName: 'order',
            subjectClass: 'App\Entity\Order',
            subjectId: $subjectId,
            transitionName: 'pay',
            from: ['review', 'cart'],
            to: ['paid'],
            actor: 'alice',
            occurredAt: new \DateTimeImmutable('2026-01-15T10:30:00+00:00'),
            comment: $comment,
        );
    }
}
