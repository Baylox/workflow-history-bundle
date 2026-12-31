<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Actor;

use Symfony\Component\Workflow\Event\CompletedEvent;

interface ActorResolverInterface
{
    /**
     * @return string|null null when nobody is known to have applied the transition
     */
    public function resolve(CompletedEvent $event): ?string;
}
