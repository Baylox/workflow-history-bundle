<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Integration\EventListener;

use Baylox\WorkflowHistoryBundle\Exception\InvalidArgumentException;
use Baylox\WorkflowHistoryBundle\Tests\App\Entity\GeneratedIdSubject;
use Baylox\WorkflowHistoryBundle\Tests\App\EventListener\DisableCompletedEventListener;
use Baylox\WorkflowHistoryBundle\Tests\App\EventListener\StopPropagationListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Workflow\Workflow;
use Symfony\Component\Workflow\WorkflowInterface;

final class RefuseUnrecordedTransitionListenerTest extends KernelTestCase
{
    private const MESSAGE = 'The "submit" transition of the "order" workflow cannot be recorded: its context must not disable the "workflow.completed" event.';

    #[Test]
    #[DataProvider('eventsBeforeTheCompletedOne')]
    public function anyEarlierEventIsEnoughToRefuseATransitionThatDisablesTheCompletedEvent(string $optionOfTheOnlyDispatchedEvent): void
    {
        $context = array_fill_keys(array_column(iterator_to_array(self::eventsBeforeTheCompletedOne()), 0), true);
        unset($context[$optionOfTheOnlyDispatchedEvent]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::MESSAGE);

        self::workflow()->apply(new GeneratedIdSubject(), 'submit', [Workflow::DISABLE_COMPLETED_EVENT => true] + $context);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function eventsBeforeTheCompletedOne(): iterable
    {
        yield 'leave' => [Workflow::DISABLE_LEAVE_EVENT];
        yield 'transition' => [Workflow::DISABLE_TRANSITION_EVENT];
        yield 'enter' => [Workflow::DISABLE_ENTER_EVENT];
        yield 'entered' => [Workflow::DISABLE_ENTERED_EVENT];
    }

    #[Test]
    public function transitionRefusedWithTheDefaultEventsLeavesTheSubjectInItsPlace(): void
    {
        $subject = new GeneratedIdSubject();
        $workflow = self::workflow();
        $caught = null;

        try {
            $workflow->apply($subject, 'submit', [Workflow::DISABLE_COMPLETED_EVENT => true]);
        } catch (\LogicException $caught) {
        }

        self::assertInstanceOf(InvalidArgumentException::class, $caught);
        self::assertTrue($workflow->getMarking($subject)->has('cart'));
    }

    #[Test]
    public function transitionIsRefusedWhenAListenerOfTheLastDispatchedEventDisablesTheCompletedEvent(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::MESSAGE);

        self::workflow()->apply(new GeneratedIdSubject(), 'submit', [
            DisableCompletedEventListener::CONTEXT_KEY => true,
            Workflow::DISABLE_ENTER_EVENT => true,
            Workflow::DISABLE_ENTERED_EVENT => true,
        ]);
    }

    #[Test]
    public function transitionIsRefusedWhenAListenerOfTheOnlyDispatchedEventStopsItsPropagation(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::MESSAGE);

        self::workflow()->apply(new GeneratedIdSubject(), 'submit', [
            StopPropagationListener::CONTEXT_KEY => true,
            Workflow::DISABLE_LEAVE_EVENT => true,
            Workflow::DISABLE_ENTER_EVENT => true,
            Workflow::DISABLE_ENTERED_EVENT => true,
            Workflow::DISABLE_COMPLETED_EVENT => true,
        ]);
    }

    #[Test]
    public function subjectEntersItsInitialPlaceEvenWhenTheCompletedEventIsDisabled(): void
    {
        self::bootKernel(['debug' => false]);
        $workflow = self::workflow();
        self::assertInstanceOf(Workflow::class, $workflow);

        $marking = $workflow->getMarking(new GeneratedIdSubject(), [Workflow::DISABLE_COMPLETED_EVENT => true]);

        self::assertTrue($marking->has('cart'));
    }

    private static function workflow(): WorkflowInterface
    {
        $workflow = self::getContainer()->get('test.state_machine.order');
        self::assertInstanceOf(WorkflowInterface::class, $workflow);

        return $workflow;
    }
}
