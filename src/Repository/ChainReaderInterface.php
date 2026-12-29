<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Repository;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Exception\UnreadableRecordException;

interface ChainReaderInterface
{
    /**
     * @param int|null $position null to also read records forged before position 1
     *
     * @return iterable<HistoryRecord>
     *
     * @throws UnreadableRecordException once the records before the unreadable one are returned
     * @throws UnreadableRecordException before any record, when $position is null, if a record of the chain has no position
     */
    public function recordsFrom(?int $position, int $limit): iterable;
}
