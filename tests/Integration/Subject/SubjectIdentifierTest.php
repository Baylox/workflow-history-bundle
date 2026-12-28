<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Integration\Subject;

use Baylox\WorkflowHistoryBundle\Exception\ExceptionInterface;
use Baylox\WorkflowHistoryBundle\Exception\UnidentifiableSubjectException;
use Baylox\WorkflowHistoryBundle\Subject\SubjectIdentifierInterface;
use Baylox\WorkflowHistoryBundle\Tests\App\Embeddable\EmbeddableSubject;
use Baylox\WorkflowHistoryBundle\Tests\App\Entity\AssignedIdSubject;
use Baylox\WorkflowHistoryBundle\Tests\App\Entity\AssociationIdSubject;
use Baylox\WorkflowHistoryBundle\Tests\App\Entity\ChildSubject;
use Baylox\WorkflowHistoryBundle\Tests\App\Entity\CompositeIdSubject;
use Baylox\WorkflowHistoryBundle\Tests\App\Entity\EnumIdSubject;
use Baylox\WorkflowHistoryBundle\Tests\App\Entity\GeneratedIdSubject;
use Baylox\WorkflowHistoryBundle\Tests\App\Entity\MappedSuperclassSubject;
use Baylox\WorkflowHistoryBundle\Tests\App\Entity\SubjectCode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SubjectIdentifierTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private SubjectIdentifierInterface $subjectIdentifier;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $schemaTool = new SchemaTool($entityManager);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $subjectIdentifier = self::getContainer()->get('test.baylox_workflow_history.subject_identifier');
        self::assertInstanceOf(SubjectIdentifierInterface::class, $subjectIdentifier);

        $this->entityManager = $entityManager;
        $this->subjectIdentifier = $subjectIdentifier;
    }

    #[Test]
    public function flushedEntityIsIdentifiedByItsClassAndItsGeneratedId(): void
    {
        $subject = new GeneratedIdSubject();
        $this->entityManager->persist($subject);
        $this->entityManager->flush();

        $identity = $this->subjectIdentifier->identify($subject);

        self::assertSame([GeneratedIdSubject::class, '1'], $identity);
    }

    #[Test]
    public function referenceIsIdentifiedByTheClassOfItsEntityWithoutBeingLoaded(): void
    {
        $reference = $this->entityManager->getReference(GeneratedIdSubject::class, 42);
        self::assertInstanceOf(GeneratedIdSubject::class, $reference);

        $identity = $this->subjectIdentifier->identify($reference);

        self::assertSame([GeneratedIdSubject::class, '42'], $identity);
        self::assertTrue($this->entityManager->isUninitializedObject($reference));
    }

    #[Test]
    public function entityOfAHierarchyIsIdentifiedByItsOwnClassNotByTheRootOne(): void
    {
        $identity = $this->subjectIdentifier->identify(new ChildSubject('7'));

        self::assertSame([ChildSubject::class, '7'], $identity);
    }

    #[Test]
    #[TestWith(['007'])]
    #[TestWith(['0'])]
    public function stringIdIsKeptAsItIs(string $id): void
    {
        $identity = $this->subjectIdentifier->identify(new AssignedIdSubject($id));

        self::assertSame([AssignedIdSubject::class, $id], $identity);
    }

    #[Test]
    public function stringableIdIsIdentifiedByItsString(): void
    {
        $id = self::createStub(\Stringable::class);
        $id->method('__toString')->willReturn('0195a3f0-7c1e-7b7a-9d1c-3f2b6a4e5d60');

        $identity = $this->subjectIdentifier->identify(new AssignedIdSubject($id));

        self::assertSame([AssignedIdSubject::class, '0195a3f0-7c1e-7b7a-9d1c-3f2b6a4e5d60'], $identity);
    }

    #[Test]
    #[DataProvider('unidentifiableSubjects')]
    public function unidentifiableSubjectIsRefusedWithTheReason(object $subject, string $expectedMessage): void
    {
        $caught = null;

        try {
            $this->subjectIdentifier->identify($subject);
        } catch (UnidentifiableSubjectException $caught) {
        }

        self::assertInstanceOf(ExceptionInterface::class, $caught);
        self::assertSame($expectedMessage, $caught->getMessage());
    }

    /**
     * @return iterable<string, array{object, string}>
     */
    public static function unidentifiableSubjects(): iterable
    {
        yield 'object that is not an entity' => [new \stdClass(), 'The subject of class "stdClass" cannot be identified: it is not a Doctrine entity.'];
        yield 'mapped superclass' => [new MappedSuperclassSubject(), 'The subject of class "'.MappedSuperclassSubject::class.'" cannot be identified: it is not a Doctrine entity.'];
        yield 'embeddable mapped in XML' => [new EmbeddableSubject(), 'The subject of class "'.EmbeddableSubject::class.'" cannot be identified: it is not a Doctrine entity.'];
        yield 'new entity without id' => [new GeneratedIdSubject(), 'The subject of class "'.GeneratedIdSubject::class.'" cannot be identified: it has no identifier yet, flush it before applying the transition.'];
        yield 'composite key' => [new CompositeIdSubject(1, 2), 'The subject of class "'.CompositeIdSubject::class.'" cannot be identified: its identifier is composite.'];
        yield 'id held by an association' => [new AssociationIdSubject(new GeneratedIdSubject()), 'The subject of class "'.AssociationIdSubject::class.'" cannot be identified: its identifier is an association.'];
        yield 'enum id' => [new EnumIdSubject(SubjectCode::First), 'The subject of class "'.EnumIdSubject::class.'" cannot be identified: its identifier is an enum.'];
        yield 'scalar id that is neither an integer nor a string' => [new AssignedIdSubject(1.5), 'The subject of class "'.AssignedIdSubject::class.'" cannot be identified: its identifier of type "float" is neither an integer, a string nor a Stringable.'];
        yield 'object id that is not a Stringable' => [new AssignedIdSubject(new \stdClass()), 'The subject of class "'.AssignedIdSubject::class.'" cannot be identified: its identifier of type "stdClass" is neither an integer, a string nor a Stringable.'];
    }
}
