<?php

declare(strict_types=1);

namespace App\Pipeline\FindingState;

use App\Entity\Finding;

/** Read model for the E5 transition already recorded by the retest service. */
final class RetestReviewState
{
    public const MANUAL_REVIEW = 'manual_review';
    public const FIXED = 'fixed';
    public const EXPIRED_MESSAGE = 'Die Prüffrist ist abgelaufen. Der Fall bleibt behoben.';

    public static function deadlineExpired(?\DateTimeImmutable $dueAt, \DateTimeImmutable $now): bool
    {
        return $dueAt !== null && $dueAt <= $now;
    }

    public static function openAutomaticFixSql(): string
    {
        return "(f.status = 'fixed' AND f.fixed_review_due_at > :now)";
    }

    public static function windowKey(Finding $finding): ?string
    {
        $dueAt = $finding->getFixedReviewDueAt();

        return $dueAt === null ? null : $dueAt->format(DATE_ATOM).'/'.$finding->getFixedReviewObservationId();
    }
}
