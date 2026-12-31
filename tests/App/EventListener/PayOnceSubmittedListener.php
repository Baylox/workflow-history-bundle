<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\App\EventListener;

use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\WorkflowInterface;

final readonly class PayOnceSubmittedListener
{
    public const CONTEXT_KEY = 'pay_once_submitted';

    public function __construct(
        private WorkflowInterface $workflow,
    ) {
    }

    public function __invoke(CompletedEvent $event): void
    {
        if (true === ($event->getContext()[self::CONTEXT_KEY] ?? false)) {
            $this->workflow->apply($event->getSubject(), 'pay');
        }
    }
}
