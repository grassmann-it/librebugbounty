<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Short-lived receipt written in the same transaction as the intake. */
#[ORM\Entity]
#[ORM\Table(name: 'intake_request_receipt')]
#[ORM\Index(name: 'idx_intake_receipt_recorded', columns: ['recorded_at'])]
class IntakeRequestReceipt
{
    #[ORM\Id]
    #[ORM\Column(length: 36)]
    public string $id;

    #[ORM\Column(length: 36)]
    public string $findingId;

    #[ORM\Column(type: 'boolean')]
    public bool $stored;

    #[ORM\Column(type: 'integer')]
    public int $recordedAt;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $browserId;

    #[ORM\Column(length: 36, nullable: true)]
    public ?string $sessionId;

    #[ORM\Column(type: 'integer', nullable: true)]
    public ?int $generation;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $requestHash = null;
}
