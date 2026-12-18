<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Unit;

use Baylox\WorkflowHistoryBundle\BayloxWorkflowHistoryBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Reference;

final class BayloxWorkflowHistoryBundleTest extends TestCase
{
    private const SECRET = 'a-32-byte-key-for-the-unit-tests';
    private const SECRET_INFO = 'The key that signs the history chain: at least 32 bytes, for instance the output of bin2hex(random_bytes(32)). Do not reuse APP_SECRET: changing the key makes the existing chain unverifiable.';

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
    }

    /**
     * @param array<string, mixed> $config
     */
    #[Test]
    #[DataProvider('missingSecrets')]
    public function bundleRefusesToBootWithoutItsOwnSecret(array $config, string $expectedMessage): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($expectedMessage);

        self::processConfiguration($config);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function missingSecrets(): iterable
    {
        yield 'no secret' => [[], 'The child config "secret" under "baylox_workflow_history" must be configured: '.self::SECRET_INFO];
        yield 'empty secret' => [['secret' => ''], 'The path "baylox_workflow_history.secret" cannot contain an empty value, but got "".'];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[Test]
    #[DataProvider('valuesOfTheWrongType')]
    public function configurationValuesMustHaveTheTypeTheServicesExpect(array $config, string $expectedMessage): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($expectedMessage);

        self::processConfiguration($config);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function valuesOfTheWrongType(): iterable
    {
        yield 'numeric secret' => [['secret' => 42], 'Invalid type for path "baylox_workflow_history.secret". Expected "string", but got "int".'];
        yield 'fractional timeout' => [['secret' => self::SECRET, 'lock' => ['timeout' => 2.5]], 'Invalid type for path "baylox_workflow_history.lock.timeout". Expected "int", but got "float".'];
        yield 'fractional retry delay' => [['secret' => self::SECRET, 'lock' => ['retry_delay' => 2.5]], 'Invalid type for path "baylox_workflow_history.lock.retry_delay". Expected "int", but got "float".'];
    }

    #[Test]
    public function lockWaitsFiveSecondsAndRetriesEveryTenMillisecondsByDefault(): void
    {
        $config = self::processConfiguration(['secret' => self::SECRET]);

        self::assertSame([5000, 10], self::lockDurations($config));
    }

    /**
     * @param array<string, int> $lock
     */
    #[Test]
    #[DataProvider('durationsBelowTheirMinimum')]
    public function lockDurationsCannotGoBelowTheirMinimum(array $lock, string $expectedMessage): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($expectedMessage);

        self::processConfiguration(['secret' => self::SECRET, 'lock' => $lock]);
    }

    /**
     * @return iterable<string, array{array<string, int>, string}>
     */
    public static function durationsBelowTheirMinimum(): iterable
    {
        yield 'negative timeout' => [['timeout' => -1], 'The value -1 is too small for path "baylox_workflow_history.lock.timeout". Should be greater than or equal to 0'];
        yield 'retry delay of zero' => [['retry_delay' => 0], 'The value 0 is too small for path "baylox_workflow_history.lock.retry_delay". Should be greater than or equal to 1'];
    }

    /**
     * @param array<string, int> $lock
     * @param array{int, int}    $expectedDurations
     */
    #[Test]
    #[DataProvider('durationsAtTheirMinimum')]
    public function lockDurationsAcceptTheirMinimum(array $lock, array $expectedDurations): void
    {
        $config = self::processConfiguration(['secret' => self::SECRET, 'lock' => $lock]);

        self::assertSame($expectedDurations, self::lockDurations($config));
    }

    /**
     * @return iterable<string, array{array<string, int>, array{int, int}}>
     */
    public static function durationsAtTheirMinimum(): iterable
    {
        yield 'single try' => [['timeout' => 0], [0, 10]];
        yield 'shortest pause' => [['retry_delay' => 1], [5000, 1]];
    }

    #[Test]
    public function secretReachesTheHasherWithoutAContainerParameter(): void
    {
        $container = self::loadExtension(['secret' => self::SECRET]);

        self::assertSame(self::SECRET, $container->getDefinition('baylox_workflow_history.hasher')->getArgument(0));
        self::assertNotContains(self::SECRET, $container->getParameterBag()->all());
    }

    #[Test]
    public function lockDurationsReachTheChainLock(): void
    {
        $container = self::loadExtension(['secret' => self::SECRET, 'lock' => ['timeout' => 250, 'retry_delay' => 7]]);

        $definition = $container->getDefinition('baylox_workflow_history.chain_lock');
        self::assertSame([250, 7], [$definition->getArgument(2), $definition->getArgument(3)]);
    }

    #[Test]
    public function waitIsMeasuredByTheBundleClock(): void
    {
        $container = self::loadExtension(['secret' => self::SECRET]);

        self::assertEquals(new Reference('baylox_workflow_history.clock'), $container->getDefinition('baylox_workflow_history.chain_lock')->getArgument(1));
    }

    #[Test]
    public function noBundleServiceIsPublic(): void
    {
        $container = self::loadExtension(['secret' => self::SECRET]);

        $public = array_filter($container->getDefinitions(), static fn (Definition $definition): bool => $definition->isPublic() && !$definition->isSynthetic());

        self::assertSame([], array_keys($public));
    }

    #[Test]
    public function bundleClockFollowsTheClockSetForTests(): void
    {
        $container = self::loadExtension(['secret' => self::SECRET]);
        $mockClock = new MockClock('2026-01-15 10:30:00');
        Clock::set($mockClock);

        $clock = $container->get('baylox_workflow_history.clock');

        self::assertInstanceOf(ClockInterface::class, $clock);
        self::assertEquals($mockClock->now(), $clock->now());
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<mixed>
     */
    private static function processConfiguration(array $config): array
    {
        $extension = self::createExtension();
        self::assertInstanceOf(ConfigurationExtensionInterface::class, $extension);
        $configuration = $extension->getConfiguration([], self::createContainer());
        self::assertNotNull($configuration);

        return (new Processor())->processConfiguration($configuration, [$config]);
    }

    /**
     * @param array<mixed> $config
     *
     * @return array{mixed, mixed} the timeout and the retry delay
     */
    private static function lockDurations(array $config): array
    {
        self::assertIsArray($config['lock']);

        return [$config['lock']['timeout'] ?? null, $config['lock']['retry_delay'] ?? null];
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function loadExtension(array $config): ContainerBuilder
    {
        $container = self::createContainer();
        self::createExtension()->load([$config], $container);

        return $container;
    }

    private static function createExtension(): ExtensionInterface
    {
        $extension = (new BayloxWorkflowHistoryBundle())->getContainerExtension();
        self::assertNotNull($extension);

        return $extension;
    }

    private static function createContainer(): ContainerBuilder
    {
        return new ContainerBuilder(new ParameterBag(['kernel.environment' => 'test', 'kernel.build_dir' => sys_get_temp_dir()]));
    }
}
