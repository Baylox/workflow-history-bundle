<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Subject;

use Baylox\WorkflowHistoryBundle\Exception\UnidentifiableSubjectException;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;

final readonly class SubjectIdentifier implements SubjectIdentifierInterface
{
    public function __construct(
        private ManagerRegistry $registry,
    ) {
    }

    public function identify(object $subject): array
    {
        $metadata = $this->entityMetadata($subject);

        return [$metadata->getName(), self::identifierAsString($metadata, $subject)];
    }

    /**
     * @return ClassMetadata<object>
     */
    private function entityMetadata(object $subject): ClassMetadata
    {
        $metadata = $this->registry->getManagerForClass($subject::class)?->getClassMetadata($subject::class);
        if (!$metadata instanceof ClassMetadata || $metadata->isMappedSuperclass || $metadata->isEmbeddedClass) {
            throw new UnidentifiableSubjectException(get_debug_type($subject), 'it is not a Doctrine entity');
        }

        return $metadata;
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private static function identifierAsString(ClassMetadata $metadata, object $subject): string
    {
        if ($metadata->isIdentifierComposite) {
            throw new UnidentifiableSubjectException($metadata->getName(), 'its identifier is composite');
        }
        if ($metadata->containsForeignIdentifier) {
            throw new UnidentifiableSubjectException($metadata->getName(), 'its identifier is an association');
        }
        // Doctrine reads an enum identifier as its backing value, which would pass for a plain scalar below.
        if (null !== $metadata->getFieldMapping($metadata->getSingleIdentifierFieldName())->enumType) {
            throw new UnidentifiableSubjectException($metadata->getName(), 'its identifier is an enum');
        }
        $values = $metadata->getIdentifierValues($subject);
        if ([] === $values) {
            throw new UnidentifiableSubjectException($metadata->getName(), 'it has no identifier yet, flush it before applying the transition');
        }
        $identifier = current($values);
        // The identifier is stored and hashed for good: a lossy conversion could never be corrected.
        if (!\is_int($identifier) && !\is_string($identifier) && !$identifier instanceof \Stringable) {
            throw new UnidentifiableSubjectException($metadata->getName(), 'its identifier of type "'.get_debug_type($identifier).'" is neither an integer, a string nor a Stringable');
        }

        return (string) $identifier;
    }
}
