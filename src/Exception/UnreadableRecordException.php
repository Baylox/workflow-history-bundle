<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Exception;

/**
 * @internal
 */
final class UnreadableRecordException extends \UnexpectedValueException implements ExceptionInterface
{
    public function __construct(
        public readonly int $position,
        ?\Throwable $previous = null,
    ) {
        parent::__construct('The record at position '.$position.' of the history chain cannot be read.', previous: $previous);
    }
}
