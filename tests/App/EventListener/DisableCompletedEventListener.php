<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\App\EventListener;

use Symfony\Component\Workflow\Event\TransitionEvent;
use Symfony\Component\Workflow\Workflow;

final readonly class DisableCompletedEventListener
{
    public const CONTEXT_KEY = 'disable_completed_event';

    public function __invoke(TransitionEvent $event): void
    {
        if ($event->getContext()[self::CONTEXT_KEY] ?? false) {
            $event->setContext([Workflow::DISABLE_COMPLETED_EVENT => true] + $event->getContext());
        }
    }
}
