<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\Workflow\WorkflowEvents;

/**
 * @internal
 */
final class RequireCompletedEventPass implements CompilerPassInterface
{
    private const PARENTS_OF_CONFIGURED_WORKFLOWS = ['state_machine.abstract', 'workflow.abstract'];

    public function process(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $id => $definition) {
            if (!$definition instanceof ChildDefinition || !\in_array($definition->getParent(), self::PARENTS_OF_CONFIGURED_WORKFLOWS, true)) {
                continue;
            }

            $eventsToDispatch = $definition->getArguments()['index_4'] ?? null;
            if (\is_array($eventsToDispatch) && self::isCompletedEventDisabled($eventsToDispatch)) {
                throw new LogicException('The transitions of the "'.$id.'" workflow cannot be recorded: its "events_to_dispatch" option must not disable the "'.WorkflowEvents::COMPLETED.'" event.');
            }
        }
    }

    /**
     * @param array<mixed> $eventsToDispatch
     */
    private static function isCompletedEventDisabled(array $eventsToDispatch): bool
    {
        $first = current($eventsToDispatch);
        if (\is_string($first) && str_starts_with($first, '!')) {
            return \in_array('!'.WorkflowEvents::COMPLETED, $eventsToDispatch, true);
        }

        return !\in_array(WorkflowEvents::COMPLETED, $eventsToDispatch, true);
    }
}
