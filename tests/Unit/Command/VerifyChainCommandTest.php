<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Unit\Command;

use Baylox\WorkflowHistoryBundle\Command\VerifyChainCommand;
use Baylox\WorkflowHistoryBundle\Exception\UnreadableRecordException;
use Baylox\WorkflowHistoryBundle\Verification\ChainVerifierInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class VerifyChainCommandTest extends TestCase
{
    #[Test]
    #[DataProvider('failuresOtherThanAMalformedExpectedHash')]
    public function onlyAMalformedExpectedHashIsReportedAsInvalidInput(\Exception $failure): void
    {
        $verifier = self::createStub(ChainVerifierInterface::class);
        $verifier->method('verify')->willThrowException($failure);
        $tester = new CommandTester(new VerifyChainCommand($verifier));

        $this->expectExceptionObject($failure);

        $tester->execute([]);
    }

    /**
     * @return iterable<string, array{\Exception}>
     */
    public static function failuresOtherThanAMalformedExpectedHash(): iterable
    {
        yield 'invalid argument that is not of the bundle' => [new \InvalidArgumentException('The connection is not configured.')];
        yield 'other exception of the bundle' => [new UnreadableRecordException(3)];
    }
}
