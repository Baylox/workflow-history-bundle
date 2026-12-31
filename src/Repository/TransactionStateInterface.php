<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Repository;

interface TransactionStateInterface
{
    public function isTransactionActive(): bool;
}
