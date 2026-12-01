<?php

declare(strict_types=1);

namespace App\Service;

use League\Uri\Uri;

final class WriterCaseLocation
{
    /** Resolve only paths present in the stored evidence. Keep the spelling of the selected path. */
    public static function resolve(?string $endpoint, ?string $source, array $control, ?string $observedPath = null): array
    {
        $path = self::path($endpoint);
        if ($path === null) return ['path'=>null, 'source'=>null];
        if ($source === 'Manuelle Korrektur') return ['path'=>$path, 'source'=>'corrected_route'];

        $formTarget = self::formTarget($path, $control, self::path($observedPath));
        $prefix = '';
        $segments = explode('/', trim($path, '/'));
        foreach ($segments as $index => $segment) {
            $stem = pathinfo($segment, PATHINFO_FILENAME);
            $identifier = preg_match('/^(?:(?:id)?\d+(?:-.+)?|[0-9a-f]{8,}(?:-[0-9a-f]{4,}){0,4}|\d{4}-\d{2}(?:-\d{2})?)$/iD', $stem);
            $category = $index > 0 && preg_match('/^(?:category|categories|categorie|cat|kategorie[n]?|topics?|tags?|themen)$/iD', $segments[$index - 1]);
            $object = $index > 0 && preg_match('/^(?:item|product|artikel|record|objekt|detail)s?$/iD', $segments[$index - 1]);
            $candidate = $prefix.'/'.$segment;
            if ($identifier || (!$formTarget && ($category || $object))) {
                $prefix = $prefix === '' ? null : $prefix;
                return ['path'=>$prefix, 'source'=>$prefix === null ? null : 'route_prefix', 'discarded'=>$path];
            }
            $prefix = $candidate;
        }
        return ['path'=>$path, 'source'=>$formTarget ? 'form_target' : 'observed_route'];
    }

    private static function formTarget(string $path, array $control, ?string $observedPath): bool
    {
        $action = $control['action'] ?? null;
        if ($action === null || !empty($control['ambiguous'])) return false;
        // An empty action is bound to the document that contained the form.
        if ($action === '') return $observedPath === $path;
        if (!FindingAnalysis::safeEndpoint('case.invalid', '/'.ltrim($action, '/'))
            || str_starts_with($action, '//')) return false;
        return Uri::new('https://case.invalid'.($observedPath ?? $path))->resolve($action)->getPath() === $path;
    }

    private static function path(?string $endpoint): ?string
    {
        if ($endpoint === null || $endpoint === '') return null;
        $slash = strpos($endpoint, '/');
        if ($slash === false) return null;
        $path = substr($endpoint, $slash);
        return !str_starts_with($path, '//') && FindingAnalysis::safeEndpoint('case.invalid', $path) ? $path : null;
    }

    public static function homePage(?string $path, ?string $html): bool
    {
        return $path === '/' && $html !== null
            && preg_match('~<body\b[^>]*\sclass=["\'](?:[^"\']*\s)?(?:home|is-home|home-page)(?:\s[^"\']*)?["\']~i', substr($html, 0, 65536)) === 1;
    }

    /**
     * Resolve stored input evidence without copying the affected segment into the writing context.
     *
     * @return array{type: 'path_segment', position: int, prefix: ?string}|array{type: 'ambiguous'}|null
     */
    public static function pathInput(string $url, ?string $payload, ?string $marker, array $requestParams): ?array
    {
        $needles = [];
        foreach ([$payload, $marker === null ? null : trim($marker)] as $value) {
            if ($value === null || trim($value) === '') continue;
            $needles[] = $value;
            $needles[] = rawurldecode($value);
        }
        if (!$needles) return null;
        $needles = array_unique($needles);

        $parts = parse_url($url);
        $path = $parts['path'] ?? '';
        // Split before decoding, so a percent-encoded slash stays inside its original segment.
        $segments = str_starts_with($path, '/') ? explode('/', substr($path, 1)) : [];
        $decoded = array_map(rawurldecode(...), $segments);
        $matches = array_keys(array_filter($decoded, static fn (string $segment): bool => self::containsInput($segment, $needles)));
        $ambiguous = ['type'=>'ambiguous'];
        if (count($matches) > 1) return $ambiguous;
        $decodedPath = '/'.implode('/', $decoded);
        foreach ($needles as $needle) {
            // A partial marker in one segment cannot establish the location of a payload spanning segments.
            if ($segments && str_contains($needle, '/') && str_contains($decodedPath, $needle)
                && (!$matches || !str_contains($decoded[$matches[0]], $needle))) return $ambiguous;
        }

        // The payload or marker also in the fragment means the reflected input cannot be pinned to the path.
        if ($matches && isset($parts['fragment']) && (self::containsInput($parts['fragment'], $needles)
            || self::containsInput(rawurldecode($parts['fragment']), $needles))) return $ambiguous;
        foreach (explode('&', $parts['query'] ?? '') as $pair) {
            [$name, $value] = explode('=', $pair, 2) + [1=>''];
            // Decode to a fixed point, at least as deep as the parameter resolver, so an encoded carrier is never mistaken for the path.
            if (self::containsDecoded($name, $needles) || ($matches && self::containsDecoded($value, $needles))) return $ambiguous;
        }
        foreach ($requestParams as $name => $values) {
            if (self::containsDecoded((string) $name, $needles)) return $ambiguous;
            foreach ((array) $values as $value) {
                if ($matches && is_string($value) && self::containsDecoded($value, $needles)) return $ambiguous;
            }
        }
        if (!$matches) return null;

        $index = $matches[0];
        $prefix = $index === 0 ? '/' : '/'.implode('/', array_slice($segments, 0, $index)).'/';
        return ['type'=>'path_segment', 'position'=>$index + 1, 'prefix'=>self::path($prefix)];
    }

    /** Checks every decoding layer of a value (up to eight, until it stops changing). */
    private static function containsDecoded(string $value, array $needles): bool
    {
        for ($i = 0; $i < 8; ++$i) {
            if (self::containsInput($value, $needles)) return true;
            $next = urldecode($value);
            if ($next === $value) return false;
            $value = $next;
        }
        return self::containsInput($value, $needles);
    }

    private static function containsInput(string $value, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($value, $needle)) return true;
        }
        return false;
    }

    public static function missingRequiredInput(array $member): bool
    {
        return $member['requiresParameter'] && $member['parameters'] === [] && self::pathSegment($member) === null;
    }

    public static function pathSegment(array $member): ?array
    {
        return ($member['inputLocation']['type'] ?? null) === 'path_segment' ? $member['inputLocation'] : null;
    }

    public static function sharedPathSegmentOpening(array $members, string $language): ?string
    {
        $segments = array_unique(array_map(self::pathSegment(...), $members), SORT_REGULAR);
        if (count($segments) !== 1 || ($segment = reset($segments)) === null) return null;

        $location = self::pathSegmentPhrase($segment, $language);
        return $language === 'de' ? "Auf jeder unten aufgeführten Installation ist $location betroffen."
            : "On each installation listed below, the affected input is $location.";
    }

    private static function pathSegmentPhrase(array $segment, string $language): string
    {
        $prefix = $segment['prefix'];
        // Right after the domain, "the path segment after '/'" reads like a fragment; name it as the first path segment.
        if ($prefix === '/') {
            return $language === 'de' ? 'das erste Pfadsegment direkt nach dem Domainnamen in der URL'
                : 'the first path segment directly after the domain name in the URL';
        }
        if ($language === 'de') {
            return ($prefix === null ? 'das Pfadsegment an Position '.$segment['position'] : 'das Pfadsegment nach „'.$prefix.'“').' in der URL';
        }
        return ($prefix === null ? 'the path segment at position '.$segment['position'] : 'the path segment after “'.$prefix.'”').' in the URL';
    }

    public static function opening(array $parameters, ?string $path, string $language, ?array $pathSegment = null): string
    {
        if ($pathSegment !== null) {
            return ($language === 'de' ? 'Betroffen ist ' : 'The issue affects ').self::pathSegmentPhrase($pathSegment, $language).'.';
        }
        if ($parameters === []) return '';
        $de = $language === 'de';
        $quote = static fn (string $value): string => $de ? '„'.$value.'“' : '“'.$value.'”';
        $names = implode(', ', array_map($quote, $parameters));
        $prefix = $de ? (count($parameters) === 1 ? 'Betroffen ist der URL-Parameter ' : 'Betroffen sind die URL-Parameter ')
            : (count($parameters) === 1 ? 'The issue affects the URL parameter ' : 'The issue affects the URL parameters ');
        return $prefix.$names.($path === null ? '' : ($de ? ' unter ' : ' under ').$quote($path)).'.';
    }

    public static function bundleOpening(array $parameters, ?string $path, string $language, array $types, ?array $pathSegment = null): string
    {
        $de = $language === 'de';
        $quote = static fn (string $value): string => $de ? '„'.$value.'“' : '“'.$value.'”';
        $type = ucfirst(implode($de ? ' und ' : ' and ', $types));
        if ($pathSegment !== null) return $type.' – '.self::pathSegmentPhrase($pathSegment, $language).'.';
        $location = $path === null ? '' : ($de ? ' auf ' : ' on ').$quote($path);
        if (!$parameters) return $type.$location.'.';

        $names = array_map($quote, $parameters);
        $last = array_pop($names);
        $names = $names ? implode(', ', $names).($de ? ' und ' : ' and ').$last : $last;
        $parameter = $de ? 'Parameter' : (count($parameters) === 1 ? 'parameter' : 'parameters');
        return $type.' – '.$parameter.' '.$names.$location.'.';
    }

    public static function underQuotedPath(string $text, string $language = 'en'): string
    {
        return $language === 'de' ? preg_replace('~(?<!\S)auf(?=\h+„/)~u', 'unter', $text)
            : preg_replace('~(?<!\S)on(?=\h+["“„‘\']/)~iu', 'under', $text);
    }
}
