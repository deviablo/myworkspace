<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Counter per area: when it rises, there is something new. Lets the browser poll cheaply (App\Service\Changes). */
#[ORM\Entity]
#[ORM\Table(name: 'revisions')]
class Revision
{
    public function __construct(
        #[ORM\Id, ORM\Column(length: 20)]
        private string $area,
        #[ORM\Column]
        private int $n = 0,
    ) {}

}
