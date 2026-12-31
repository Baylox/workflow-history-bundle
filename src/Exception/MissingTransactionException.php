<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Exception;

final class MissingTransactionException extends \LogicException implements ExceptionInterface
{
    public function __construct(string $workflowName, string $transitionName)
    {
        parent::__construct('The "'.$transitionName.'" transition of the "'.$workflowName.'" workflow must be applied inside a database transaction, for instance with EntityManagerInterface::wrapInTransaction(): its record is committed or rolled back with the changes of the application.');
    }
}
