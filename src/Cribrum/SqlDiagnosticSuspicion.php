<?php

declare(strict_types=1);

namespace App\Cribrum;

use App\Cribrum\Detector\CheckedRegex;
use App\Cribrum\Detector\HtmlEntityComparison;
use App\Cribrum\Detector\SqlTriageDetector;

/** Narrow suspicion from a native error location; never structural/execution evidence. */
final class SqlDiagnosticSuspicion
{
    public const RULE_ID = 'builtin/mysql-syntax-input-suffix';
    public const LOCATION_RULE_ID = 'builtin/sql-native-error-location';
    public const FAILED_QUERY_RULE_ID = 'builtin/sql-failed-query-input';
    private const MIN_SUFFIX = 32;
    private const MIN_PREFIX = 8;
    private const MAX_OMITTED_PREFIX = 8;
    private const APOSTROPHE = '(?:\x27|&(?:apos|\#0{0,5}39|\#x0{0,4}27);)';
    private const NEAR_START = '\bnear[ \t]+'.self::APOSTROPHE;
    private const NEAR_END = self::APOSTROPHE.'[ \t]+at line[ \t]+[1-9]\d{0,5}\b';
    private const NATIVE_ERROR = '~(?:\bSQLSTATE\[42000\]:[ \t]*Syntax error or access violation:[ \t]*1064[ \t]+)?You have an error in your SQL syntax;[ \t\r\n]+check the manual that corresponds to your (?:MySQL|MariaDB) server version for the right syntax to use[ \t\r\n]+'.self::NEAR_START.'([\s\S]{1,2048})'.self::NEAR_END.'(?=\s|<|$)~iu';
    private const CLIPPED_KEYWORDS = ['LIMIT', 'ORDER', 'GROUP', 'WHERE', 'HAVING', 'AND', 'OR', 'UNION', 'JOIN', 'OFFSET'];
    private const NATIVE_LOCATIONS = [
        'mysql' => '~\bYou have an error in your SQL syntax;\s+check the manual that corresponds to your (?:MySQL|MariaDB) server version for the right syntax to use\s+near[ \t]+\x27(?<fragment>[^\r\n]{1,2048}?)\x27[ \t]+at line[ \t]+[1-9]\d{0,5}\b~iu',
        '~\b(?:ERROR:[ \t]*(?:syntax error|unterminated quoted string) at or near|Incorrect syntax near|Falsche Syntax in der Nähe von)[ \t]+(?<delimiter>[\x27"])(?<fragment>[^\r\n]{1,512}?)\k<delimiter>(?=[.!;,\s<]|$)~iu',
        '~\bUnclosed quotation mark after the character string[ \t]+(?<delimiter>[\x27"])(?<fragment>[^\r\n]{1,512}?)\k<delimiter>(?=[.!;,\s<]|$)~iu',
        '~\bnear[ \t]+(?<delimiter>[\x27"])(?<fragment>[^\r\n]{1,512}?)\k<delimiter>:[ \t]*syntax error\b~iu',
    ];

    /** @param list<array> $observations Validated SQL diagnostics from this response. */
    public function suggestFromLocations(ObservationInput $input, array $observations): ?ClaimSuggestion
    {
        if ($observations === []) return null;

        $parameters = $this->parameters($input->url);
        $modified = array_filter($parameters, static fn (array $parameter): bool =>
            $parameter['unique'] && strpbrk($parameter['value'], "'\"") !== false
            && !SqlTriageDetector::hasSignature($parameter['value']));
        if ($modified === []) return null;

        $bindings = [];
        foreach ($observations as $observation) {
            if (($observation['attributes']['diagnosticClass'] ?? null) !== 'syntax'
                || !($observation['attributes']['blockComplete'] ?? false)) continue;
            $block = $observation['spans'][0];
            $comparison = HtmlEntityComparison::decode($block['excerpt']);
            $text = $comparison['text'];
            foreach (self::NATIVE_LOCATIONS as $family => $pattern) {
                CheckedRegex::matchAll($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
                foreach ($matches as $match) {
                    [$message, $messageAt] = $match[0];
                    [$fragment, $fragmentAt] = $match['fragment'];
                    $prefix = strip_tags(substr($text, 0, $messageAt));
                    if (CheckedRegex::match('~\b(?:DB\s+ERR|SELECT|UPDATE|INSERT|DELETE)\b~iu', $prefix)
                        || $this->suppliedDiagnostic($message, $parameters, $input->payload)) continue;
                    $retainedValues = array_filter(array_map(
                        fn (array $parameter): ?string => $this->retainedAtLocation($fragment, $parameter['value'])
                            ?? ($family === 'mysql' ? $this->retainedInMysqlSnippet($fragment, $parameter['value']) : null),
                        $modified,
                    ), static fn (?string $retained): bool => $retained !== null);
                    if (count($retainedValues) !== 1) continue;
                    $diagnostic = $this->locationSpan($block, $comparison, $messageAt, $message);
                    $retained = $this->locationSpan($block, $comparison, $fragmentAt, reset($retainedValues));
                    if ($diagnostic === null || $retained === null) continue;
                    $bindings[$diagnostic['start'].':'.$retained['start']] = [$diagnostic, $retained];
                }
            }
        }
        if (count($bindings) !== 1) return null;

        return new ClaimSuggestion(Taxonomy::SQL_INJECTION, Taxonomy::SUSPECTED, 88, [self::LOCATION_RULE_ID],
            ['A native database syntax error retained a modified parameter value at the reported error location.'], reset($bindings));
    }

    private function retainedAtLocation(string $fragment, string $value): ?string
    {
        if ($fragment === $value || $fragment === addslashes($value)) return $fragment;
        $retained = CheckedRegex::replace('~(?:\.\.\.|…)[ \t]*$~u', '', $fragment);
        if (CheckedRegex::matchAll('~[\pL\pN]~u', $retained) < 8) return null;

        if (strpbrk($retained, "'\"") !== false) {
            return str_starts_with($value, $retained) || str_ends_with($value, $retained) ? $retained : null;
        }

        // A syntax parser can consume a leading quote before reporting the
        // following token. Require the complete remaining value in that case.
        return in_array($value, ["'".$retained, '"'.$retained, $retained."'", $retained.'"'], true) ? $retained : null;
    }

    /** A failed result supports suspicion only when the diagnostic binds the modified value to its parameter. */
    public function suggestFromFailedQueries(ObservationInput $input, array $observations): ?ClaimSuggestion
    {
        $parameters = array_filter($this->parameters($input->url), static fn (array $parameter): bool =>
            $parameter['unique'] && strpbrk($parameter['value'], "'\"") !== false
            && CheckedRegex::matchAll('~[\pL\pN]~u', $parameter['value']) >= 4);
        if (!$parameters) return null;

        $matches = [];
        foreach ($observations as $observation) {
            if (!in_array($observation['attributes']['diagnosticClass'] ?? null, ['database_result_type', 'query_failure'], true)
                || empty($observation['attributes']['blockComplete'])) continue;
            $block = $observation['spans'][0];
            $comparison = HtmlEntityComparison::decode($block['excerpt']);
            $text = $comparison['text'];
            foreach ($parameters as $parameter) {
                $pattern = '~\bfor[ \t]+parameter[ \t]+'.preg_quote($parameter['name'], '~').'[ \t]*[=:][ \t]*'
                    .'(?<quote>["\x27])(?<value>'.preg_quote($parameter['value'], '~').')\k<quote>~u';
                if (CheckedRegex::match($pattern, $text, $match, PREG_OFFSET_CAPTURE) !== 1) continue;
                $value = $this->locationSpan($block, $comparison, $match['value'][1], $match['value'][0]);
                $diagnostic = $this->locationSpan($block, $comparison, 0, $text);
                if ($value === null || $diagnostic === null) continue;
                $matches[$diagnostic['start'].':'.$value['start']] = [$diagnostic, $value];
            }
        }
        if (count($matches) !== 1) return null;
        return new ClaimSuggestion(Taxonomy::SQL_INJECTION, Taxonomy::SUSPECTED, 82, [self::FAILED_QUERY_RULE_ID],
            ['A database diagnostic names a parameter and repeats its modified request value.'], reset($matches));
    }

    private function retainedInMysqlSnippet(string $fragment, string $value): ?string
    {
        // A native snippet can retain an entire input suffix and part of the
        // surrounding statement. Qualify only the bytes bound to the request.
        if (strlen($fragment) !== 80 || strlen($value) < self::MIN_SUFFIX
            || CheckedRegex::matchAll('~[\pL\pN]~u', $value) < 8) return null;
        $maxOmitted = min(self::MAX_OMITTED_PREFIX, intdiv(strlen($value), 10));
        for ($omitted = 0; $omitted <= $maxOmitted; ++$omitted) {
            if (CheckedRegex::match('~^[^\pL\pN\s]*$~uD', substr($value, 0, $omitted)) !== 1) break;
            $suffix = substr($value, $omitted);
            if (strlen($suffix) < self::MIN_SUFFIX || strpbrk($suffix, "'\"") === false
                || !str_starts_with($fragment, $suffix)) continue;
            $tail = substr($fragment, strlen($suffix));
            if (CheckedRegex::match('~\A[\t (),;.%\x27"\]]~', $tail) === 1) return $suffix;
        }

        return null;
    }

    private function locationSpan(array $block, array $comparison, int $at, string $value): ?array
    {
        $start = mb_strlen(substr($comparison['text'], 0, $at), 'UTF-8');
        $end = $start + mb_strlen($value, 'UTF-8');
        $rawStart = $comparison['endpoints'][$start] ?? null;
        $rawEnd = $comparison['endpoints'][$end] ?? null;
        if ($rawStart === null || $rawEnd === null) return null;

        $excerpt = substr($block['excerpt'], $rawStart, $rawEnd - $rawStart);

        return [
            'representation' => 'raw',
            'start' => $block['start'] + mb_strlen(substr($block['excerpt'], 0, $rawStart), 'UTF-8'),
            'length' => mb_strlen($excerpt, 'UTF-8'),
            'excerpt' => $excerpt,
        ];
    }

    public function suggest(ObservationInput $input): ?ClaimSuggestion
    {
        $raw = $input->rawHtml;
        // Ordinary responses do not need another detector evaluation.
        if ($raw === null || stripos($raw, 'You have an error in your SQL syntax;') === false
            || stripos($raw, 'near') === false) return null;
        if (in_array(ltrim($raw)[0] ?? '', ['{', '['], true)) return null;
        $params = $this->parameters($input->url);
        if ($params === []) return null;
        $matches = [];
        foreach ((new SqlTriageDetector())->evaluate($input, 'shadow')->signals as $signal) {
            if ($signal['code'] !== 'sql_error_observed' || ($signal['attributes']['vendor'] ?? null) !== 'mysql'
                || ($signal['attributes']['diagnosticClass'] ?? null) !== 'syntax') continue;
            $blocks = array_values(array_filter($signal['spans'], static fn (array $span): bool => ($span['role'] ?? null) === 'diagnostic_block' && $span['representation'] === 'raw'));
            if (count($blocks) !== 1) continue;
            $block = $blocks[0];
            $text = $block['excerpt'];
            if (CheckedRegex::matchAll(self::NATIVE_ERROR, $text, $errors, PREG_OFFSET_CAPTURE) !== 1
                || CheckedRegex::matchAll('~'.self::NEAR_START.'~iu', $text) !== 1
                || CheckedRegex::matchAll('~'.self::NEAR_END.'~iu', $text) !== 1) continue;
            [$native, $nativeByte] = $errors[0][0];
            [$fragment, $fragmentByte] = $errors[1][0];
            // An optional wrapper must not let a conflicting SQLSTATE/code be
            // skipped in favour of the otherwise canonical native message.
            $states = CheckedRegex::matchAll('~SQLSTATE\b~iu', $text);
            if ($states !== 0 && ($states !== 1 || stripos($native, 'SQLSTATE[42000]:') !== 0)) continue;
            // A native-looking string inside a disclosed SQL statement remains
            // query data. The strict detector also excludes generic DB ERR carriers.
            $prefix = strip_tags(html_entity_decode(substr($text, 0, $nativeByte), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (CheckedRegex::match('~\b(?:DB\s+ERR|SELECT|UPDATE|INSERT|DELETE)\b~iu', $prefix)) continue;
            CheckedRegex::matchAll('~(?|\bERROR[ \t]+([0-9]{3,5})\b|\b(?:mysqli_sql_exception|PDOException)[ \t]*\([ \t]*([0-9]{3,5})[ \t]*\)|\b([0-9]{3,5})[ \t]+-[ \t]+|\bSyntax error or access violation:[ \t]*([0-9]{3,5})\b)~iu', $prefix, $codes);
            if (array_filter($codes[1], static fn (string $code): bool => $code !== '1064') !== []) continue;
            CheckedRegex::matchAll('~\(([A-Z0-9]{5})/([0-9]{3,5})\)~iu', $prefix, $mysqliStates);
            if (array_filter($mysqliStates[1], static fn (string $state): bool => strtoupper($state) !== '42000') !== []
                || array_filter($mysqliStates[2], static fn (string $code): bool => $code !== '1064') !== []) continue;
            if ($this->suppliedDiagnostic($native, $params, $input->payload)) continue;
            $decoded = HtmlEntityComparison::decode($fragment);
            if ($decoded['text'] !== $fragment && (CheckedRegex::match('~'.self::NEAR_START.'~iu', $decoded['text'])
                || CheckedRegex::match('~'.self::NEAR_END.'~iu', $decoded['text']))) continue;
            $variants = [['text' => $fragment, 'endpoints' => null]];
            if ($decoded['text'] !== $fragment) $variants[] = $decoded;
            $bindings = [];
            foreach ($params as $index => $param) {
                foreach ($variants as $variant) {
                    $retained = $this->retainedSuffix($variant['text'], $param['value'])
                        ?? $this->retainedPrefix($variant['text'], $param['value']);
                    if ($retained === null) continue;
                    $rawEnd = $variant['endpoints'] === null ? strlen($retained['suffix'])
                        : ($variant['endpoints'][mb_strlen($retained['suffix'], 'UTF-8')] ?? null);
                    // A suffix may not stop inside an entity that decodes to
                    // multiple codepoints; evidence always spans complete raw tokens.
                    if ($rawEnd === null) continue;
                    $rawSuffix = substr($fragment, 0, $rawEnd);
                    $bindings[$index.':'.$rawEnd.':'.(int) $retained['clipped']] = [$param, $rawSuffix, $retained['clipped'],
                        $variant['endpoints'] !== null, $retained['prefix'] ?? false];
                }
            }
            if (count($bindings) !== 1) continue;
            [$param, $retained, $clipped, $entityDecoded, $prefix] = array_values($bindings)[0];
            if (!$param['unique']) continue;
            $nativeStart = $block['start'] + mb_strlen(substr($text, 0, $nativeByte), 'UTF-8');
            $inputStart = $block['start'] + mb_strlen(substr($text, 0, $fragmentByte), 'UTF-8');
            $matches[] = ['clipped' => $clipped, 'entityDecoded' => $entityDecoded, 'prefix' => $prefix, 'spans' => [
                ['representation' => 'raw', 'start' => $nativeStart, 'length' => mb_strlen($native, 'UTF-8'), 'excerpt' => $native],
                ['representation' => 'raw', 'start' => $inputStart, 'length' => mb_strlen($retained, 'UTF-8'), 'excerpt' => $retained],
            ]];
        }
        // Two native error carriers or bindings are not one unambiguous source.
        if (count($matches) !== 1) return null;
        $reasons = [$matches[0]['prefix']
            ? 'Quote-bearing request input is retained at the start of the native MySQL/MariaDB near fragment. This supports suspicion only. The full query and its execution remain unverified.'
            : 'A distinctive request-value suffix appears at a native MySQL/MariaDB syntax-error location. This supports suspicion only. The partial input binding and the full SQL query remain unverified.'];
        if ($matches[0]['entityDecoded']) $reasons[] = 'HTML entities are decoded once within the native near fragment for comparison. Evidence spans retain the raw response text.';
        if ($matches[0]['clipped']) $reasons[] = 'The native near fragment ends in an ellipsis. The following SQL text remains incomplete and unverified.';
        return new ClaimSuggestion(Taxonomy::SQL_INJECTION, Taxonomy::SUSPECTED, 88, [self::RULE_ID], $reasons, $matches[0]['spans']);
    }

    /** @return array{suffix: string, clipped: bool}|null */
    private function retainedSuffix(string $fragment, string $value): ?array
    {
        $length = mb_strlen($value, 'UTF-8');
        if ($length < self::MIN_SUFFIX || strpbrk($value, '\'"') === false) return null;
        // Long padding and generic markers are not distinctive request evidence.
        if (CheckedRegex::matchAll('~[\pL\pN]~u', $value) < 8
            || count(array_unique(mb_str_split($value, 1, 'UTF-8'))) < 8) return null;
        for ($missing = 0; $missing <= self::MAX_OMITTED_PREFIX; ++$missing) {
            if (($length - $missing) * 10 < $length * 9 || $length - $missing < self::MIN_SUFFIX) break;
            $prefix = mb_substr($value, 0, $missing, 'UTF-8');
            if (CheckedRegex::match('~^[^\pL\pN\s]*$~u', $prefix) !== 1) break;
            $suffix = mb_substr($value, $missing, null, 'UTF-8');
            if (!str_starts_with($fragment, $suffix)) continue;
            $tail = substr($fragment, strlen($suffix));
            if (CheckedRegex::match('~^[\t (),;%\x27"]{0,8}$~D', $tail) === 1) return ['suffix' => $suffix, 'clipped' => false];
            // A clipped near fragment may show a short SQL-keyword prefix. No
            // missing text or complete keyword is reconstructed from that tail.
            // Deliberately limit this extension to the retained 80-byte native
            // snippet shape; this is not a general vendor truncation contract.
            if (strlen($fragment) === 80 && CheckedRegex::match('~^[ \t]{1,2}([A-Z]{2,6})\.\.\.$~iD', $tail, $clipped) === 1) {
                foreach (self::CLIPPED_KEYWORDS as $keyword) {
                    if (str_starts_with($keyword, strtoupper($clipped[1]))) return ['suffix' => $suffix, 'clipped' => true];
                }
            }
        }
        return null;
    }

    /** @return array{suffix:string,clipped:bool,prefix:bool}|null */
    private function retainedPrefix(string $fragment, string $value): ?array
    {
        $first = CheckedRegex::split('~\s+~u', $value, 2)[0];
        $escaped = addslashes($value);
        $forms = [$value, $first, $escaped, addslashes($first)];
        if (strlen($fragment) === 80) {
            $forms[] = mb_strcut($value, 0, 80, 'UTF-8');
            $forms[] = mb_strcut($escaped, 0, 80, 'UTF-8');
        }
        if (!in_array($fragment, $forms, true) || strpbrk($fragment, '\'"') === false) return null;
        $onlyQuote = in_array($value, ["'", '"'], true);
        if (!$onlyQuote && (mb_strlen($fragment, 'UTF-8') < self::MIN_PREFIX
            || count(array_unique(mb_str_split($fragment, 1, 'UTF-8'))) < 6)) return null;
        return ['suffix' => $fragment, 'clipped' => false, 'prefix' => true];
    }

    /** Preserve every raw key occurrence; PHP array flattening loses conflicts. */
    private function parameters(string $url): array
    {
        $query = parse_url($url, PHP_URL_QUERY);
        if (!is_string($query)) return [];
        $params = []; $roots = [];
        foreach (explode('&', $query) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = urldecode($name); $value = urldecode($value);
            if (!mb_check_encoding($name, 'UTF-8') || !mb_check_encoding($value, 'UTF-8')) return [];
            $root = str_replace(['.', ' '], '_', explode('[', $name, 2)[0]);
            $roots[$root] = ($roots[$root] ?? 0) + 1;
            $valid = CheckedRegex::match('~^[A-Za-z_][A-Za-z0-9_-]*(?:\[[A-Za-z0-9_-]*\])?$~D', $name) === 1;
            $params[] = ['name' => $name, 'root' => $root, 'value' => $value, 'valid' => $valid];
        }
        foreach ($params as &$param) $param['unique'] = $param['valid'] && $roots[$param['root']] === 1;
        return $params;
    }

    private function suppliedDiagnostic(string $diagnostic, array $params, ?string $payload): bool
    {
        $normalize = static fn (string $value): string => trim(CheckedRegex::replace('~\s+~u', ' ', strip_tags(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
        $diagnostic = $normalize($diagnostic);
        $values = array_column($params, 'value');
        if ($payload !== null) $values[] = $payload;
        foreach ($values as $value) if (str_contains($normalize($value), $diagnostic)) return true;
        return false;
    }
}
