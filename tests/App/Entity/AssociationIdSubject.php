<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class AssociationIdSubject
{
    public function __construct(
        #[ORM\Id]
        #[ORM\OneToOne]
        public readonly GeneratedIdSubject $owner,
    ) {
    }
}
