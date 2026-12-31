<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\EventListener;

use Baylox\WorkflowHistoryBundle\Exception\InvalidArgumentException;
use Symfony\Component\Workflow\Event\EnteredEvent;
use Symfony\Component\Workflow\Event\EnterEvent;
use Symfony\Component\Workflow\Event\LeaveEvent;
use Symfony\Component\Workflow\Event\TransitionEvent;
use Symfony\Component\Workflow\Workflow;
use Symfony\Component\Workflow\WorkflowEvents;

/**
 * @internal
 */
final readonly class RefuseUnrecordedTransitionListener
{
    public function __invoke(LeaveEvent|TransitionEvent|EnterEvent|EnteredEvent $event): void
    {
        $transition = $event->getTransition();
        if (null !== $transition && ($event->getContext()[Workflow::DISABLE_COMPLETED_EVENT] ?? false)) {
            throw new InvalidArgumentException('The "'.$transition->getName().'" transition of the "'.$event->getWorkflowName().'" workflow cannot be recorded: its context must not disable the "'.WorkflowEvents::COMPLETED.'" event.');
        }
    }
}
