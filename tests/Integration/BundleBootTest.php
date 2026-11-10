<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\Integration;

use Baylox\WorkflowHistoryBundle\BayloxWorkflowHistoryBundle;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class BundleBootTest extends KernelTestCase
{
    #[Test]
    public function kernelBootsWithTheBundleRegistered(): void
    {
        $kernel = self::bootKernel();

        self::assertInstanceOf(BayloxWorkflowHistoryBundle::class, $kernel->getBundle('BayloxWorkflowHistoryBundle'));
    }
}
