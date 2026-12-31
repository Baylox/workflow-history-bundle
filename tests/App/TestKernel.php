<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\App;

use Baylox\WorkflowHistoryBundle\BayloxWorkflowHistoryBundle;
use Baylox\WorkflowHistoryBundle\Tests\App\Entity\GeneratedIdSubject;
use Baylox\WorkflowHistoryBundle\Tests\App\EventListener\DisableCompletedEventListener;
use Baylox\WorkflowHistoryBundle\Tests\App\EventListener\PayOnceSubmittedListener;
use Baylox\WorkflowHistoryBundle\Tests\App\EventListener\StopPropagationListener;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param (\Closure(ContainerConfigurator): void)|null $configure
     */
    public function __construct(
        string $environment,
        bool $debug,
        private readonly ?\Closure $configure = null,
    ) {
        parent::__construct($environment, $debug);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new BayloxWorkflowHistoryBundle();
    }

    public function getCacheDir(): string
    {
        return $this->getVarDir().'/cache/'.$this->environment;
    }

    public function getLogDir(): string
    {
        return $this->getVarDir().'/log';
    }

    protected function getConfigDir(): string
    {
        return $this->getVarDir().'/config';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->parameters()
            ->set('env(DATABASE_URL)', 'sqlite:///:memory:')
            ->set('env(WORKFLOW_HISTORY_TEST_SECRET)', 'jetwmHAYB2vcM5jRS1oAOwJwIxqRz0eSAgLp7ukNIt0=');
        $container->extension('framework', [
            'test' => true,
            'workflows' => ['order' => [
                'type' => 'state_machine',
                'marking_store' => ['type' => 'method', 'property' => 'marking'],
                'supports' => [GeneratedIdSubject::class],
                'initial_marking' => 'cart',
                'places' => ['cart', 'review', 'paid'],
                'transitions' => [
                    'submit' => ['from' => 'cart', 'to' => 'review'],
                    'pay' => ['from' => 'review', 'to' => 'paid'],
                ],
            ]],
        ]);
        $container->extension('doctrine', [
            'dbal' => ['url' => '%env(DATABASE_URL)%'],
            'orm' => ['mappings' => [
                'Entity' => ['type' => 'attribute', 'dir' => __DIR__.'/Entity', 'prefix' => __NAMESPACE__.'\Entity', 'is_bundle' => false],
            ]],
        ]);
        $container->extension('baylox_workflow_history', ['secret' => '%env(WORKFLOW_HISTORY_TEST_SECRET)%']);
        $container->services()->alias('test.baylox_workflow_history.chain_appender', 'baylox_workflow_history.chain_appender')->public();
        $container->services()->alias('test.baylox_workflow_history.subject_identifier', 'baylox_workflow_history.subject_identifier')->public();
        $container->services()->alias('test.state_machine.order', 'state_machine.order')->public();
        $container->services()->set(PayOnceSubmittedListener::class)
            ->args([service('state_machine.order')])
            ->tag('kernel.event_listener', ['event' => 'workflow.completed', 'priority' => 100]);
        $container->services()->set(DisableCompletedEventListener::class)
            ->tag('kernel.event_listener', ['event' => 'workflow.transition']);
        $container->services()->set(StopPropagationListener::class)
            ->tag('kernel.event_listener', ['event' => 'workflow.transition']);

        ($this->configure ?? static fn () => null)($container);
    }

    private function getVarDir(): string
    {
        return sys_get_temp_dir().'/baylox-workflow-history-bundle/'.hash('xxh128', __DIR__);
    }
}
