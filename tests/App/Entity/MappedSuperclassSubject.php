<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\MappedSuperclass]
readonly class MappedSuperclassSubject
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public string $id,
    ) {
    }
}
