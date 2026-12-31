<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Baylox\WorkflowHistoryBundle\Actor\ActorResolverInterface;
use Baylox\WorkflowHistoryBundle\Actor\TokenActorResolver;
use Baylox\WorkflowHistoryBundle\Chain\ChainAppender;
use Baylox\WorkflowHistoryBundle\Chain\ChainAppenderInterface;
use Baylox\WorkflowHistoryBundle\Chain\ChainLock;
use Baylox\WorkflowHistoryBundle\Command\VerifyChainCommand;
use Baylox\WorkflowHistoryBundle\EventListener\RecordTransitionListener;
use Baylox\WorkflowHistoryBundle\EventListener\RefuseUnrecordedTransitionListener;
use Baylox\WorkflowHistoryBundle\Hashing\HmacSha256RecordHasher;
use Baylox\WorkflowHistoryBundle\Repository\HistoryRecordRepository;
use Baylox\WorkflowHistoryBundle\Subject\SubjectIdentifier;
use Baylox\WorkflowHistoryBundle\Verification\ChainVerifier;
use Symfony\Component\Clock\Clock;

return static function (ContainerConfigurator $container): void {
    $container->services()
        ->set('baylox_workflow_history.hasher', HmacSha256RecordHasher::class)
            ->args([
                abstract_arg('HMAC key, set by the bundle configuration'),
            ])

        ->set('baylox_workflow_history.repository', HistoryRecordRepository::class)
            ->args([
                service('doctrine'),
            ])

        ->set('baylox_workflow_history.clock', Clock::class)

        ->set('baylox_workflow_history.chain_lock', ChainLock::class)
            ->args([
                service('baylox_workflow_history.repository'),
                service('baylox_workflow_history.clock'),
                abstract_arg('lock timeout in milliseconds, set by the bundle configuration'),
                abstract_arg('retry delay in milliseconds, set by the bundle configuration'),
            ])

        ->set('baylox_workflow_history.chain_appender', ChainAppender::class)
            ->lazy(ChainAppenderInterface::class)
            ->args([
                service('baylox_workflow_history.repository'),
                service('baylox_workflow_history.hasher'),
                service('baylox_workflow_history.chain_lock'),
            ])

        ->set('baylox_workflow_history.chain_verifier', ChainVerifier::class)
            ->args([
                service('baylox_workflow_history.repository'),
                [service('baylox_workflow_history.hasher')],
            ])

        ->set('baylox_workflow_history.command.verify', VerifyChainCommand::class)
            ->args([
                service('baylox_workflow_history.chain_verifier'),
            ])
            ->tag('console.command', ['command' => VerifyChainCommand::NAME, 'description' => VerifyChainCommand::DESCRIPTION])

        ->set('baylox_workflow_history.subject_identifier', SubjectIdentifier::class)
            ->args([
                service('doctrine'),
            ])

        ->set('baylox_workflow_history.token_actor_resolver', TokenActorResolver::class)
            ->args([
                service('security.token_storage')->nullOnInvalid(),
            ])
        ->alias(ActorResolverInterface::class, 'baylox_workflow_history.token_actor_resolver')

        ->set('baylox_workflow_history.listener.record_transition', RecordTransitionListener::class)
            ->args([
                service('baylox_workflow_history.repository'),
                service('baylox_workflow_history.subject_identifier'),
                service(ActorResolverInterface::class),
                service('baylox_workflow_history.clock'),
                service('baylox_workflow_history.chain_appender'),
            ])
            ->tag('kernel.event_listener', ['event' => 'workflow.completed', 'priority' => \PHP_INT_MAX])

        ->set('baylox_workflow_history.listener.refuse_unrecorded_transition', RefuseUnrecordedTransitionListener::class)
            ->tag('kernel.event_listener', ['event' => 'workflow.leave', 'priority' => \PHP_INT_MAX])
            ->tag('kernel.event_listener', ['event' => 'workflow.transition', 'priority' => \PHP_INT_MAX])
            ->tag('kernel.event_listener', ['event' => 'workflow.enter', 'priority' => \PHP_INT_MAX])
            ->tag('kernel.event_listener', ['event' => 'workflow.entered', 'priority' => \PHP_INT_MAX])

        ->set('baylox_workflow_history.listener.refuse_unrecorded_transition_after_listeners', RefuseUnrecordedTransitionListener::class)
            ->tag('kernel.event_listener', ['event' => 'workflow.transition', 'priority' => \PHP_INT_MIN]);
};
