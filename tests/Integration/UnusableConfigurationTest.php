<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Integration;

use Baylox\WorkflowHistoryBundle\Exception\InvalidArgumentException;
use Baylox\WorkflowHistoryBundle\Tests\App\Entity\GeneratedIdSubject;
use Baylox\WorkflowHistoryBundle\Tests\App\TestKernel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Workflow\WorkflowInterface;

final class UnusableConfigurationTest extends KernelTestCase
{
    /**
     * @param array<string, mixed>     $config
     * @param class-string<\Exception> $expectedException
     */
    #[Test]
    #[DataProvider('unusableConfigurations')]
    public function everyTransitionIsRefused(string $environment, array $config, string $expectedException): void
    {
        self::bootDebugKernelWith($environment, $config);
        $entityManager = self::entityManagerWithSchema();
        $subjects = [new GeneratedIdSubject(), new GeneratedIdSubject()];
        array_map($entityManager->persist(...), $subjects);
        $entityManager->flush();
        $workflow = self::getContainer()->get('test.state_machine.order');
        self::assertInstanceOf(WorkflowInterface::class, $workflow);

        $exceptions = [];
        foreach ($subjects as $subject) {
            try {
                $entityManager->getConnection()->transactional(static fn () => $workflow->apply($subject, 'submit'));
            } catch (\Exception $exception) {
                $exceptions[] = $exception::class;
            }
        }

        self::assertSame([$expectedException, $expectedException], $exceptions);
    }

    #[Test]
    public function listenersCanBeInspectedWithoutReadingTheConfiguration(): void
    {
        self::bootDebugKernelWith('missing_values', [
            'secret' => '%env(UNDEFINED_SECRET)%',
            'lock' => ['timeout' => '%env(int:UNDEFINED_LOCK_TIMEOUT)%'],
        ]);
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $listeners = $dispatcher->getListeners('workflow.completed');

        self::assertNotEmpty($listeners);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, class-string<\Exception>}>
     */
    public static function unusableConfigurations(): iterable
    {
        yield 'missing key' => ['missing_key', ['secret' => '%env(UNDEFINED_SECRET)%'], EnvNotFoundException::class];
        yield 'short key' => ['short_key', ['secret' => 'short'], InvalidArgumentException::class];
        yield 'missing lock timeout' => ['missing_lock_timeout', ['lock' => ['timeout' => '%env(int:UNDEFINED_LOCK_TIMEOUT)%']], EnvNotFoundException::class];
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function bootDebugKernelWith(string $environment, array $config): void
    {
        self::$kernel = new TestKernel($environment, true, static function (ContainerConfigurator $container) use ($config): void {
            $container->extension('baylox_workflow_history', $config);
        });
        self::$kernel->boot();
        self::$booted = true;
    }

    private static function entityManagerWithSchema(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $schemaTool = new SchemaTool($entityManager);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        return $entityManager;
    }
}
