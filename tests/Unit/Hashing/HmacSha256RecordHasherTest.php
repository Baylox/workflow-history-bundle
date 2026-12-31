<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Unit\Hashing;

use Baylox\WorkflowHistoryBundle\Exception\ExceptionInterface;
use Baylox\WorkflowHistoryBundle\Exception\InvalidArgumentException;
use Baylox\WorkflowHistoryBundle\Exception\InvalidRecordException;
use Baylox\WorkflowHistoryBundle\Hashing\HmacSha256RecordHasher;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HmacSha256RecordHasherTest extends TestCase
{
    private const KEY = 'a-32-byte-key-for-the-unit-tests';

    #[Test]
    public function versionIsOne(): void
    {
        $hasher = new HmacSha256RecordHasher(self::KEY);

        self::assertSame(1, $hasher->version());
    }

    #[Test]
    public function firstRecordHashIsFrozen(): void
    {
        $hasher = new HmacSha256RecordHasher(self::KEY);

        $hash = $hasher->hash(self::record(), null);

        self::assertSame('daa5b0c1c025ff35826ac355022e8cdcc26a73a88c7f693e98c2b4ee8847b273', $hash);
    }

    #[Test]
    public function chainedRecordHashIsFrozen(): void
    {
        $hasher = new HmacSha256RecordHasher(self::KEY);

        $hash = $hasher->hash(self::record(), str_repeat('ab', 32));

        self::assertSame('5a21c82b6d321b644fbb99735f4f152bd196f9d33611336e14968a582a62a0f6', $hash);
    }

    #[Test]
    #[DataProvider('frozenHashes')]
    public function hashOfEveryKindOfValueIsFrozen(TransitionRecord $record, string $expectedHash): void
    {
        $hasher = new HmacSha256RecordHasher(self::KEY);

        $hash = $hasher->hash($record, null);

        self::assertSame($expectedHash, $hash);
    }

    /**
     * @return iterable<string, array{TransitionRecord, string}>
     */
    public static function frozenHashes(): iterable
    {
        yield 'no actor, no comment and timestamp 0' => [
            self::record(actor: null, occurredAt: new \DateTimeImmutable('@0'), comment: null),
            'f5f66789b99ef9d79b5b74482a4bfa409865adf73ea681cba566dd9ecfd6177a',
        ];
        yield 'numeric places, no target, negative timestamp and special characters' => [
            self::record(from: ['9', '10'], to: [], occurredAt: new \DateTimeImmutable('@-1'), comment: "<a href=\"#\">l'été</a> & \t\u{2028}😀"),
            '38c368c104f89a7fd554502f7099ef81308ca20c9b6bb0f07641f50ce9eb5d69',
        ];
    }

    #[Test]
    public function placeOrderDoesNotChangeTheHash(): void
    {
        $hasher = new HmacSha256RecordHasher(self::KEY);

        $hash = $hasher->hash(self::record(from: ['a', 'b'], to: ['c', 'd']), null);
        $reordered = $hasher->hash(self::record(from: ['b', 'a'], to: ['d', 'c']), null);

        self::assertSame($hash, $reordered);
    }

    #[Test]
    public function sameInstantInAnotherTimezoneGivesTheSameHash(): void
    {
        $hasher = new HmacSha256RecordHasher(self::KEY);

        $hash = $hasher->hash(self::record(), null);
        $inUtc = $hasher->hash(self::record(occurredAt: new \DateTimeImmutable('2026-01-15T10:30:00.123456+00:00')), null);

        self::assertSame($hash, $inUtc);
    }

    #[Test]
    public function subSecondPrecisionIsIgnored(): void
    {
        $hasher = new HmacSha256RecordHasher(self::KEY);

        $hash = $hasher->hash(self::record(), null);
        $later = $hasher->hash(self::record(occurredAt: new \DateTimeImmutable('2026-01-15T11:30:00.999999+01:00')), null);

        self::assertSame($hash, $later);
    }

    #[Test]
    #[DataProvider('changedRecords')]
    public function changingAnyFieldChangesTheHash(TransitionRecord $changed): void
    {
        $hasher = new HmacSha256RecordHasher(self::KEY);

        $hash = $hasher->hash(self::record(), null);
        $changedHash = $hasher->hash($changed, null);

        self::assertNotSame($hash, $changedHash);
    }

    /**
     * @return iterable<string, array{TransitionRecord}>
     */
    public static function changedRecords(): iterable
    {
        yield 'workflow name' => [self::record(workflowName: 'invoice')];
        yield 'subject class' => [self::record(subjectClass: 'App\Entity\Invoice')];
        yield 'subject id' => [self::record(subjectId: '43')];
        yield 'transition name' => [self::record(transitionName: 'refund')];
        yield 'from places' => [self::record(from: ['cart'])];
        yield 'to places' => [self::record(to: ['refunded'])];
        yield 'actor' => [self::record(actor: 'bob')];
        yield 'no actor' => [self::record(actor: null)];
        yield 'one second later' => [self::record(occurredAt: new \DateTimeImmutable('2026-01-15T11:30:01+01:00'))];
        yield 'comment' => [self::record(comment: 'Paid by transfer')];
        yield 'no comment' => [self::record(comment: null)];
    }

    #[Test]
    #[DataProvider('nullableFields')]
    public function nullAndEmptyStringGiveDifferentHashes(TransitionRecord $withNull, TransitionRecord $withEmptyString): void
    {
        $hasher = new HmacSha256RecordHasher(self::KEY);

        $hashWithNull = $hasher->hash($withNull, null);
        $hashWithEmptyString = $hasher->hash($withEmptyString, null);

        self::assertNotSame($hashWithNull, $hashWithEmptyString);
    }

    /**
     * @return iterable<string, array{TransitionRecord, TransitionRecord}>
     */
    public static function nullableFields(): iterable
    {
        yield 'actor' => [self::record(actor: null), self::record(actor: '')];
        yield 'comment' => [self::record(comment: null), self::record(comment: '')];
    }

    #[Test]
    public function previousHashChangesTheHash(): void
    {
        $hasher = new HmacSha256RecordHasher(self::KEY);

        $hash = $hasher->hash(self::record(), str_repeat('ab', 32));
        $afterAnotherRecord = $hasher->hash(self::record(), str_repeat('cd', 32));

        self::assertNotSame($hash, $afterAnotherRecord);
    }

    #[Test]
    public function keyChangesTheHash(): void
    {
        $record = self::record();

        $hash = (new HmacSha256RecordHasher(self::KEY))->hash($record, null);
        $withAnotherKey = (new HmacSha256RecordHasher('another-32-byte-key-for-the-test'))->hash($record, null);

        self::assertNotSame($hash, $withAnotherKey);
    }

    #[Test]
    #[DataProvider('shortKeys')]
    public function keyShorterThanThirtyTwoBytesIsRejected(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The HMAC key must be at least 32 bytes long, for instance the output of bin2hex(random_bytes(32)).');

        new HmacSha256RecordHasher($key);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function shortKeys(): iterable
    {
        yield 'empty key' => [''];
        yield '31 bytes' => [str_repeat('k', 31)];
    }

    #[Test]
    #[DataProvider('longEnoughKeys')]
    public function keysOfThirtyTwoBytesOrMoreSignTheRecord(string $key, string $expectedHash): void
    {
        $hasher = new HmacSha256RecordHasher($key);

        $hash = $hasher->hash(self::record(), null);

        self::assertSame($expectedHash, $hash);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function longEnoughKeys(): iterable
    {
        yield '32 bytes in 16 characters' => [str_repeat('é', 16), '0a4496029dbefec8710871c27541f41f0e1c867d1da8280a01b269d004004604'];
        yield 'longer than 32 bytes' => [str_repeat('k', 64), 'ae4bfafc0b15e5ec0896ff3e0eaa084839c4a909cfb092cfb7020459383fb025'];
    }

    #[Test]
    public function recordWithInvalidUtf8IsRejected(): void
    {
        $hasher = new HmacSha256RecordHasher(self::KEY);

        $this->expectException(InvalidRecordException::class);
        $this->expectExceptionMessage('The record cannot be hashed: its text is not valid UTF-8.');

        $hasher->hash(self::record(comment: "\xB1\x31"), null);
    }

    #[Test]
    #[DataProvider('failures')]
    public function everyFailureIsABundleException(\Closure $failure): void
    {
        $this->expectException(ExceptionInterface::class);

        $failure();
    }

    /**
     * @return iterable<string, array{\Closure(): mixed}>
     */
    public static function failures(): iterable
    {
        yield 'short key' => [static fn () => new HmacSha256RecordHasher(str_repeat('k', 31))];
        yield 'invalid UTF-8' => [static fn () => (new HmacSha256RecordHasher(self::KEY))->hash(self::record(comment: "\xB1\x31"), null)];
    }

    /**
     * @param list<string> $from
     * @param list<string> $to
     */
    private static function record(
        string $workflowName = 'order',
        string $subjectClass = 'App\Entity\Order',
        string $subjectId = '42',
        string $transitionName = 'pay',
        array $from = ['review', 'cart'],
        array $to = ['paid'],
        ?string $actor = 'alice',
        \DateTimeImmutable $occurredAt = new \DateTimeImmutable('2026-01-15T11:30:00.123456+01:00'),
        ?string $comment = 'Payé par carte / 3DS',
    ): TransitionRecord {
        return new TransitionRecord(
            workflowName: $workflowName,
            subjectClass: $subjectClass,
            subjectId: $subjectId,
            transitionName: $transitionName,
            from: $from,
            to: $to,
            actor: $actor,
            occurredAt: $occurredAt,
            comment: $comment,
        );
    }
}
