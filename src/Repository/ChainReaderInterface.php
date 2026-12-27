<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Repository;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Exception\UnreadableRecordException;

interface ChainReaderInterface
{
    /**
     * Reads at most $limit records, in order of position, starting after $position.
     *
     * @param int|null $position null to start at the lowest position, whatever it is, so that a record forged before the first position is read too
     *
     * @return iterable<HistoryRecord>
     *
     * @throws UnreadableRecordException when a stored record cannot be turned back into a HistoryRecord; the records before it have been returned
     */
    public function recordsAfter(?int $position, int $limit): iterable;
}
