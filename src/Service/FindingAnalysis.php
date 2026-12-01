<?php

declare(strict_types=1);

namespace App\Service;

use App\Pipeline\FindingState\EvidenceState;
use App\Value\CribrumBadgeCatalog;

/** Describes the affected feature without carrying request values or source artifacts. */
final class FindingAnalysis
{
    public const LABELS = [
        'feature' => 'Betroffene Funktion',
        'endpoint' => 'Endpunkt',
        'parameter' => 'Parameternamen',
        'finding_type' => 'Fundtyp',
        'status' => 'Cribrum-Status',
        'impact' => 'Mögliche Auswirkung',
        'fix' => 'Behebungshinweis',
        'evidence' => 'Belegreferenz',
    ];

    public const TYPES = [
        'xss' => 'Cross-Site Scripting',
        'sql_injection' => 'SQL-Injection',
        'local_file_inclusion' => 'Local File Inclusion',
        'remote_file_inclusion' => 'Remote File Inclusion',
        'information_disclosure' => 'Offenlegung interner Informationen',
        'error_disclosure' => 'Offenlegung interner Fehlermeldungen',
        'stack_trace' => 'Offenlegung eines Stacktraces',
    ];

    public const STATUSES = ['confirmed' => 'Bestätigt', 'suspected' => 'Verdacht', 'observed' => 'Beobachtet', 'unknown' => 'Offen'];
    private const OWASP = 'https://cheatsheetseries.owasp.org/cheatsheets/';
    private const GUIDANCE = [
        'xss' => [
            'Fremder Code kann im Browser von Nutzenden im Kontext der Website ausgeführt werden.',
            'Kodiere Ausgaben passend zum HTML-, Attribut- oder JavaScript-Kontext und verwende sichere DOM-APIs.',
            'Cross_Site_Scripting_Prevention_Cheat_Sheet.html',
        ],
        'sql_injection' => [
            'Eingaben können Datenbankabfragen beeinflussen und dadurch unbefugten Datenzugriff ermöglichen.',
            'Verwende parametrisierte Abfragen mit korrekter Parameterbindung.',
            'SQL_Injection_Prevention_Cheat_Sheet.html',
        ],
        'file_inclusion' => [
            'Anwendungsfremde Dateien können in die Verarbeitung gelangen.',
            'Ordne zulässige Include-Ziele serverseitig fest zu und verwende keine frei wählbaren Pfade oder URLs.',
            'Input_Validation_Cheat_Sheet.html',
        ],
        'information_disclosure' => [
            'Öffentliche Ausgaben können interne technische Informationen preisgeben.',
            'Gib öffentlich nur allgemeine Fehlermeldungen aus und protokolliere technische Details serverseitig.',
            'Error_Handling_Cheat_Sheet.html',
        ],
    ];

    private const FEATURES = [
        'Suchfunktion' => ['search', 'suche', 'searchform', 'searchquery'],
        'Anmeldung' => ['login', 'log-in', 'signin', 'sign-in', 'auth', 'anmeldung', 'wp-login'],
        'Kontaktformular' => ['contact', 'kontakt', 'contact-form', 'contactform', 'wpcf7'],
        'Newsletter' => ['newsletter', 'subscribe', 'subscription', 'unsubscribe'],
        'Sortierung und Filter' => ['sort', 'order', 'orderby', 'filter', 'sorting'],
        'Paginierung' => ['page', 'paged', 'pagination'],
        'WordPress-Administration' => ['wp-admin'],
        'WordPress-Schnittstelle' => ['wp-json', 'rest_route', 'admin-ajax'],
        'WordPress-Inhalt' => ['wp-content', 'wp-includes'],
    ];
    private const PARAMETER_FEATURES = [
        's' => 'Suchfunktion', 'q' => 'Suchfunktion', 'search' => 'Suchfunktion', 'query' => 'Suchfunktion',
        'login' => 'Anmeldung', 'user' => 'Anmeldung', 'username' => 'Anmeldung',
        'contact' => 'Kontaktformular', 'newsletter' => 'Newsletter', 'sort' => 'Sortierung und Filter',
        'order' => 'Sortierung und Filter', 'orderby' => 'Sortierung und Filter', 'filter' => 'Sortierung und Filter',
        'page' => 'Paginierung', 'p' => 'Paginierung', 'paged' => 'Paginierung', 'rest_route' => 'WordPress-Schnittstelle',
    ];

    public function analyze(
        string $url,
        string $declared,
        array $badges,
        array $requestNames = [],
        array $protectedValues = [],
        ?string $typeOverride = null,
    ): array {
        $location = $this->location($url, $requestNames, $protectedValues);
        $parameters = $location['parameters'];
        $feature = $this->feature($location['path'], $parameters);
        $candidates = array_filter($badges, static fn (array $badge): bool => isset(self::TYPES[$badge['code']])
            && isset(self::STATUSES[$badge['state']]) && $badge['state'] !== 'unknown' && !($badge['conflict'] ?? false));
        usort($candidates, static fn (array $a, array $b): int =>
            [$b['qualifiedComponent'], EvidenceState::rank($b['state'])] <=> [$a['qualifiedComponent'], EvidenceState::rank($a['state'])]);
        $declared = CribrumBadgeCatalog::canonicalCode($declared === 'reflected_xss' ? 'xss' : $declared);
        $type = $typeOverride ?? $candidates[0]['code'] ?? (isset(self::TYPES[$declared]) ? $declared : null);
        $byType = array_column($candidates, null, 'code');
        $badge = $byType[$type] ?? null;
        $claimSource = ($badge['origin'] ?? '') === 'claim:manual' || str_contains($badge['origin'] ?? '', 'claim:manual_sql')
            ? 'Manueller Cribrum-Claim' : 'Cribrum';

        $refs = [];
        foreach ($badge['evidenceRefs'] ?? [] as $ref) {
            if (in_array($ref['kind'] ?? null, ['http_observation', 'behavior_fact', 'worker_proof', 'legacy_member'], true)
                && is_string($ref['id'] ?? null) && preg_match('/^[a-f0-9-]{16,64}$/iD', $ref['id'])) {
                $refs[] = $ref['kind'].':'.$ref['id'];
            }
        }

        $parameterSource = $requestNames !== [] ? 'URL und gespeicherte Parameternamen' : 'URL-Parameternamen';
        $fields = [
            'feature' => $feature,
            'endpoint' => self::field($location['endpoint'], 'URL-Pfad', 'Hoch'),
            'parameter' => self::field($parameters ?: null, $parameterSource, count($parameters) === 1 ? 'Mittel' : 'Niedrig'),
            'finding_type' => self::field($type, $badge ? $claimSource : 'Falltyp', $badge ? 'Hoch' : 'Mittel'),
            'status' => self::field($badge['state'] ?? null, $claimSource, 'Hoch'),
            'evidence' => self::field($refs[0] ?? null, $claimSource, 'Hoch'),
        ];

        $guidance = self::guidance($type);
        $fields['impact'] = self::field($guidance[0] ?? null, 'Allgemeine Auswirkung des Fundtyps', 'Mittel');
        $fields['fix'] = self::field($guidance[1] ?? null, 'OWASP', 'Hoch');

        return [
            'fields' => array_replace(array_fill_keys(array_keys(self::LABELS), []), $fields),
            'evidenceChoices' => array_values(array_unique($refs)),
            'scope' => ['scheme' => $location['scheme'], 'host' => $location['host']],
            'featureHints' => $this->featureHints($location['path'], $parameters),
        ];
    }

    public static function field(mixed $value, string $source, string $confidence): array
    {
        return $value === null ? ['value' => null, 'source' => null, 'confidence' => null] : compact('value', 'source', 'confidence');
    }

    public static function guidance(?string $type): ?array
    {
        return self::GUIDANCE[match ($type) {
            'local_file_inclusion', 'remote_file_inclusion' => 'file_inclusion',
            'information_disclosure', 'error_disclosure', 'stack_trace' => 'information_disclosure',
            default => $type,
        }] ?? null;
    }

    public static function fixLink(?string $type): ?string
    {
        $guidance = self::guidance($type);
        return $guidance === null ? null : self::OWASP.$guidance[2];
    }

    public static function safeEndpoint(string $authority, string $path): bool
    {
        if (strlen($authority) > 260 || strlen($path) > 512 || !preg_match('#^(/[A-Za-z0-9_.~-]{0,80})+$#D', $path)) {
            return false;
        }

        $parsed = parse_url('https://'.$authority.'/');
        $host = $parsed['host'] ?? '';
        return $authority === $host.(isset($parsed['port']) ? ':'.$parsed['port'] : '')
            && (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
                || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false);
    }

    public static function safeParameter(string $value): bool
    {
        return (bool) preg_match('/^[a-zA-Z_][a-zA-Z0-9_.-]{0,63}(?:\[[a-zA-Z0-9_-]{0,24}\]){0,2}$/D', $value);
    }

    public static function safeFeature(string $value): bool
    {
        return mb_strlen($value) <= 80 && (bool) preg_match('/^\p{L}[\p{L}\p{M} -]*$/uD', $value);
    }

    public static function safeProse(string $value): bool
    {
        return mb_strlen($value) <= 320 && (bool) preg_match('/^\p{L}[\p{L}\p{M}\p{N} .,!-]*$/uD', $value);
    }

    /** One-item groups retain ambiguous locations. Possible duplicates always require review. */
    public function group(array $analyses, array $operatorByFinding = []): array
    {
        $groups = [];
        foreach ($analyses as $findingId => $analysis) {
            $fields = array_map(static fn (array $field): mixed => $field['value'], $analysis['fields']);
            $host = $analysis['scope']['host'];
            $operator = $operatorByFinding[$findingId] ?? null;
            $scope = $operator !== null ? 'operator:'.$operator : ($host === null ? 'finding:'.$findingId : 'host:'.$host);
            $parameter = count($fields['parameter'] ?? []) === 1 ? $fields['parameter'][0] : null;
            $endpoint = $fields['endpoint'];
            $type = $fields['finding_type'];
            $key = $host !== null && $endpoint !== null && $parameter !== null && $type !== null
                ? ReportRoundCatalog::json([$analysis['scope']['scheme'], $analysis['scope']['method'] ?? null, $host, $endpoint, $parameter, $type, $fields['feature']])
                : $findingId;
            $groups[$scope][$key][] = $findingId;
        }

        return array_map(static fn (array $byLocation): array => array_values($byLocation), $groups);
    }

    private function location(string $url, array $requestNames, array $protectedValues): array
    {
        $parts = preg_match('/[\x00-\x1f\x7f]/D', $url) ? [] : parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $authority = $host.(isset($parts['port']) ? ':'.$parts['port'] : '');
        $path = ($parts['path'] ?? '') ?: '/';
        $supported = in_array($scheme, ['http', 'https'], true) && self::safeEndpoint($authority, '/');
        // Even a syntactically ordinary path can carry a stored probe marker.
        $safePath = $supported && self::safeEndpoint($authority, $path)
            && !array_filter($protectedValues, static fn (string $value): bool => $value !== ''
                && (strlen($value) < 3 ? in_array($value, explode('/', $path), true) : str_contains($path, $value)));
        $queryNames = array_map(static fn (string $part): string => rawurldecode(explode('=', $part, 2)[0]), explode('&', $parts['query'] ?? ''));
        $parameters = [];
        foreach ([...$queryNames, ...$requestNames] as $name) {
            if (self::safeParameter($name) && !in_array($name, $protectedValues, true)) {
                $parameters[$name] = $name;
                if (count($parameters) >= 32) {
                    break;
                }
            }
        }

        return [
            'scheme' => $supported ? $scheme : null,
            'host' => $supported ? $host : null,
            'path' => $safePath ? $path : '',
            'endpoint' => $safePath ? $authority.$path : null,
            'parameters' => array_values($parameters),
        ];
    }

    private function feature(string $path, array $parameters): array
    {
        $segments = array_map(static fn (string $part): string => pathinfo($part, PATHINFO_FILENAME), explode('/', strtolower($path)));
        $pathMatches = [];
        foreach (self::FEATURES as $label => $terms) {
            if (array_intersect($terms, $segments)) {
                $pathMatches[] = $label;
            }
        }
        if (count($pathMatches) > 1) {
            $specific = array_values(array_diff($pathMatches, ['WordPress-Administration', 'WordPress-Inhalt']));
            $pathMatches = $specific ?: $pathMatches;
        }
        if (count($pathMatches) === 1) {
            return self::field($pathMatches[0], 'Heuristik aus URL-Pfad', 'Mittel');
        }

        $parameterMatches = array_intersect_key(self::PARAMETER_FEATURES, array_flip(array_map('strtolower', $parameters)));
        $choices = array_values(array_unique($parameterMatches));
        if (count($choices) === 1 && ($pathMatches === [] || in_array($choices[0], $pathMatches, true))) {
            return self::field($choices[0], 'Heuristik aus Parameternamen', 'Niedrig');
        }

        return self::field(null, '', '');
    }

    private function featureHints(string $path, array $parameters): array
    {
        $tokens = preg_split('/[^a-z0-9]+/', strtolower($path.' '.implode(' ', $parameters)), flags: PREG_SPLIT_NO_EMPTY);
        foreach (array_map('strtolower', $parameters) as $name) {
            $hint = match ($name) {
                's', 'q', 'query' => 'search',
                'user', 'username' => 'login',
                'order', 'orderby' => 'sort',
                'p' => 'page',
                default => null,
            };
            if ($hint !== null) {
                $tokens[] = $hint;
            }
        }
        return array_values(array_intersect(
            ['search', 'suche', 'login', 'signin', 'auth', 'account', 'profile', 'register', 'contact', 'kontakt', 'newsletter',
                'subscribe', 'sort', 'filter', 'page', 'paged', 'shop', 'catalog', 'product', 'checkout', 'cart', 'category', 'wp'],
            $tokens,
        ));
    }
}
