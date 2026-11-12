<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle;

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\DoctrineOrmMappingsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

final class BayloxWorkflowHistoryBundle extends AbstractBundle
{
    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(DoctrineOrmMappingsPass::createXmlMappingDriver([
            $this->getPath().'/config/doctrine' => 'Baylox\WorkflowHistoryBundle\Entity',
        ]));
    }
}
