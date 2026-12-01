<?php

declare(strict_types=1);

namespace App\Service;

use App\Pipeline\Operator\OperatorDirectory;
use Doctrine\DBAL\Connection;

final class WriterContactDecision
{
    public static function forRoute(Connection $db, string $finding, string $host, array $route, ?string $pageLanguage = null,
        ?array $platformLookup = null): array
    {
        $lookup = $platformLookup;
        $source = $platformLookup['source'] ?? null;
        $origin = null;
        if ($platformLookup === null) {
            $stored = $db->fetchAssociative('SELECT destination,source,provenance,person FROM finding_contact_route WHERE finding_id=? AND revision=?',
                [$finding, $route['revision']]);
            if ($stored) {
                $source = $stored['source'];
                $origin = ContactOrigin::forFinding($db, $finding, selection: $stored, selectedPublicationOnly: true);
                $provenance = json_decode($stored['provenance'] ?? '{}', true);
                if (is_string($stored['person']) && !empty($provenance['ai_web']['person_verified'])) {
                    $origin['person'] = $stored['person'];
                    unset($origin['personFromTitle'], $origin['personFromHome']);
                }
                if (isset($provenance['attempt_id'])) {
                    $lookup = json_decode((string) $db->fetchOne("SELECT result FROM contact_discovery WHERE id=? AND finding_id=?",
                        [$provenance['attempt_id'], $provenance['bundle_source'][0] ?? $finding]), true);
                }
            }
        }
        $metadata = $lookup['metadata'] ?? [];
        $publishedContact = false;
        $selectedContact = [];
        foreach ($lookup['contacts'] ?? [] as $contact) {
            $value = preg_replace('/^mailto:/i', '', (string) ($contact['value'] ?? ''));
            if (($contact['channel'] ?? null) === 'email' && strcasecmp($value, $route['destination']) === 0) {
                $selectedContact = $contact;
                $publishedContact = true;
                break;
            }
        }
        $sameSource = is_string($source) && $source === ($selectedContact['ai_web']['source'] ?? $lookup['source'] ?? null) && $publishedContact;
        $preferences = $sameSource && EmailWritingBlocks::isSecurityTxt($source) ? ($lookup['languages'] ?? []) : [];
        $role = $origin['role'] ?? '';
        if ($role === '' && EmailWritingBlocks::isSecurityTxt($source)) $role = 'security';
        if ($role === '' && preg_match('/^abuse@/i', $route['destination']) && $source !== null) $role = 'abuse';
        $country = $origin['seat'] ?? ($sameSource ? ($metadata['operator_country'] ?? null) : null);
        if ($country === null && $db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='operator_host'")) {
            try {
                $country = (new OperatorDirectory($db))->resolve($host, null, new \DateTimeImmutable())['territory'] ?? null;
            } catch (\InvalidArgumentException) {
                $country = null;
            }
        }
        $country = is_string($country) && preg_match('/^[A-Z]{2}$/iD', $country) ? strtoupper($country) : null;
        $contactLanguage = $sameSource ? ($metadata['contact_language'] ?? $metadata['operator_language'] ?? null) : null;
        if (($route['relation'] ?? null) === 'direct' && $platformLookup === null) $contactLanguage ??= $pageLanguage;
        return [
            'destination'=>$route['destination'], 'revision'=>$route['revision'], 'source'=>$source,
            'relation'=>$route['relation'] ?? 'direct', 'purpose'=>$role, 'country'=>$country,
            'preferences'=>array_values(array_filter((array) $preferences, 'is_string')),
            'contactLanguage'=>is_string($contactLanguage) ? $contactLanguage : null,
            'publishedSecurityTxt'=>EmailWritingBlocks::isSecurityTxt($source)
                || ($platformLookup === null && self::publishedSecurityTxt($db, $finding)),
        ] + array_intersect_key($origin ?? [], array_flip(['operator', 'brand', 'person', 'mailboxRole', 'mailboxRelationship']));
    }

    public static function publishedSecurityTxt(Connection $db, string $finding): bool
    {
        $result = $db->fetchOne("SELECT result FROM contact_discovery WHERE finding_id=? AND provider='security_txt'
            ORDER BY fetched_at DESC, rowid DESC LIMIT 1", [$finding]);
        $lookup = is_string($result) ? json_decode($result, true) : null;
        return ($lookup['status'] ?? null) === 'found' && EmailWritingBlocks::isSecurityTxt($lookup['source'] ?? null);
    }

    public static function routesPublishSecurityTxt(array $routes): bool
    {
        foreach ($routes as $route) {
            if (!empty($route['publishedSecurityTxt']) || EmailWritingBlocks::isSecurityTxt($route['source'] ?? null)) return true;
        }
        return false;
    }

    public static function language(array $routes, string $configured): array
    {
        $allowed = EmailPreparationService::LANGUAGES;
        $prefer = [];
        $explicit = false;
        foreach ($routes as $route) {
            $preferences = array_map(self::primaryLanguage(...), $route['preferences']);
            if ($preferences) {
                $explicit = true;
                $allowed = array_values(array_intersect($allowed, $preferences));
            }
            $documented = self::primaryLanguage($route['contactLanguage'] ?? '');
            if ($documented !== '') $prefer[$documented] = true;
        }
        if ($allowed === []) return ['language'=>$configured, 'source'=>'conflicting_preferences', 'conflict'=>true];
        $documented = count($prefer) === 1 ? array_key_first($prefer) : null;
        if (in_array($documented, $allowed, true)) return ['language'=>$documented, 'source'=>$explicit ? 'security_txt' : 'contact'];
        if (!$explicit && $documented !== null) return ['language'=>'en', 'source'=>'fallback'];
        return ['language'=>in_array($configured, $allowed, true) ? $configured : $allowed[0], 'source'=>$explicit ? 'security_txt' : 'configured'];
    }

    public static function pageLanguage(?string $html): ?string
    {
        if ($html === null || !preg_match('/<html\b[^>]*\s(?:xml:)?lang\s*=\s*["\']?([a-z]{2,8}(?:-[a-z0-9]{1,8})*)(?=[\s"\'>])/i', substr($html, 0, 8192), $match)) return null;
        return self::primaryLanguage($match[1]);
    }

    private static function primaryLanguage(string $value): string
    {
        return strtolower(explode('-', $value, 2)[0]);
    }
}
