<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Subject;

use Baylox\WorkflowHistoryBundle\Exception\UnidentifiableSubjectException;

/**
 * @internal
 */
interface SubjectIdentifierInterface
{
    /**
     * @return array{class-string, string} the class of the entity, never the one of its proxy, then its identifier
     *
     * @throws UnidentifiableSubjectException when the subject is not an entity, or when its identifier is missing, composite, an association or neither an integer, a string nor a Stringable
     */
    public function identify(object $subject): array;
}
