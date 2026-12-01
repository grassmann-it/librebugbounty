<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** One lifecycle and its resolution per locally issued Gmail receipt. */
#[ORM\Entity]
#[ORM\Table(name: 'gmail_draft_follow_up')]
#[ORM\Index(name: 'idx_gmail_follow_up_due', columns: ['status', 'due_at'])]
class GmailDraftFollowUp
{
    #[ORM\Id]
    #[ORM\Column(length: 36)]
    public string $attemptId;
    #[ORM\ManyToOne(targetEntity: Finding::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Finding $finding;
    #[ORM\Column(length: 16)]
    public string $status;
    #[ORM\Column(nullable: true)]
    public ?int $checkedAt = null;
    #[ORM\Column(nullable: true)]
    public ?int $dueAt = null;
    #[ORM\Column(nullable: true)]
    public ?int $sentAt = null;
    #[ORM\Column(length: 10, nullable: true)]
    public ?string $sentOn = null;
    #[ORM\Column(length: 128, nullable: true)]
    public ?string $sentMessageId = null;
    #[ORM\Column(length: 128, nullable: true)]
    public ?string $threadId = null;
    #[ORM\Column(length: 20, nullable: true)]
    public ?string $sentMatch = null;
    #[ORM\Column(length: 24, nullable: true)]
    public ?string $contactEvidence = null;
    #[ORM\Column(nullable: true)]
    public ?bool $contentVerified = null;
    #[ORM\Column(nullable: true)]
    public ?int $answeredAt = null;
    #[ORM\Column(nullable: true)]
    public ?int $replyCheckedAt = null;
    #[ORM\Column(nullable: true)]
    public ?int $resolvedAt = null;
    #[ORM\Column(length: 20, nullable: true)]
    public ?string $reason = null;
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $feedback = null;
    #[ORM\Column(length: 255, nullable: true)]
    public ?string $writerModel = null;
    #[ORM\Column(length: 64, nullable: true)]
    public ?string $styleId = null;
    #[ORM\Column(nullable: true)]
    public ?int $styleRevision = null;
    #[ORM\Column(length: 64, nullable: true)]
    public ?string $styleHash = null;
    #[ORM\Column(length: 36, nullable: true)]
    public ?string $contactRevision = null;
    #[ORM\Column(nullable: true)]
    public ?int $retestRequestedAt = null;
}
