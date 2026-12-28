<?php

declare(strict_types=1);

namespace Baylox\WorkflowHistoryBundle\Tests\App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\InheritanceType('SINGLE_TABLE')]
#[ORM\DiscriminatorMap(['parent' => self::class, 'child' => ChildSubject::class])]
class AssignedIdSubject
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'string')]
        public readonly mixed $id,
    ) {
    }
}
