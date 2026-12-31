<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\App\Actor;

use Baylox\WorkflowHistoryBundle\Actor\ActorResolverInterface;
use Symfony\Component\Workflow\Event\CompletedEvent;

final readonly class ContextActorResolver implements ActorResolverInterface
{
    public function resolve(CompletedEvent $event): ?string
    {
        $actor = $event->getContext()['actor'] ?? null;

        return \is_string($actor) ? $actor : null;
    }
}
