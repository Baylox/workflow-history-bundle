<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class CompositeIdSubject
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public readonly int $tenant,
        #[ORM\Id]
        #[ORM\Column]
        public readonly int $number,
    ) {
    }
}
