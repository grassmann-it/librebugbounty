<?php

declare(strict_types=1);

namespace App\Service;

use App\Value\RegistrableDomain;

final class ContactSourceEvidence
{
    public const CONFIRM = 'Ich habe die Fremdquelle geprüft und möchte diesen Meldeweg übernehmen.';
    public const CONFIRM_REQUIRED = 'Prüfe die Fremdquelle und bestätige die Übernahme als Meldeweg.';

    public static function host(mixed $url): ?string
    {
        if (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL) || str_contains($url, '\\') || preg_match('/\s/', $url)) return null;
        $parts = parse_url($url);
        if (!isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)) return null;
        $host = strtolower(rtrim($parts['host'], '.'));
        return ValidationService::findingBrowserUrlMatches($url, $host) ? $host : null;
    }

    public static function isForeign(mixed $url, string $caseDomain): bool
    {
        $host = self::host($url);
        if ($host === null) return false;
        $domain = preg_replace('/^www\./', '', strtolower(rtrim($caseDomain, '.')));
        // The web provider corroborates operator evidence on the case host or its
        // www variant. An email address or a provider's claim alone proves no affiliation.
        return $host !== $domain && !str_ends_with($host, '.'.$domain);
    }

    public static function proofs(array $evidence): array
    {
        $proofs = ($evidence['provider'] ?? '') === 'hunter'
            ? ($evidence['hunter']['sources'] ?? [])
            : [['url' => $evidence['ai_web']['source'] ?? $evidence['source'] ?? '']];
        return is_array($proofs) ? array_filter($proofs, static fn ($proof) => is_array($proof) && self::host($proof['url'] ?? null) !== null) : [];
    }

    public static function webMailbox(array $contact, string $address, string $host, ?string $selectedSource = null): bool
    {
        $web = $contact['ai_web'] ?? [];
        $source = $web['source'] ?? null;
        $quote = $web['quote'] ?? null;
        return PublishedContactPage::sitePage($source, $host) !== null
            && ($selectedSource === null || $selectedSource === $source)
            && self::hasMailboxQuote($web, $quote, $address)
            && !self::credited($contact, $address, $host);
    }

    private static function hasMailboxQuote(array $evidence, mixed $quote, string $address): bool
    {
        return is_string($quote) && $quote !== ''
            && (($evidence['masked_quote_address'] ?? null) === strtolower($address)
                || PublishedContactPage::quoteContainsAddress($quote, $address));
    }

    public static function credited(array $contact, string $address, string $host): bool
    {
        $web = $contact['ai_web'] ?? [];
        $carrier = $contact['carrier'] ?? [];
        if (($carrier['exclusion'] ?? null) === 'agency_credit') return true;
        foreach ([$contact['quote'] ?? null, $contact['literal_quote'] ?? null, $contact['context'] ?? null,
            $web['quote'] ?? null, $web['literal_quote'] ?? null, $web['context'] ?? null,
            $carrier['evidence'] ?? null, $carrier['origin']['mailboxEvidence'] ?? null] as $text) {
            if (is_string($text) && PublishedContactPage::credited($text, $address, $host, mailboxContext: true)) return true;
        }
        return false;
    }

    public static function ownForeignContactBlock(string $host, string $address, array $contact, array $result, string $provider): bool
    {
        $host = strtolower(rtrim($host, '.'));
        $mailHost = RecipientDomainCheck::domain($address);
        if ($mailHost === null || (RegistrableDomain::forHost($mailHost) ?? $mailHost) === (RegistrableDomain::forHost($host) ?? $host)) {
            return false;
        }
        [$url, $type] = CarrierMailbox::source($contact, $result, $provider);
        if (!in_array($type, ['contact_page', 'contact', 'imprint'], true) || PublishedContactPage::sitePage($url, $host) === null) {
            return false;
        }
        $quote = CarrierMailbox::quote($contact);
        if (!self::hasMailboxQuote($contact['ai_web'] ?? $contact, $quote, $address) || self::credited($contact, $address, $host)) {
            return false;
        }
        $carrier = CarrierMailbox::stored($host, $address, $contact, $result, $provider);
        if (isset($carrier['origin'])) return false;
        return ($carrier['exclusion'] ?? null) !== 'contact_context'
            || !empty($contact['contact_block']) || self::contactBlockContext($quote);
    }

    public static function contactBlockContext(string $text): bool
    {
        return preg_match('/\b(?:tel(?:efoon|efon|ephone)?\.?|phone|e[ -]?mail(?:adres|adresse)?|adres(?:se|s)?|anschrift|kontaktdaten|contactgegevens)\s*[:+]|\b\d{4,5}\s+\p{L}/iu', $text) === 1;
    }

    public static function hasForeign(array $evidence, string $caseDomain): bool
    {
        foreach (self::proofs($evidence) as $proof) {
            if (self::isForeign($proof['url'], $caseDomain)) return true;
        }
        return false;
    }
}
