<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle;

use Baylox\WorkflowHistoryBundle\Chain\ChainLock;
use Baylox\WorkflowHistoryBundle\DependencyInjection\Compiler\RequireCompletedEventPass;
use Baylox\WorkflowHistoryBundle\Hashing\HmacSha256RecordHasher;
use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\DoctrineOrmMappingsPass;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

final class BayloxWorkflowHistoryBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->stringNode('secret')
                    ->info('The key that signs the history chain: at least '.HmacSha256RecordHasher::MINIMUM_KEY_BYTES.' bytes, for instance the output of bin2hex(random_bytes(32)). Do not reuse APP_SECRET: changing the key makes the existing chain unverifiable.')
                    ->isRequired()
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('lock')
                    ->info('How a writer waits for the chain. Only used on PostgreSQL: the other platforms do not lock the chain yet.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('timeout')
                            ->info('Time in ms a writer waits for the chain before it gives up.')
                            ->defaultValue(5000)
                            ->min(ChainLock::MINIMUM_TIMEOUT_MILLISECONDS)
                        ->end()
                        ->integerNode('retry_delay')
                            ->info('Time in ms between two attempts to lock the chain.')
                            ->defaultValue(10)
                            ->min(ChainLock::MINIMUM_RETRY_DELAY_MILLISECONDS)
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * @param array{secret: string, lock: array{timeout: int, retry_delay: int}} $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->import('../config/services.php');
        $container->services()
            ->get('baylox_workflow_history.hasher')
                ->arg(0, $config['secret'])
            ->get('baylox_workflow_history.chain_lock')
                ->arg(2, $config['lock']['timeout'])
                ->arg(3, $config['lock']['retry_delay']);
    }

    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(DoctrineOrmMappingsPass::createXmlMappingDriver([
            $this->getPath().'/config/doctrine' => 'Baylox\WorkflowHistoryBundle\Entity',
        ]));
        $container->addCompilerPass(new RequireCompletedEventPass());
    }
}
