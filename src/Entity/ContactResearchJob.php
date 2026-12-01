<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'contact_research_job')]
#[ORM\Index(name: 'idx_contact_research_work', columns: ['state', 'created_at'])]
#[ORM\Index(name: 'idx_contact_research_case', columns: ['finding_id', 'created_at'])]
class ContactResearchJob
{
    #[ORM\Id]
    #[ORM\Column(length: 36)]
    public string $id;
    #[ORM\ManyToOne(targetEntity: Finding::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Finding $finding;
    #[ORM\Column(length: 64)]
    public string $provider;
    #[ORM\Column(length: 253)]
    public string $hostname;
    #[ORM\Column(length: 64)]
    public string $caseBinding;
    #[ORM\Column]
    public bool $consent;
    #[ORM\Column(options: ['default' => false])]
    public bool $worklistOnly = false;
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $webRevision = null;
    #[ORM\Column(length: 16)]
    public string $state;
    #[ORM\Column(type: 'datetime_immutable')]
    public \DateTimeImmutable $createdAt;
    #[ORM\Column(nullable: true)]
    public ?int $leaseUntil;
    #[ORM\Column(length: 36, nullable: true)]
    public ?string $claimToken = null;
    #[ORM\Column(nullable: true)]
    public ?int $claimedAt = null;
    #[ORM\Column(length: 64, nullable: true)]
    public ?string $claimedBy = null;
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $interruption = null;
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $error;
}
