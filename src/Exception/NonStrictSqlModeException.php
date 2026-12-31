<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Exception;

final class NonStrictSqlModeException extends \LogicException implements ExceptionInterface
{
    public function __construct()
    {
        parent::__construct('The transition cannot be recorded: without the STRICT_TRANS_TABLES or STRICT_ALL_TABLES SQL mode, the server can shorten a value instead of refusing it, and the record would no longer match its hash.');
    }
}
