<?php

declare(strict_types=1);

use Baylox\WorkflowHistoryBundle\Tests\App\TestKernel;
use Symfony\Component\Filesystem\Filesystem;

require dirname(__DIR__).'/vendor/autoload.php';

(new Filesystem())->remove((new TestKernel('test', true))->getCacheDir());
