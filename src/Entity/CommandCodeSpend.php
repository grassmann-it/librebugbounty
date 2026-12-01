<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'commandcode_spend')]
class CommandCodeSpend
{
    #[ORM\Id]
    #[ORM\Column(length: 36)]
    public string $id;

    #[ORM\Column]
    public int $reserved;

    #[ORM\Column(nullable: true)]
    public ?int $charged;
}
