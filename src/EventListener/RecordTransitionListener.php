<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\EventListener;

use Baylox\WorkflowHistoryBundle\Actor\ActorResolverInterface;
use Baylox\WorkflowHistoryBundle\Chain\ChainAppenderInterface;
use Baylox\WorkflowHistoryBundle\Exception\InvalidArgumentException;
use Baylox\WorkflowHistoryBundle\Exception\MissingTransactionException;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Baylox\WorkflowHistoryBundle\Repository\TransactionStateInterface;
use Baylox\WorkflowHistoryBundle\Subject\SubjectIdentifierInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\Transition;

final readonly class RecordTransitionListener
{
    public const COMMENT_CONTEXT_KEY = 'workflow_history_comment';

    /**
     * @internal
     */
    public function __construct(
        private TransactionStateInterface $transactionState,
        private SubjectIdentifierInterface $subjectIdentifier,
        private ActorResolverInterface $actorResolver,
        private ClockInterface $clock,
        private ChainAppenderInterface $chainAppender,
    ) {
    }

    /**
     * @internal
     */
    public function __invoke(CompletedEvent $event): void
    {
        $transition = $event->getTransition();
        \assert($transition instanceof Transition);
        if (!$this->transactionState->isTransactionActive()) {
            throw new MissingTransactionException($event->getWorkflowName(), $transition->getName());
        }

        [$subjectClass, $subjectId] = $this->subjectIdentifier->identify($event->getSubject());
        $actor = $this->actorResolver->resolve($event);
        /** @var list<string> $from */
        $from = $transition->getFroms();
        /** @var list<string> $to */
        $to = $transition->getTos();

        $this->chainAppender->append(new TransitionRecord(
            workflowName: $event->getWorkflowName(),
            subjectClass: $subjectClass,
            subjectId: $subjectId,
            transitionName: $transition->getName(),
            from: $from,
            to: $to,
            actor: '' === $actor ? null : $actor,
            occurredAt: $this->clock->now(),
            comment: self::comment($event->getContext()),
        ));
    }

    /**
     * @param array<mixed> $context
     */
    private static function comment(array $context): ?string
    {
        $comment = $context[self::COMMENT_CONTEXT_KEY] ?? null;
        if (null !== $comment && !\is_string($comment)) {
            throw new InvalidArgumentException('The "'.self::COMMENT_CONTEXT_KEY.'" of the context of a transition must be a string, "'.get_debug_type($comment).'" given.');
        }

        return $comment;
    }
}
