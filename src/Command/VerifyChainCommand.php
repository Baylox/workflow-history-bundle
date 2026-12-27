<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Command;

use Baylox\WorkflowHistoryBundle\Verification\ChainVerifierInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: self::NAME, description: self::DESCRIPTION)]
final class VerifyChainCommand extends Command
{
    public const NAME = 'workflow-history:verify';
    public const DESCRIPTION = 'Verifies the hash chain of the workflow history';

    public function __construct(
        private readonly ChainVerifierInterface $verifier,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<'HELP'
            The <info>%command.name%</info> command reads the whole history chain in order of position,
            recomputes the hash of every record and stops at the first faulty one:
            an altered record or hash, a missing, repeated or invalid position, an unknown hash version
            or a record that cannot be read.

            It exits with a non-zero code when the chain is broken, so it can run in a scheduled job.

            The chain alone cannot tell that its latest records were deleted:
            keep a copy of the last hash elsewhere to detect it.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $result = $this->verifier->verify();

        if (null === $result->fault) {
            $io->success('The history chain is intact. Records verified: '.$result->verifiedRecords.'.');

            return Command::SUCCESS;
        }

        $io->error('The history chain is broken at position '.$result->fault->position.': '.$result->fault->reason->description().'. The records before it are intact.');

        return Command::FAILURE;
    }
}
