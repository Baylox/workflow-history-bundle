<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Chain;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Exception\ChainConflictException;
use Baylox\WorkflowHistoryBundle\Exception\ChainLockedException;
use Baylox\WorkflowHistoryBundle\Exception\InvalidRecordException;
use Baylox\WorkflowHistoryBundle\Exception\NonStrictSqlModeException;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;

/**
 * @internal
 */
interface ChainAppenderInterface
{
    /**
     * @throws ChainLockedException      when another writer still holds the chain once the timeout has elapsed
     * @throws ChainConflictException    when another writer appended to the chain first
     * @throws InvalidRecordException    when the record cannot be hashed
     * @throws NonStrictSqlModeException when MySQL or MariaDB could shorten the record
     */
    public function append(TransitionRecord $record): HistoryRecord;
}
