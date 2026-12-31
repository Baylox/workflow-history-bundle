<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Unit\Record;

use Baylox\WorkflowHistoryBundle\Exception\InvalidRecordException;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TransitionRecordTest extends TestCase
{
    /**
     * @param list<string> $places
     */
    #[Test]
    #[DataProvider('validPlaces')]
    public function listsOfStringsAreKeptAsGiven(array $places): void
    {
        $record = self::record(from: $places, to: $places);

        self::assertSame($places, $record->from);
        self::assertSame($places, $record->to);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function validPlaces(): iterable
    {
        yield 'several places' => [['review', 'cart']];
        yield 'numeric names' => [['1', '2']];
        yield 'no place' => [[]];
    }

    /**
     * @param array<mixed> $places
     */
    #[Test]
    #[DataProvider('invalidPlaces')]
    public function fromPlacesOtherThanAListOfStringsAreRejected(array $places): void
    {
        $this->expectException(InvalidRecordException::class);
        $this->expectExceptionMessage('The "from" places of a record must be a list of strings.');

        self::record(from: $places);
    }

    /**
     * @param array<mixed> $places
     */
    #[Test]
    #[DataProvider('invalidPlaces')]
    public function toPlacesOtherThanAListOfStringsAreRejected(array $places): void
    {
        $this->expectException(InvalidRecordException::class);
        $this->expectExceptionMessage('The "to" places of a record must be a list of strings.');

        self::record(to: $places);
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function invalidPlaces(): iterable
    {
        yield 'integers, as array_keys() returns for numeric names' => [array_keys(['1' => 1, '2' => 1])];
        yield 'marking instead of its place names' => [['cart' => 1]];
        yield 'list with a gap' => [[1 => 'cart']];
        yield 'one invalid place after a valid one' => [['cart', null]];
        yield 'nested list' => [[['cart']]];
    }

    /**
     * @param \Closure(string): TransitionRecord $createRecord
     */
    #[Test]
    #[DataProvider('texts')]
    public function textWithANullByteIsRejected(\Closure $createRecord, string $field): void
    {
        $this->expectExceptionObject(new InvalidRecordException('The '.$field.' of a record cannot contain a null byte: PostgreSQL would store only the text before it.'));

        $createRecord("before\0after");
    }

    /**
     * @return iterable<string, array{\Closure(string): TransitionRecord, string}>
     */
    public static function texts(): iterable
    {
        yield 'workflow name' => [static fn (string $text): TransitionRecord => self::record(workflowName: $text), 'workflow name'];
        yield 'subject class' => [static fn (string $text): TransitionRecord => self::record(subjectClass: $text), 'subject class'];
        yield 'subject identifier' => [static fn (string $text): TransitionRecord => self::record(subjectId: $text), 'subject identifier'];
        yield 'transition name' => [static fn (string $text): TransitionRecord => self::record(transitionName: $text), 'transition name'];
        yield 'actor' => [static fn (string $text): TransitionRecord => self::record(actor: $text), 'actor'];
        yield 'comment' => [static fn (string $text): TransitionRecord => self::record(comment: $text), 'comment'];
    }

    /**
     * @param array<mixed> $from
     * @param array<mixed> $to
     */
    private static function record(
        array $from = ['cart'],
        array $to = ['paid'],
        string $workflowName = 'order',
        string $subjectClass = 'App\Entity\Order',
        string $subjectId = '42',
        string $transitionName = 'pay',
        ?string $actor = 'alice',
        ?string $comment = null,
    ): TransitionRecord {
        return new TransitionRecord(
            workflowName: $workflowName,
            subjectClass: $subjectClass,
            subjectId: $subjectId,
            transitionName: $transitionName,
            from: $from, // @phpstan-ignore argument.type
            to: $to, // @phpstan-ignore argument.type
            actor: $actor,
            occurredAt: new \DateTimeImmutable('2026-01-15T10:30:00+00:00'),
            comment: $comment,
        );
    }
}
