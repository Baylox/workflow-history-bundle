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
    private const KEY = 'test-key';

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

        self::assertSame('a19e0c4c388202c17b811300e8159029cbdd61497237c2993147c333ccc3a226', $hash);
    }

    #[Test]
    public function chainedRecordHashIsFrozen(): void
    {
        $hasher = new HmacSha256RecordHasher(self::KEY);

        $hash = $hasher->hash(self::record(), str_repeat('ab', 32));

        self::assertSame('6fa211eafaa06a5f7b43faec4da3986a34bb0a27f6fab9a21dfe6a313d0859b8', $hash);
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
        $withAnotherKey = (new HmacSha256RecordHasher('another-key'))->hash($record, null);

        self::assertNotSame($hash, $withAnotherKey);
    }

    #[Test]
    public function emptyKeyIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The HMAC key must not be empty.');

        new HmacSha256RecordHasher('');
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
        yield 'empty key' => [static fn () => new HmacSha256RecordHasher('')];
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
