<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Actor;

use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Workflow\Event\CompletedEvent;

/**
 * @internal
 */
final readonly class TokenActorResolver implements ActorResolverInterface
{
    public function __construct(
        private ?TokenStorageInterface $tokenStorage,
    ) {
    }

    public function resolve(CompletedEvent $event): ?string
    {
        return $this->tokenStorage?->getToken()?->getUserIdentifier();
    }
}
