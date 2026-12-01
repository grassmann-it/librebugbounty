<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'disclosure_spend')]
#[ORM\Index(name: 'disclosure_spend_budget', columns: ['budget_id'])]
#[ORM\Index(name: 'disclosure_spend_provider', columns: ['provider'])]
class DisclosureSpend
{
    #[ORM\Id]
    #[ORM\Column(length: 36)]
    public string $id;

    #[ORM\Column(length: 36, nullable: true)]
    public ?string $budgetId;

    #[ORM\Column(length: 32)]
    public string $provider;

    #[ORM\Column]
    public int $reserved;

    #[ORM\Column(nullable: true)]
    public ?int $charged;

    #[ORM\Column(options: ['default' => false])]
    public bool $findingAnalysis = false;

    #[ORM\Column(options: ['default' => false])]
    public bool $contactChoice = false;
}
