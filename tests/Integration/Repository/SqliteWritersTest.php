<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Integration\Repository;

use Baylox\WorkflowHistoryBundle\Repository\HistoryRecordRepository;
use Baylox\WorkflowHistoryBundle\Tests\App\TestKernel;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;

final class SqliteWritersTest extends TestCase
{
    private string $database;
    private TestKernel $kernel;
    private TestKernel $otherKernel;

    protected function setUp(): void
    {
        $this->database = (new Filesystem())->tempnam(sys_get_temp_dir(), 'workflow_history_');
        $this->kernel = $this->bootKernel();
        $this->otherKernel = $this->bootKernel();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        $this->otherKernel->shutdown();
        (new Filesystem())->remove([$this->database, $this->database.'-wal', $this->database.'-shm']);
    }

    #[Test]
    #[DataProvider('journalModes')]
    public function lockedChainIsClosedToTheOtherWriters(string $journalMode): void
    {
        $this->createDatabase($journalMode);
        $writer = self::repository($this->kernel);
        $otherWriter = self::repository($this->otherKernel);

        $this->expectException(LockWaitTimeoutException::class);

        $writer->transactional(static function () use ($writer, $otherWriter): void {
            $writer->tryLockChain();
            $otherWriter->transactional($otherWriter->tryLockChain(...));
        });
    }

    #[Test]
    #[DataProvider('journalModes')]
    public function chainIsOpenAgainOnceTheTransactionEnds(string $journalMode): void
    {
        $this->createDatabase($journalMode);
        $writer = self::repository($this->kernel);
        $otherWriter = self::repository($this->otherKernel);
        $writer->transactional($writer->tryLockChain(...));

        $locked = $otherWriter->transactional($otherWriter->tryLockChain(...));

        self::assertTrue($locked);
    }

    #[Test]
    public function chainCanBeLockedWhenTheApplicationAddedAGeneratedColumn(): void
    {
        $this->createDatabase('WAL');
        $connection = self::registry($this->kernel)->getConnection();
        self::assertInstanceOf(Connection::class, $connection);
        $connection->executeStatement('ALTER TABLE baylox_workflow_history ADD COLUMN day TEXT GENERATED ALWAYS AS (substr(occurred_at, 1, 10)) VIRTUAL');
        $writer = self::repository($this->kernel);

        $locked = $writer->transactional($writer->tryLockChain(...));

        self::assertTrue($locked);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function journalModes(): iterable
    {
        yield 'rollback journal' => ['DELETE'];
        yield 'write-ahead log' => ['WAL'];
    }

    private function bootKernel(): TestKernel
    {
        $url = 'sqlite:///'.$this->database;
        $kernel = new TestKernel('sqlite_'.basename($this->database), false, static function (ContainerConfigurator $container) use ($url): void {
            $container->extension('doctrine', ['dbal' => ['url' => $url]]);
        });
        $kernel->boot();

        return $kernel;
    }

    private function createDatabase(string $journalMode): void
    {
        $entityManager = self::registry($this->kernel)->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->getConnection()->executeStatement('PRAGMA journal_mode = '.$journalMode);
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $otherConnection = self::registry($this->otherKernel)->getConnection();
        self::assertInstanceOf(Connection::class, $otherConnection);
        $otherConnection->executeStatement('PRAGMA busy_timeout = 0');
    }

    private static function repository(TestKernel $kernel): HistoryRecordRepository
    {
        return new HistoryRecordRepository(self::registry($kernel));
    }

    private static function registry(TestKernel $kernel): ManagerRegistry
    {
        $registry = $kernel->getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);

        return $registry;
    }
}
