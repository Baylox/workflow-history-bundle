<?php

declare(strict_types=1);

use Baylox\WorkflowHistoryBundle\Tests\App\TestKernel;
use Doctrine\Deprecations\Deprecation;
use Symfony\Component\Filesystem\Filesystem;

require dirname(__DIR__).'/vendor/autoload.php';

Deprecation::ignoreDeprecations('https://github.com/doctrine/orm/pull/12780'); // asks for an opt-in that the lowest supported versions lack

(new Filesystem())->remove(dirname((new TestKernel('test', true))->getCacheDir()));
