<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Chain;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Exception\ChainConflictException;
use Baylox\WorkflowHistoryBundle\Exception\ChainLockedException;
use Baylox\WorkflowHistoryBundle\Exception\InvalidRecordException;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;

interface ChainAppenderInterface
{
    /**
     * @throws ChainLockedException   when another writer still holds the chain once the timeout has elapsed
     * @throws ChainConflictException when another writer appended to the chain first
     * @throws InvalidRecordException when the record cannot be hashed
     */
    public function append(TransitionRecord $record): HistoryRecord;
}
