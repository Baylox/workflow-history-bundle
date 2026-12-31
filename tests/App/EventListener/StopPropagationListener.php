<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\App\EventListener;

use Symfony\Component\Workflow\Event\TransitionEvent;

final readonly class StopPropagationListener
{
    public const CONTEXT_KEY = 'stop_propagation';

    public function __invoke(TransitionEvent $event): void
    {
        if ($event->getContext()[self::CONTEXT_KEY] ?? false) {
            $event->stopPropagation();
        }
    }
}
