<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Integration\Actor;

use Baylox\WorkflowHistoryBundle\Actor\ActorResolverInterface;
use Baylox\WorkflowHistoryBundle\Entity\HistoryRecord;
use Baylox\WorkflowHistoryBundle\Tests\App\Actor\ContextActorResolver;
use Baylox\WorkflowHistoryBundle\Tests\App\Entity\GeneratedIdSubject;
use Baylox\WorkflowHistoryBundle\Tests\App\TestKernel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Workflow\WorkflowInterface;

final class ActorResolverTest extends KernelTestCase
{
    #[Test]
    public function transitionAppliedByAnAuthenticatedUserRecordsThatUser(): void
    {
        self::bootKernelWith('token_storage', static function (ContainerConfigurator $container): void {
            $container->services()->set('security.token_storage', TokenStorage::class)->public();
        });
        $tokenStorage = self::getContainer()->get('security.token_storage');
        self::assertInstanceOf(TokenStorageInterface::class, $tokenStorage);
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('alice', null), 'main'));

        $actor = self::recordedActor([]);

        self::assertSame('alice', $actor);
    }

    #[Test]
    public function applicationCanReplaceTheResolver(): void
    {
        self::bootKernelWith('own_resolver', static function (ContainerConfigurator $container): void {
            $container->services()->set(ActorResolverInterface::class, ContextActorResolver::class);
        });

        $actor = self::recordedActor(['actor' => 'nightly import']);

        self::assertSame('nightly import', $actor);
    }

    /**
     * @param \Closure(ContainerConfigurator): void $configure
     */
    private static function bootKernelWith(string $environment, \Closure $configure): void
    {
        self::$kernel = new TestKernel($environment, false, $configure);
        self::$kernel->boot();
        self::$booted = true;
    }

    /**
     * @param array<string, string> $context
     */
    private static function recordedActor(array $context): ?string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $schemaTool = new SchemaTool($entityManager);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $workflow = self::getContainer()->get('test.state_machine.order');
        self::assertInstanceOf(WorkflowInterface::class, $workflow);
        $subject = new GeneratedIdSubject();
        $entityManager->persist($subject);
        $entityManager->flush();

        $entityManager->wrapInTransaction(static fn () => $workflow->apply($subject, 'submit', $context));

        $historyRecord = $entityManager->getRepository(HistoryRecord::class)->findOneBy([]);
        self::assertNotNull($historyRecord);

        return $historyRecord->toTransitionRecord()->actor;
    }
}
