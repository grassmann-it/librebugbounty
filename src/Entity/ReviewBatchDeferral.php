<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** History of manual inventory deferrals, retained across later Review changes. */
#[ORM\Entity]
#[ORM\Table(name: 'finding_review_batch_deferral')]
class ReviewBatchDeferral
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Finding::class)]
    #[ORM\JoinColumn(name: 'finding_id', nullable: false, onDelete: 'CASCADE')]
    public Finding $finding;

    #[ORM\Id]
    #[ORM\Column]
    public int $revision;

    #[ORM\Column(length: 32)]
    public string $reason;

    #[ORM\Column(type: 'datetime_immutable')]
    public \DateTimeImmutable $changedAt;
}
