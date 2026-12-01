<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;

final class RecipientEvidence
{
    public const MISSING_QUOTE = 'kein Zitat gespeichert';
    public const BACKFILL_VERSION = 2;

    public static function forDraft(Connection $db, string $finding, array $basis, string $recipient, bool $bindBundleSource = false): array
    {
        if (isset($basis['platformContact'])) {
            $raw = $db->fetchOne('SELECT details FROM disclosure_stage_run WHERE id=?', [$basis['bundleRun'] ?? null]);
            $evidence = self::platform(json_decode($raw ?: '{}', true, flags: JSON_THROW_ON_ERROR), $recipient, $basis['platformContact']['source']);
        } else {
            $route = self::selectedRoute($db, $finding, $basis, $recipient);
            if ($route && !ContactRouteService::sameMailbox($route['destination'], $recipient)) {
                $provenance = json_decode($route['provenance'], true, flags: JSON_THROW_ON_ERROR);
                if (($provenance['lookup'] ?? null) === ContactRouteService::OPERATOR_MANUAL) $route = false;
            }
            $evidence = $route ? self::stored($db, $route) : self::entry(null, null, null);
        }
        $evidence['url'] = self::url($evidence['url']);
        if ($bindBundleSource) {
            $source = self::bundleSource($basis);
            if ($evidence['url'] !== $source) $evidence = self::entry($source, null, null);
        } elseif ($evidence['url'] !== null) {
            $evidence['url'] = strtok($evidence['url'], '?#');
        }

        return ['address'=>$recipient] + $evidence + ($evidence['quote'] === null ? ['note'=>self::MISSING_QUOTE] : []);
    }

    public static function selectedRoute(Connection $db, string $finding, array $basis, string $recipient): array|false
    {
        return $db->fetchAssociative("SELECT * FROM finding_contact_route WHERE finding_id=? AND revision=?
            AND channel='email' AND destination=? COLLATE NOCASE", [$finding, $basis['emailContact']['revision'] ?? null, $recipient]);
    }

    public static function bundleRoute(array $basis): ?array
    {
        $contact = $basis['emailContact'];
        foreach ($basis['contactDecision']['routes'] ?? [] as $route) {
            if (isset($route['destination'], $route['revision']) && $route['revision'] === ($contact['revision'] ?? null)
                && ContactRouteService::sameMailbox($route['destination'], $contact['destination'])) return $route;
        }
        return null;
    }

    public static function bundleSource(array $basis): ?string
    {
        return self::url($basis['platformContact']['source'] ?? self::bundleRoute($basis)['source'] ?? null);
    }

    public static function platform(array $details, string $recipient, string $source): array
    {
        $lookup = $details['platformResearch'] ?? [];
        $provider = isset($lookup['metadata']['local_page']) ? 'published_page' : 'security_txt';
        $evidence = self::discovery($lookup, $recipient, $source, $provider, $details['platformResearchFetchedAt'] ?? null);
        $contact = $lookup['contacts'][0] ?? [];
        if ($evidence['quote'] === null && isset($details['manualBundle']['platform']) && ($contact['source'] ?? null) === $source
            && ($contact['masked_quote_verified'] ?? null) === true) {
            $evidence['quote'] = self::manualPlatformQuote($contact, $recipient);
        }
        return $evidence;
    }

    public static function manualPlatformQuote(array $contact, string $address): ?string
    {
        $quote = $contact['literal_quote'] ?? null;
        $verifiedAddress = $contact['value'] ?? null;
        return self::excerpt($quote, $address, stored: false)
            ?? (($contact['masked_quote_verified'] ?? null) === true && is_string($quote) && $quote !== ''
                && is_string($verifiedAddress) && ContactRouteService::sameMailbox($verifiedAddress, $address) ? $quote : null);
    }

    public static function stored(Connection $db, array $route, bool $searchHistory = false): array
    {
        $provenance = json_decode($route['provenance'], true, flags: JSON_THROW_ON_ERROR);
        $recipient = $route['destination'];
        $web = $provenance['ai_web'] ?? [];
        $source = self::url($route['source'] ?? $web['source'] ?? null);
        $provider = $provenance['provider'] ?? $provenance['origin'] ?? null;
        $date = $provenance['fetched_at'] ?? null;
        $backfilled = $provenance['recipient_evidence'] ?? [];
        $operatorManual = ($provenance['lookup'] ?? null) === ContactRouteService::OPERATOR_MANUAL;
        $evidence = self::entry($source, $provider, $date);

        $attempt = $provenance['attempt_id'] ?? null;
        $owner = $provenance['bundle_source'][0] ?? $route['finding_id'];
        if (is_string($attempt)) {
            $row = $db->fetchAssociative('SELECT provider, fetched_at, result FROM contact_discovery WHERE id=? AND finding_id=?', [$attempt, $owner]);
            if ($row) {
                $operatorManual = $operatorManual || $row['provider'] === ContactRouteService::OPERATOR_MANUAL;
                $evidence = self::fromAttempt($row, $recipient, $source, $provenance['provider'] ?? null, $operatorManual);
                if ($evidence['quote'] !== null) return $evidence;
                $source = $evidence['url'] ?? $source;
                $provider = $evidence['provider'] ?? $provider;
                $date = $evidence['fetched_at'] ?? $date;
            }
        }
        $quote = self::backfilledExcerpt($backfilled, $recipient, caseSensitiveLocalPart: $operatorManual);
        if ($quote !== null) {
            return self::entry(self::url($backfilled['url'] ?? null) ?? $source,
                $backfilled['provider'] ?? $provider, $backfilled['fetched_at'] ?? $date, $quote);
        }
        $quote = self::contactExcerpt($provenance, $web, $recipient, $operatorManual);
        if ($quote !== null) return self::entry($source, $provider, $date, $quote);
        if ($searchHistory && $source !== null) {
            $history = $db->iterateAssociative('SELECT provider, fetched_at, result FROM contact_discovery WHERE finding_id IN (?,?)
                AND id<>? ORDER BY fetched_at DESC,rowid DESC', [$owner, $route['finding_id'], $attempt ?? '']);
            foreach ($history as $row) {
                $candidate = self::fromAttempt($row, $recipient, $source, null, $operatorManual);
                if ($candidate['quote'] !== null) return $candidate;
            }
        }
        return $evidence + (isset($backfilled['status']) ? ['status'=>'unbelegt'] : []);
    }

    private static function fromAttempt(array $row, string $address, ?string $source, ?string $provider, bool $operatorManual): array
    {
        $result = json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR);
        $provider = $row['provider'] === 'security_txt' && isset($result['metadata']['local_page']) ? 'published_page' : ($provider ?? $row['provider']);
        return self::discovery($result, $address, $source, $provider, $row['fetched_at'],
            caseSensitiveLocalPart: $operatorManual || $row['provider'] === ContactRouteService::OPERATOR_MANUAL);
    }

    private static function discovery(array $result, string $address, ?string $source, string $provider, ?string $date,
        bool $caseSensitiveLocalPart = false): array
    {
        $available = $source;
        foreach ($result['contacts'] ?? [] as $contact) {
            if (($contact['channel'] ?? null) !== 'email') continue;
            $value = preg_replace('/^mailto:/i', '', $contact['value'] ?? '');
            $matches = $caseSensitiveLocalPart ? ContactRouteService::sameMailbox($value, $address) : strcasecmp($value, $address) === 0;
            if (!$matches) continue;
            $web = $contact['ai_web'] ?? [];
            $url = self::url($web['source'] ?? $contact['source'] ?? $result['source'] ?? null);
            if ($source !== null && $url !== null && strtok($url, '#') !== strtok($source, '#')) continue;
            $available ??= $url;
            $quote = self::contactExcerpt($contact, $web, $address, $caseSensitiveLocalPart);
            if ($quote !== null) return self::entry($url ?? $source, $provider, $date, $quote);
        }
        return self::entry($available, $provider, $date);
    }

    private static function contactExcerpt(array $contact, array $web, string $address, bool $caseSensitiveLocalPart): ?string
    {
        // The page reader checks the complete visible text before cutting this excerpt.
        foreach ([$contact, $web] as $source) {
            if (array_key_exists('literal_quote', $source)) {
                return self::excerpt($source['literal_quote'], $address, stored: false, caseSensitiveLocalPart: $caseSensitiveLocalPart);
            }
        }
        $evidence = $web['evidence'] ?? null;
        return self::excerpt($contact['quote'] ?? null, $address, caseSensitiveLocalPart: $caseSensitiveLocalPart)
            ?? self::excerpt($web['quote'] ?? null, $address, caseSensitiveLocalPart: $caseSensitiveLocalPart)
            ?? self::excerpt(is_array($evidence) ? ($evidence['quote'] ?? null) : $evidence, $address, caseSensitiveLocalPart: $caseSensitiveLocalPart);
    }

    public static function excerpt(mixed $text, string $address, bool $stored = true, bool $caseSensitiveLocalPart = false): ?string
    {
        if (!is_string($text)) return null;
        if ($stored && preg_match('/<[a-z][^>]*>/i', $text)) $text = PublishedContactPage::visibleText($text);
        // Legacy parser quotes can end their context in the middle of a visible address.
        if ($stored && preg_match('/(?:^|\s)'.self::parserSuffix($address).'\s*$/iuD', trim($text))) return null;
        return PublishedContactPage::literalAddressExcerpt($text, $address, caseSensitiveLocalPart: $caseSensitiveLocalPart);
    }

    public static function backfilledExcerpt(array $evidence, string $address, bool $caseSensitiveLocalPart = false): ?string
    {
        if (($evidence['version'] ?? null) !== self::BACKFILL_VERSION) return null;
        return self::excerpt($evidence['quote'] ?? null, $address, stored: false, caseSensitiveLocalPart: $caseSensitiveLocalPart);
    }

    private static function parserSuffix(string $address): string
    {
        // Contact discovery appends mailto and Cloudflare addresses. Its length cap can truncate the closing parenthesis.
        return '\\((?:mailto:)?'.preg_quote($address, '/').'(?:\\)|…)?';
    }

    public static function entry(?string $url, ?string $provider, ?string $fetchedAt, ?string $quote = null): array
    {
        return ['url'=>$url, 'quote'=>$quote, 'provider'=>$provider, 'fetched_at'=>$fetchedAt];
    }

    private static function url(mixed $url): ?string
    {
        return ContactSourceEvidence::host($url) === null ? null : $url;
    }
}
