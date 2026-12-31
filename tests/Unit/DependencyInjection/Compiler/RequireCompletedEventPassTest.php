<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Unit\DependencyInjection\Compiler;

use Baylox\WorkflowHistoryBundle\DependencyInjection\Compiler\RequireCompletedEventPass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;

final class RequireCompletedEventPassTest extends TestCase
{
    /**
     * @param array<int, string> $eventsToDispatch
     */
    #[Test]
    #[DataProvider('eventsWithoutTheCompletedOne')]
    public function workflowThatDisablesTheCompletedEventIsRefused(array $eventsToDispatch): void
    {
        $container = self::containerWith(self::workflow($eventsToDispatch));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The transitions of the "state_machine.order" workflow cannot be recorded: its "events_to_dispatch" option must not disable the "workflow.completed" event.');

        (new RequireCompletedEventPass())->process($container);
    }

    /**
     * @return iterable<string, array{array<int, string>}>
     */
    public static function eventsWithoutTheCompletedOne(): iterable
    {
        yield 'no event' => [[]];
        yield 'only other events' => [['workflow.entered', 'workflow.announce']];
        yield 'every event but completed' => [['!workflow.announce', '!workflow.completed']];
        yield 'completed blocked after a removed entry' => [[1 => '!workflow.completed']];
    }

    #[Test]
    #[DataProvider('acceptedServices')]
    #[DoesNotPerformAssertions]
    public function workflowThatDispatchesTheCompletedEventIsAccepted(Definition $service): void
    {
        $container = self::containerWith($service);

        (new RequireCompletedEventPass())->process($container);
    }

    /**
     * @return iterable<string, array{Definition}>
     */
    public static function acceptedServices(): iterable
    {
        yield 'every event' => [self::workflow(null)];
        yield 'completed among others' => [self::workflow(['workflow.entered', 'workflow.completed'])];
        yield 'every event but another one' => [self::workflow(['!workflow.announce'])];
        yield 'every event but another one, after a removed entry' => [self::workflow([1 => '!workflow.announce'])];
        yield 'child of a service of the application' => [self::workflow([], parent: 'app.workflow')];
        yield 'service without a parent' => [new Definition(\stdClass::class, [4 => []])];
    }

    /**
     * @param array<int, string>|null $eventsToDispatch
     */
    private static function workflow(?array $eventsToDispatch, string $parent = 'state_machine.abstract'): Definition
    {
        return (new ChildDefinition($parent))->replaceArgument(4, $eventsToDispatch);
    }

    private static function containerWith(Definition $service): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setDefinition('state_machine.order', $service);

        return $container;
    }
}
