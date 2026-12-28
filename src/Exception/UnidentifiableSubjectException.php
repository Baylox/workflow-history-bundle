<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Exception;

final class UnidentifiableSubjectException extends \InvalidArgumentException implements ExceptionInterface
{
    public function __construct(string $subjectClass, string $reason)
    {
        parent::__construct('The subject of class "'.$subjectClass.'" cannot be identified: '.$reason.'.');
    }
}
