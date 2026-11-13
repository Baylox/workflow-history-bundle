<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Chain;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;

interface ChainAppenderInterface
{
    public function append(TransitionRecord $record): HistoryRecord;
}
