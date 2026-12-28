<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class CompositeIdSubject
{
    #[ORM\Id]
    #[ORM\Column]
    public int $tenant = 1;

    #[ORM\Id]
    #[ORM\Column]
    public int $number = 1;
}
