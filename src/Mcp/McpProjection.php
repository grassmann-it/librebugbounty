<?php

declare(strict_types=1);

namespace App\Mcp;

final class McpProjection
{
    public static function id(mixed $id): ?string
    {
        return is_string($id) && preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', $id) ? $id : null;
    }

    public static function hash(mixed $hash): ?string
    {
        return is_string($hash) && preg_match('/^[a-f0-9]{64}$/D', $hash) ? $hash : null;
    }

    public static function reason(mixed $reason): ?string
    {
        if ($reason === null) return null;
        return in_array($reason, [
            'research_budget', 'research_uncertain', 'route_budget', 'budget_reached', 'contact_choice_cost',
            'mcp_access_denied', 'mcp_budget_exceeded', 'held',
            'contact_decision', 'bundle_contact', 'route_contact_choice', 'revision_unchanged', 'review_decision',
            'review_unresolved', 'external_fix_open', 'writer_failed', 'review_failed', 'deferred', 'gmail_ready',
            'draft_sent', 'draft_removed', 'duplicate_finding', 'merged_into', 'stale', 'form_only', 'route_writer',
            'route_reviewer', 'route_contact', 'route_cribrum', 'error_lead_pending', 'recipient_mx_missing',
            'recipient_mx_null', 'recipient_dns_unknown', 'legacy_protected', 'operator_contacted', 'follow_up_contact',
            'rejected_content', 'replace_ready', 'duplicate', 'contact_choice_mailbox_evidence', 'hold',
            'contact_choice_no_evidence', 'contact_choice_foreign', 'contact_choice_foreign_own_page', 'security_txt_invalid',
        ], true) ? $reason : 'other';
    }

    public static function utc(mixed $value): ?string
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $stamp = (int) $value;
        } elseif (is_string($value) && preg_match('/\A\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)?\z/', $value)) {
            $stamp = strtotime($value.' UTC');
        } else {
            return null;
        }
        return $stamp === false || $stamp < 1 || $stamp > 253402300799 ? null : gmdate('Y-m-d\TH:i:s\Z', $stamp);
    }
}
