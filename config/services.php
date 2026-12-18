<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Baylox\WorkflowHistoryBundle\Chain\ChainAppender;
use Baylox\WorkflowHistoryBundle\Chain\ChainLock;
use Baylox\WorkflowHistoryBundle\Hashing\HmacSha256RecordHasher;
use Baylox\WorkflowHistoryBundle\Repository\HistoryRecordRepository;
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
            ->args([
                service('baylox_workflow_history.repository'),
                service('baylox_workflow_history.hasher'),
                service('baylox_workflow_history.chain_lock'),
            ]);
};
