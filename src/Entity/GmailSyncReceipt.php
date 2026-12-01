<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'gmail_sync_receipt')]
#[ORM\Index(name: 'idx_gmail_sync_receipt_scope', columns: ['hostname', 'status'])]
class GmailSyncReceipt
{
    #[ORM\Id]
    #[ORM\Column(length: 64)]
    public string $id;
    #[ORM\Column(length: 254)]
    public string $account;
    #[ORM\Column(length: 36, nullable: true)]
    public ?string $findingId = null;
    #[ORM\Column(length: 253, nullable: true)]
    public ?string $hostname = null;
    #[ORM\Column(length: 36, nullable: true)]
    public ?string $operatorRef = null;
    #[ORM\Column(length: 128, nullable: true)]
    public ?string $draftId = null;
    #[ORM\Column(length: 128, nullable: true)]
    public ?string $messageId = null;
    #[ORM\Column(length: 255, nullable: true)]
    public ?string $marker = null;
    #[ORM\Column(length: 253, nullable: true)]
    public ?string $recipientDomain = null;
    #[ORM\Column(nullable: true)]
    public ?int $sentAt = null;
    #[ORM\Column(length: 16)]
    public string $status;
}
