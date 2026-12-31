<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Command;

use Baylox\WorkflowHistoryBundle\Exception\InvalidArgumentException;
use Baylox\WorkflowHistoryBundle\Verification\ChainFault;
use Baylox\WorkflowHistoryBundle\Verification\ChainVerifierInterface;
use Baylox\WorkflowHistoryBundle\Verification\FaultReason;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
#[AsCommand(name: self::NAME, description: self::DESCRIPTION)]
final class VerifyChainCommand extends Command
{
    public const NAME = 'workflow-history:verify';
    public const DESCRIPTION = 'Verifies the hash chain of the workflow history';
    /** EX_DATAERR of sysexits.h: 1 is also the exit code of an unexpected error. */
    public const CHAIN_BROKEN = 65;

    public function __construct(
        private readonly ChainVerifierInterface $verifier,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('expected-hash', null, InputOption::VALUE_REQUIRED, 'Last hash printed by an earlier verification')
            ->setHelp(<<<'HELP'
            The <info>%command.name%</info> command reads the whole history chain in order of position,
            recomputes the hash of every record and stops at the first faulty one:
            an altered record or hash, a missing, repeated or invalid position, an unknown hash version
            or a record that cannot be read.

            It exits with code 0 when the chain is intact and 65 when it is broken.
            Any other code means that the verification could not be completed.

            The chain alone cannot tell that its latest records were deleted. To detect it, keep a copy
            of the last hash elsewhere and pass it to the next verification:

              <info>%command.full_name% --expected-hash=...</info>

            Records added and deleted, or altered and restored, between two verifications remain undetected.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $expectedHash = $input->getOption('expected-hash');
        \assert(null === $expectedHash || \is_string($expectedHash));

        try {
            $result = $this->verifier->verify($expectedHash);
        } catch (InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::INVALID;
        }

        if (null === $result->fault) {
            $io->success('The history chain is intact. Records verified: '.$result->verifiedRecords.'.');
            if (null !== $result->lastHash) {
                $io->writeln('Last position: '.$result->verifiedRecords);
                $io->writeln('Last hash: '.$result->lastHash);
            }

            return Command::SUCCESS;
        }

        $io->error(self::describe($result->fault));

        return self::CHAIN_BROKEN;
    }

    private static function describe(ChainFault $fault): string
    {
        $position = null === $fault->position ? '' : ' at position '.$fault->position;
        $consequence = FaultReason::MissingExpectedHash === $fault->reason
            ? 'Either its latest records were deleted or replaced, or this hash comes from another chain.'
            : 'The records before it are intact.';

        return 'The history chain is broken'.$position.': '.$fault->reason->description().'. '.$consequence;
    }
}
