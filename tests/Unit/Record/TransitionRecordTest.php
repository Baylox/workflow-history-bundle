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
     * @param array<mixed> $from
     * @param array<mixed> $to
     */
    private static function record(array $from = ['cart'], array $to = ['paid']): TransitionRecord
    {
        return new TransitionRecord(
            workflowName: 'order',
            subjectClass: 'App\Entity\Order',
            subjectId: '42',
            transitionName: 'pay',
            from: $from, // @phpstan-ignore argument.type
            to: $to, // @phpstan-ignore argument.type
            actor: 'alice',
            occurredAt: new \DateTimeImmutable('2026-01-15T10:30:00+00:00'),
            comment: null,
        );
    }
}
