<?php

declare(strict_types=1);

namespace App\Service;

final class ReportOutputJson
{
    /** @return array{array, ?string} */
    public static function extract(string $text): array
    {
        $text = trim($text, " \t\r\n");
        $thinking = false;
        while (preg_match('~\A<think\b[^>]*>~i', $text, $opening)) {
            if (!preg_match('~</?think\b~i', $text, $tag, PREG_OFFSET_CAPTURE, strlen($opening[0]))
                || !preg_match('~\G</think\s*>~i', $text, $closing, 0, $tag[0][1])) {
                throw new ReportOutputException('incomplete_reasoning');
            }
            $text = ltrim(substr($text, $tag[0][1] + strlen($closing[0])), " \t\r\n");
            $thinking = true;
        }
        if ($text === '') throw new ReportOutputException('empty');

        $decoded = json_decode($text, true, 6);
        if (json_last_error() === JSON_ERROR_NONE) {
            if ($text[0] !== '{') throw new ReportOutputException('wrong_type');
            self::rejectDuplicateFields($text);
            return [$decoded, $thinking ? 'leading_reasoning' : null];
        }

        $object = null;
        $format = null;
        $arrayFound = false;
        $length = strlen($text);
        for ($offset = 0; $offset < $length; $offset = $end + 1) {
            $start = $offset + strcspn($text, '{[', $offset);
            if (preg_match('~</?think\b~i', substr($text, $offset, $start - $offset))) {
                throw new ReportOutputException('incomplete_reasoning');
            }
            if ($start === $length) break;
            $end = self::containerEnd($text, $start, $length);
            if ($end === null) throw new ReportOutputException('no_json');
            $json = substr($text, $start, $end - $start + 1);
            $candidate = json_decode($json, true, 6);
            if (json_last_error() !== JSON_ERROR_NONE) continue;
            if ($text[$start] === '[') {
                $arrayFound = true;
                continue;
            }
            if ($object !== null) throw new ReportOutputException('multiple_json_objects');
            self::rejectDuplicateFields($json);
            $object = $candidate;
            $format = preg_match('/```(?:json)?\s*\z/i', substr($text, 0, $start))
                && preg_match('/\A\s*```/', substr($text, $end + 1)) ? 'json_in_fence' : 'extra_text';
        }
        if ($arrayFound) throw new ReportOutputException('wrong_type');
        if ($object === null) throw new ReportOutputException('no_json');
        return [$object, $format];
    }

    private static function rejectDuplicateFields(string $json): void
    {
        // The decoder has already checked the grammar. Count decoded member names within each object.
        if (preg_match_all('~"(?:[^"\\\\]++|\\\\.)*+"|[{}\[\]:]~s', $json, $matches) === false) {
            throw new ReportOutputException('no_json');
        }
        $scopes = [];
        foreach ($matches[0] as $i => $token) {
            if ($token === '{' || $token === '[') {
                $scopes[] = [];
            } elseif ($token === '}' || $token === ']') {
                array_pop($scopes);
            } elseif ($token[0] === '"' && ($matches[0][$i + 1] ?? '') === ':') {
                $scope = array_key_last($scopes);
                $field = json_decode($token, true, 2, JSON_THROW_ON_ERROR);
                if (isset($scopes[$scope][$field])) throw new ReportOutputException('duplicate_field');
                $scopes[$scope][$field] = true;
            }
        }
    }

    private static function containerEnd(string $text, int $start, int $length): ?int
    {
        $stack = [];
        $quoted = false;
        for ($i = $start; $i < $length; ++$i) {
            $char = $text[$i];
            if ($quoted) {
                if ($char === '\\') ++$i;
                elseif ($char === '"') $quoted = false;
            } elseif ($char === '"') {
                $quoted = true;
            } elseif ($char === '{' || $char === '[') {
                $stack[] = $char === '{' ? '}' : ']';
                // The decoder rejects deeper documents, so stop scanning invalid candidates early.
                if (count($stack) > 6) return null;
            } elseif ($char === '}' || $char === ']') {
                if ($char !== array_pop($stack)) return null;
                if (!$stack) return $i;
            }
        }
        return null;
    }
}
