<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Verification;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Exception\InvalidArgumentException;
use Baylox\WorkflowHistoryBundle\Exception\InvalidRecordException;
use Baylox\WorkflowHistoryBundle\Exception\UnreadableRecordException;
use Baylox\WorkflowHistoryBundle\Hashing\RecordHasherInterface;
use Baylox\WorkflowHistoryBundle\Repository\ChainReaderInterface;

final readonly class ChainVerifier implements ChainVerifierInterface
{
    public const DEFAULT_BATCH_SIZE = 1000;

    /** @var array<int, RecordHasherInterface> */
    private array $hashers;

    /**
     * @param iterable<RecordHasherInterface> $hashers
     */
    public function __construct(
        private ChainReaderInterface $reader,
        iterable $hashers,
        private int $batchSize = self::DEFAULT_BATCH_SIZE,
    ) {
        if ($batchSize < 2) {
            throw new InvalidArgumentException('The batch size must be at least 2, got '.$batchSize.'.');
        }
        $this->hashers = self::indexByVersion($hashers);
    }

    public function verify(?string $expectedHash = null): VerificationResult
    {
        if (null !== $expectedHash && 1 !== preg_match('/^[0-9a-f]{64}$/D', $expectedHash)) {
            throw new InvalidArgumentException('The expected hash must be 64 lowercase hexadecimal characters.');
        }

        $verified = 0;
        $previousHash = null;
        $isExpectedHashMissing = null !== $expectedHash;

        try {
            foreach ($this->recordsInOrder() as $record) {
                $fault = $this->positionFault($record->getPosition(), $verified + 1) ?? $this->hashFault($record, $previousHash);
                if (null !== $fault) {
                    return VerificationResult::broken($verified, $fault);
                }
                $previousHash = $record->getHash();
                ++$verified;
                if ($previousHash === $expectedHash) {
                    $isExpectedHashMissing = false;
                }
            }
        } catch (UnreadableRecordException $exception) {
            $fault = $this->positionFault($exception->position, $verified + 1) ?? new ChainFault($exception->position, FaultReason::UnreadableRecord);

            return VerificationResult::broken($verified, $fault);
        }

        if ($isExpectedHashMissing) {
            return VerificationResult::broken($verified, new ChainFault(null, FaultReason::MissingExpectedHash));
        }

        return VerificationResult::intact($verified, $previousHash);
    }

    /**
     * Each batch starts again at the last position read, otherwise a position repeated across two batches would be missed.
     *
     * @return \Generator<HistoryRecord>
     */
    private function recordsInOrder(): \Generator
    {
        $lastPosition = null;
        do {
            $read = 0;
            foreach ($this->reader->recordsFrom($lastPosition, $this->batchSize) as $record) {
                $alreadyRead = 0 === $read && $record->getPosition() === $lastPosition;
                ++$read;
                if ($alreadyRead) {
                    continue;
                }
                yield $record;
                $lastPosition = $record->getPosition();
            }
        } while ($read === $this->batchSize);
    }

    private function positionFault(int $position, int $expectedPosition): ?ChainFault
    {
        return match (true) {
            $position < 1 => new ChainFault($position, FaultReason::InvalidPosition),
            $position > $expectedPosition => new ChainFault($expectedPosition, FaultReason::MissingRecord),
            $position < $expectedPosition => new ChainFault($position, FaultReason::RepeatedPosition),
            default => null,
        };
    }

    private function hashFault(HistoryRecord $record, ?string $previousHash): ?ChainFault
    {
        $hasher = $this->hashers[$record->getHashVersion()] ?? null;
        if (null === $hasher) {
            return new ChainFault($record->getPosition(), FaultReason::UnknownHashVersion);
        }

        try {
            $expectedHash = $hasher->hash($record->toTransitionRecord(), $previousHash);
        } catch (InvalidRecordException) {
            return new ChainFault($record->getPosition(), FaultReason::AlteredRecord);
        }

        return hash_equals($expectedHash, $record->getHash()) ? null : new ChainFault($record->getPosition(), FaultReason::AlteredRecord);
    }

    /**
     * @param iterable<RecordHasherInterface> $hashers
     *
     * @return array<int, RecordHasherInterface>
     */
    private static function indexByVersion(iterable $hashers): array
    {
        $indexed = [];
        foreach ($hashers as $hasher) {
            if (isset($indexed[$hasher->version()])) {
                throw new InvalidArgumentException('Two hashers are registered for hash version '.$hasher->version().'.');
            }
            $indexed[$hasher->version()] = $hasher;
        }

        return $indexed;
    }
}
