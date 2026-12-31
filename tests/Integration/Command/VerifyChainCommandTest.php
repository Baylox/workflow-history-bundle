<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Integration\Command;

use Baylox\WorkflowHistoryBundle\Chain\ChainAppenderInterface;
use Baylox\WorkflowHistoryBundle\Command\VerifyChainCommand;
use Baylox\WorkflowHistoryBundle\Record\TransitionRecord;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class VerifyChainCommandTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $schemaTool = new SchemaTool($entityManager);
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);

        $this->connection = $entityManager->getConnection();
    }

    #[Test]
    public function intactChainPasses(): void
    {
        self::appendRecords(4);

        $tester = self::verifyChain();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('The history chain is intact. Records verified: 4.', self::flatten($tester->getDisplay()));
        self::assertStringContainsString('Last position: 4 Last hash: '.$this->hashAt(4), self::flatten($tester->getDisplay()));
    }

    #[Test]
    public function emptyChainPasses(): void
    {
        $tester = self::verifyChain();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('The history chain is intact. Records verified: 0.', self::flatten($tester->getDisplay()));
        self::assertStringNotContainsString('Last', $tester->getDisplay());
    }

    /**
     * @param list<string> $tampering
     */
    #[Test]
    #[DataProvider('tamperings')]
    public function firstFaultyPositionIsNamed(array $tampering, string $expectedError): void
    {
        self::appendRecords(4);
        foreach ($tampering as $statement) {
            $this->connection->executeStatement($statement);
        }

        $tester = self::verifyChain();

        self::assertSame(VerifyChainCommand::CHAIN_BROKEN, $tester->getStatusCode());
        self::assertStringContainsString($expectedError, self::flatten($tester->getDisplay()));
        self::assertStringNotContainsString('Last hash', $tester->getDisplay());
    }

    #[Test]
    public function chainThatGrewSinceTheExpectedHashPasses(): void
    {
        self::appendRecords(3);
        $expectedHash = $this->hashAt(3);
        self::appendRecords(2);

        $tester = self::verifyChain(['--expected-hash' => $expectedHash]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Records verified: 5.', self::flatten($tester->getDisplay()));
    }

    #[Test]
    #[TestWith([0], 'deleted')]
    #[TestWith([2], 'deleted then replaced')]
    public function latestRecordsDeletedSinceTheExpectedHashAreDetected(int $replacements): void
    {
        self::appendRecords(4);
        $expectedHash = $this->hashAt(4);
        $this->connection->executeStatement('DELETE FROM baylox_workflow_history WHERE position >= 3');
        self::appendRecords($replacements);

        $tester = self::verifyChain(['--expected-hash' => $expectedHash]);

        self::assertSame(VerifyChainCommand::CHAIN_BROKEN, $tester->getStatusCode());
        self::assertStringContainsString('The history chain is broken: no record has the expected hash. Either its latest records were deleted or replaced, or this hash comes from another chain.', self::flatten($tester->getDisplay()));
    }

    #[Test]
    #[TestWith([''], 'empty')]
    #[TestWith(['e21b118d'], 'shortened')]
    public function malformedExpectedHashIsRefused(string $expectedHash): void
    {
        $tester = self::verifyChain(['--expected-hash' => $expectedHash]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('The expected hash must be 64 lowercase hexadecimal characters.', self::flatten($tester->getDisplay()));
    }

    #[Test]
    public function expectedHashOptionWithoutValueIsRefused(): void
    {
        $this->expectException(InvalidOptionException::class);
        $this->expectExceptionMessage('The "--expected-hash" option requires a value.');

        self::verifyChain(['--expected-hash' => null]);
    }

    #[Test]
    public function verificationThatCannotRunDoesNotExitAsABrokenChain(): void
    {
        $this->connection->executeStatement('DROP TABLE baylox_workflow_history');
        $application = new Application(self::$kernel ?? self::bootKernel());
        $application->setAutoExit(false);

        $exitCode = $application->run(new ArrayInput(['command' => VerifyChainCommand::NAME]), new NullOutput());

        self::assertNotContains($exitCode, [Command::SUCCESS, Command::INVALID, VerifyChainCommand::CHAIN_BROKEN]);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function tamperings(): iterable
    {
        yield 'modified record' => [
            ["UPDATE baylox_workflow_history SET actor = 'mallory' WHERE position = 2"],
            'The history chain is broken at position 2: the record or its hash was altered. The records before it are intact.',
        ];
        yield 'modified hash' => [
            ["UPDATE baylox_workflow_history SET hash = '".str_repeat('0', 64)."' WHERE position = 3"],
            'The history chain is broken at position 3: the record or its hash was altered. The records before it are intact.',
        ];
        yield 'deleted record' => [
            ['DELETE FROM baylox_workflow_history WHERE position = 2'],
            'The history chain is broken at position 2: the record is missing. The records before it are intact.',
        ];
        yield 'deleted first record' => [
            ['DELETE FROM baylox_workflow_history WHERE position = 1'],
            'The history chain is broken at position 1: the record is missing. The records before it are intact.',
        ];
        yield 'record moved to the end' => [
            ['UPDATE baylox_workflow_history SET position = 10 WHERE position = 2'],
            'The history chain is broken at position 2: the record is missing. The records before it are intact.',
        ];
        yield 'records swapped' => [
            [
                'UPDATE baylox_workflow_history SET position = 10 WHERE position = 2',
                'UPDATE baylox_workflow_history SET position = 2 WHERE position = 3',
                'UPDATE baylox_workflow_history SET position = 3 WHERE position = 10',
            ],
            'The history chain is broken at position 2: the record or its hash was altered. The records before it are intact.',
        ];
        yield 'record repeated once the primary key is gone' => [
            [
                'CREATE TABLE without_primary_key AS SELECT * FROM baylox_workflow_history',
                'DROP TABLE baylox_workflow_history',
                'ALTER TABLE without_primary_key RENAME TO baylox_workflow_history',
                'INSERT INTO baylox_workflow_history SELECT * FROM baylox_workflow_history WHERE position = 2',
            ],
            'The history chain is broken at position 2: the position appears more than once. The records before it are intact.',
        ];
        yield 'record forged before the first position' => [
            ["INSERT INTO baylox_workflow_history (position, workflow_name, subject_class, subject_id, transition_name, from_places, to_places, actor, occurred_at, comment, hash, hash_version) SELECT 0, workflow_name, subject_class, subject_id, 'refund', from_places, to_places, 'mallory', occurred_at, comment, hash, hash_version FROM baylox_workflow_history WHERE position = 1"],
            'The history chain is broken at position 0: the position is below 1. The records before it are intact.',
        ];
        yield 'unknown hash version' => [
            ['UPDATE baylox_workflow_history SET hash_version = 99 WHERE position = 4'],
            'The history chain is broken at position 4: no hasher is registered for the hash version of the record. The records before it are intact.',
        ];
        yield 'places that are not a list of strings' => [
            ["UPDATE baylox_workflow_history SET from_places = '[[\"cart\"]]' WHERE position = 3"],
            'The history chain is broken at position 3: the record cannot be read. The records before it are intact.',
        ];
        yield 'places replaced by a JSON null' => [
            ["UPDATE baylox_workflow_history SET from_places = 'null' WHERE position = 3"],
            'The history chain is broken at position 3: the record cannot be read. The records before it are intact.',
        ];
        yield 'unreadable record' => [
            ["UPDATE baylox_workflow_history SET to_places = '\"paid\"' WHERE position = 2"],
            'The history chain is broken at position 2: the record cannot be read. The records before it are intact.',
        ];
    }

    /**
     * @param array<string, string|null> $options
     */
    private static function verifyChain(array $options = []): CommandTester
    {
        $application = new Application(self::$kernel ?? self::bootKernel());
        $tester = new CommandTester($application->find('workflow-history:verify'));
        $tester->execute($options, ['verbosity' => OutputInterface::VERBOSITY_NORMAL]);

        return $tester;
    }

    private function hashAt(int $position): string
    {
        $hash = $this->connection->fetchOne('SELECT hash FROM baylox_workflow_history WHERE position = ?', [$position]);
        self::assertIsString($hash);

        return $hash;
    }

    private static function appendRecords(int $count): void
    {
        $appender = self::getContainer()->get('test.baylox_workflow_history.chain_appender');
        self::assertInstanceOf(ChainAppenderInterface::class, $appender);

        for ($subjectId = 1; $subjectId <= $count; ++$subjectId) {
            $appender->append(new TransitionRecord(
                workflowName: 'order',
                subjectClass: 'App\Entity\Order',
                subjectId: (string) $subjectId,
                transitionName: 'pay',
                from: ['cart'],
                to: ['paid'],
                actor: 'alice',
                occurredAt: new \DateTimeImmutable('2026-01-15T10:30:00+00:00'),
                comment: null,
            ));
        }
    }

    private static function flatten(string $display): string
    {
        return (string) preg_replace('/\s+/', ' ', str_replace(['[OK]', '[ERROR]'], '', $display));
    }
}
