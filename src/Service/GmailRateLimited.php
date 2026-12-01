<?php

declare(strict_types=1);

namespace App\Service;

final class GmailRateLimited extends \DomainException
{
    public const CODE = 'gmail_rate_limited';

    public function __construct(
        public readonly int $retryAfter,
        public readonly bool $safeToRetry,
        public readonly bool $replacementJournalClear = false,
        public readonly bool $beforeDispatch = false,
    ) {
        parent::__construct(self::CODE);
    }

    public static function fromResponse(array $response): ?self
    {
        if (($response['ok'] ?? null) !== false || ($response['error_code'] ?? null) !== self::CODE) return null;
        $seconds = $response['retry_after'] ?? null;
        return new self(is_int($seconds) && $seconds > 0 ? min($seconds, 2147483647) : 30,
            ($response['safe_to_retry'] ?? null) === true, ($response['replacement_pending'] ?? null) === false);
    }
}
