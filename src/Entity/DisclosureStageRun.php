<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'disclosure_stage_run')]
#[ORM\UniqueConstraint(name: 'stage_case_revision', columns: ['finding_id', 'basis'])]
#[ORM\Index(name: 'stage_work', columns: ['state', 'updated_at'])]
class DisclosureStageRun
{
    #[ORM\Id]
    #[ORM\Column(length: 36)]
    public string $id;
    #[ORM\ManyToOne(targetEntity: Finding::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Finding $finding;
    #[ORM\Column(length: 64)]
    public string $basis;
    #[ORM\Column]
    public int $stage;
    #[ORM\Column]
    public int $target;
    #[ORM\Column(length: 24)]
    public string $state;
    #[ORM\Column(length: 64, nullable: true)]
    public ?string $reason;
    #[ORM\Column(type: 'text')]
    public string $details;
    #[ORM\Column(type: 'text')]
    public string $history;
    #[ORM\Column]
    public int $updatedAt;
}
