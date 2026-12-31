<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Unit\Actor;

use Baylox\WorkflowHistoryBundle\Actor\TokenActorResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\Marking;

final class TokenActorResolverTest extends TestCase
{
    #[Test]
    public function actorIsTheIdentifierOfTheAuthenticatedUser(): void
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('alice', null), 'main'));

        $actor = (new TokenActorResolver($tokenStorage))->resolve(self::completedEvent());

        self::assertSame('alice', $actor);
    }

    #[Test]
    #[DataProvider('storagesWithoutToken')]
    public function thereIsNoActorWithoutAToken(?TokenStorageInterface $tokenStorage): void
    {
        $actor = (new TokenActorResolver($tokenStorage))->resolve(self::completedEvent());

        self::assertNull($actor);
    }

    /**
     * @return iterable<string, array{TokenStorageInterface|null}>
     */
    public static function storagesWithoutToken(): iterable
    {
        yield 'application without security' => [null];
        yield 'nobody authenticated' => [new TokenStorage()];
    }

    private static function completedEvent(): CompletedEvent
    {
        return new CompletedEvent(new \stdClass(), new Marking());
    }
}
