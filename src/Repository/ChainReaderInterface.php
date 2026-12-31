<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Repository;

use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Exception\UnreadableRecordException;

/**
 * @internal
 */
interface ChainReaderInterface
{
    /**
     * @template T
     *
     * @param \Closure(iterable<HistoryRecord>): T $operation receives the whole table in order of position, as it was when the reading started, to be iterated once, before it returns, without any other query on the same connection
     *
     * @return T
     *
     * @throws UnreadableRecordException once the operation has received the records before the unreadable one
     */
    public function read(\Closure $operation): mixed;
}
