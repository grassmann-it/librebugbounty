<?php

declare(strict_types=1);

namespace App\Cribrum\Detector;

/** Request-bound SQL text in a retained response, for disclosure review. */
final class ReflectedSqlQuery
{
    public const REVIEW_HINT_KIND = 'reflected_sql_query_review_hint';

    private const INPUT = "\x1f";
    private const MIN_PARTIAL_LENGTH = 8;

    private const FRAGMENT = <<<'REGEX'
        ~(?ix)
        (?(DEFINE)
            (?<name> [a-z_][a-z0-9_$]{0,127} | `[^`\r\n\x1e\x1f]{1,128}` | "[^"\r\n\x1e\x1f]{1,128}" | \[[^\]\r\n\x1e\x1f]{1,128}\] )
            (?<identifier> (?&name)(?:[ \t]*\.[ \t]*(?&name)){0,3} )
            (?<space> [\s\x{A0}]+ )
            (?<bound> '[% \t]*\x1f[% \t]*' | "[% \t]*\x1f[% \t]*" | \x1f(?![\w$]) )
            (?<comparison> (?&identifier)\s*(?: (?:NOT\s+)?\bLIKE\b | <> | != | [=<>] )\s*(?&bound) )
            (?<projection> (?&identifier)(?:\s*,\s*(?&identifier)){0,16} )
        )
        (?:
            \bSELECT(?&space)(?:(?&projection)\s*,\s*)?(?&bound)(?:\s*,\s*(?&projection))?
                (?&space)FROM(?&space)(?&identifier)(?![\w$])
          | \b(?:WHERE|AND|OR)(?&space)(?:\(\s*)*(?&comparison)
          | \bUNION(?&space)(?:ALL(?&space))?SELECT(?&space)(?:(?&projection)\s*,\s*)?'[% \t]*\x1f[% \t]*'
          | \b(?:GROUP|ORDER)(?&space)BY(?&space)(?:
                  (?&identifier)\s*,\s*(?&bound)
                | (?&bound)\s*,\s*(?&identifier)
                | CASE(?&space)WHEN(?&space)(?&comparison)(?&space)THEN\b
            )
        )~u
        REGEX;

    private const COMPARISON = <<<'REGEX'
        ~\b(?:WHERE|AND|OR)\s+(?:\(\s*)*
        (?(DEFINE)
            (?<name> [a-z_][\w$]* | \x60[^\x60\r\n\x1e\x1f]+\x60 | "[^"\r\n\x1e\x1f]+" | \[[^\]\r\n\x1e\x1f]+\] )
        )
        (?&name)(?:\s*\.\s*(?&name)){0,3}
        \s*(?:(?:NOT\s+)?\bLIKE\b|<>|!=|[=<>])\s*
        (?<quote>['"])(?<value>[^\r\n\x1e\x1f]{8,4096}?)\k<quote>(?=[\s\x1e),;]|$)
        ~ixu
        REGEX;

    private const SELECT_SOURCE = '~\bSELECT\b[^\x1e;]{1,4096}?\bFROM\s+[\w"\x60\[]~iu';

    public static function representation(?string $rawHtml, ?string $domText, string $url, ?string $payload): ?string
    {
        $inputs = self::inputs($url, $payload);
        if ($inputs === []) return null;

        // Raw HTML preserves block boundaries that flattened DOM text can lose.
        if ($rawHtml === null) {
            return $domText !== null && self::matches($domText, $inputs) ? 'text' : null;
        }

        // Keep an exact markup-bearing input visible to the matcher even if its
        // tags would be removed from the response text.
        $rawHtml = str_replace(["\x1e", self::INPUT], ' ', $rawHtml);
        $markupInputs = array_filter($inputs, static fn (string|int $value): bool => str_contains((string) $value, '<'), ARRAY_FILTER_USE_KEY);
        $html = strtr($rawHtml, $markupInputs);
        $html = preg_replace('~<!--.*?(?:-->|$)|<(script|style|template|textarea|title)\b[^>]*>.*?(?:</\1\s*>|$)~is', "\x1e", $html) ?? '';
        $html = preg_replace('~</?(?:address|article|aside|blockquote|div|form|h[1-6]|li|ol|p|pre|section|table|td|th|tr|ul)\b[^>]*>~i', "\x1e", $html) ?? '';
        $html = preg_replace('~<br\b[^>]*>~i', "\n", $html) ?? '';
        if (self::matches(strip_tags($html), $inputs, true) || self::debugQueries($rawHtml, $inputs)) return 'raw';

        // Payload markup can interrupt a statement in the source. A shortened
        // value in captured text still needs a SELECT with its own structure.
        return $domText !== null && self::matches($domText, $inputs, partialOnly: true) ? 'text' : null;
    }

    /** @return array<string, string> */
    private static function inputs(string $url, ?string $payload): array
    {
        $values = [$payload ?? ''];
        $query = parse_url($url, PHP_URL_QUERY);
        if (is_string($query)) {
            foreach (array_slice(explode('&', $query, 1001), 0, 1000) as $pair) {
                $values[] = urldecode(explode('=', $pair, 2)[1] ?? '');
            }
        }
        foreach (RequestPathValues::fromUrl($url) as $value) {
            if (strpbrk($value, "'\"<>") !== false) $values[] = $value;
        }

        $inputs = [];
        foreach ($values as $value) {
            $value = trim($value);
            if (strlen($value) < 4 || strlen($value) > 4096 || strpbrk($value, "\x1e\x1f") !== false) continue;
            $inputs[$value] = self::INPUT;
        }
        return $inputs;
    }

    private static function matches(string $text, array $inputs, bool $fromHtml = false, bool $partialOnly = false): bool
    {
        if (!$fromHtml) $text = str_replace(["\x1e", self::INPUT], ' ', $text);
        // Mask the complete input so its own SQL keywords cannot count as SQL
        // structure supplied by the surrounding response.
        $text = strtr($text, $inputs);
        if (!$partialOnly && preg_match(self::FRAGMENT, $text) === 1) return true;

        $normalized = self::normalizedInputs($inputs);
        $text = strtr(self::normalize($text), $normalized);
        if (!$partialOnly && preg_match(self::FRAGMENT, $text) === 1) return true;
        if (!preg_match_all(self::COMPARISON, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return false;
        foreach ($matches as $match) {
            if ($partialOnly) {
                $position = $match[0][1];
                $prefix = substr($text, max(0, $position - 4096), min(4096, $position));
                $parts = preg_split('~[;\x1e]~', ltrim($prefix, "\x80..\xBF"));
                if (preg_match(self::SELECT_SOURCE, end($parts)) !== 1) continue;
            }
            $quote = $match['quote'][0];
            $value = str_replace($quote.$quote, $quote, $match['value'][0]);
            if (self::partialValue($value, $normalized)) return true;
        }
        return false;
    }

    private static function normalizedInputs(array $inputs): array
    {
        $normalized = [];
        foreach (array_keys($inputs) as $value) {
            $value = self::normalize((string) $value);
            if (strlen($value) >= 4) $normalized[$value] = self::INPUT;
        }
        return $normalized;
    }

    private static function normalize(string $value): string
    {
        // Decode mixed and nested encoding without treating a bare plus sign
        // as form encoding or importing the matcher's reserved delimiters.
        for ($pass = 0; $pass < 2; ++$pass) {
            $value = preg_replace_callback('~%(?!1[ef])([0-9a-f]{2})~i', static fn (array $hex): string => chr(hexdec($hex[1])), $value) ?? $value;
            $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $value = mb_scrub($value, 'UTF-8');
        return preg_replace(<<<'REGEX'
            ~\\(?=[\\'"/<>])~
            REGEX, '', $value) ?? $value;
    }

    /** A shortened operand needs a contiguous, case-sensitive request substring. */
    private static function partialValue(string $value, array $inputs): bool
    {
        $value = trim($value, "% \t");
        if (mb_strlen($value, 'UTF-8') < self::MIN_PARTIAL_LENGTH) return false;
        foreach (array_keys($inputs) as $input) {
            $input = (string) $input;
            if (str_contains($input, $value)) return true;
            // A renderer can also change part of a markup-bearing value. For
            // plain query terms the request must account for the whole operand.
            if (strpbrk($input, "'\"<>") === false) continue;
            $length = mb_strlen($input, 'UTF-8');
            for ($start = 0; $start <= $length - self::MIN_PARTIAL_LENGTH; ++$start) {
                if (str_contains($value, mb_substr($input, $start, self::MIN_PARTIAL_LENGTH, 'UTF-8'))) return true;
            }
        }
        return false;
    }

    private static function debugQueries(string $html, array $inputs): bool
    {
        // These carriers explicitly return a query with a SELECT and FROM.
        $carriers = [
            '~<!--\s*(SELECT\b.{1,8192}?)\s*-->~is',
            '~<input\b(?=[^>\r\n]{0,512}\s+type\s*=\s*(?:"hidden"|\'hidden\'|hidden(?=[\s/>])))[^>\r\n]{0,512}?\s+value\s*=\s*(["\'])\s*(SELECT\b[^\r\n]{1,8192}?)\1[ \t]*(?:/>|>(?=[ \t]*(?:\r?\n|$)))~i',
            '~\bDatabase\s+Error\s*[;:]\s*(?:SQL|Query)\s*:\s*(SELECT\b.{1,8192}?)(?=;\s*(?:Error|Message)\b|</(?:p|div|pre|li)\b|$)~is',
        ];
        foreach ($carriers as $pattern) {
            if (!preg_match_all($pattern, $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) continue;
            foreach ($matches as $match) {
                if (!HtmlDiagnosticContext::eligible($html, $match[0][1], allowComment: str_starts_with($match[0][0], '<!--'))) continue;
                $query = end($match)[0];
                if (preg_match(self::SELECT_SOURCE, $query) === 1 && self::matches($query, $inputs)) return true;
            }
        }

        // The parameter dump of a prepared statement binds the diagnostic to
        // this request without implying interpolation.
        if (preg_match_all('~\bfor\s+Statement\s+"(SELECT\b.{1,4096}\?)\s*[^"]{0,64}"\s+with\s+(?:ParamValues|parameters|bindings)\s*:\s*([^\r\n]{1,4096})~is',
            $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            $normalized = self::normalizedInputs($inputs);
            foreach ($matches as $match) {
                if (preg_match(self::SELECT_SOURCE, $match[1][0]) !== 1 || !HtmlDiagnosticContext::eligible($html, $match[0][1])) continue;
                if (!preg_match_all('~(?:^|,\s*)[a-z0-9_$?:]+\s*=\s*([\'"])(.{1,4096}?)\1(?=\s*(?:,|\]|$))~i',
                    self::normalize($match[2][0]), $parameters, PREG_SET_ORDER)) continue;
                foreach ($parameters as $parameter) {
                    if (isset($normalized[$parameter[2]]) || self::partialValue($parameter[2], $normalized)) return true;
                }
            }
        }
        return self::debugRequestDump($html, $inputs);
    }

    private static function debugRequestDump(string $html, array $inputs): bool
    {
        if (!preg_match_all('~<pre\b[^>]*>\s*Array\s*\(([^\x1e]{1,8192}?)</pre\s*>~i', $html, $dumps, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return false;
        $normalized = self::normalizedInputs($inputs);
        foreach ($dumps as $dump) {
            if (!HtmlDiagnosticContext::eligible($html, $dump[0][1])) continue;
            $fields = preg_split('~^\h*\[[\w-]{1,64}\]\h*=>\h*~mu', self::normalize($dump[1][0])) ?: [];
            foreach ($fields as $field) {
                $field = trim($field);
                if (!isset($normalized[$field]) || !str_contains($field, '<')) continue;
                // The dump records the complete request in its own field. An
                // exact match of its tag-stripped form can be shorter than the
                // minimum for a partial match.
                $stripped = strip_tags($field);
                if (strlen($stripped) < 4 || $stripped === $field) continue;
                foreach ($fields as $query) {
                    if (preg_match('~^\s*SELECT\b~i', $query) === 1 && preg_match(self::SELECT_SOURCE, $query) === 1
                        && preg_match(self::FRAGMENT, str_replace($stripped, self::INPUT, $query)) === 1) return true;
                }
            }
        }
        return false;
    }
}
