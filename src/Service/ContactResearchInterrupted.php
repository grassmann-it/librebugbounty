<?php

declare(strict_types=1);

namespace App\Service;

final class ContactResearchInterrupted extends \LogicException
{
    public const LEASE_EXPIRED = 'lease_expired';
    public const JOB_STATE_CHANGED = 'job_state_changed';
    public const BINDING_MISMATCH = 'binding_mismatch';
    public const WORKER_RESTART = 'worker_restart';
    public const WORKER_REPLACED = 'worker_replaced';

    public function __construct(public readonly string $reason, string $message = ContactResearchError::LEASE)
    {
        parent::__construct($message);
    }
}
