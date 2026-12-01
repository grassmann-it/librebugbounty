<?php

declare(strict_types=1);

namespace App\Service;

final class GmailDraftTextEdit
{
    public const MAX_BODY_BYTES = 128 * 1024;

    private const SENTENCES = [
        'Die Schwachstelle ist bestätigt.',
        'Die Cross-Site-Scripting-Lücken sind bestätigt.',
    ];

    // Keep exact removal available for older English drafts without storing their wording.
    private const LEGACY_ENGLISH_SENTENCE_HASHES = [
        '87e8df32a3402084ef9de2de9699710279ff9192924e220d57896fe5af208ff7',
        'fbee87c05e90ccd2fbef75adb789dc45445c699f4eab10b3b2b0d274715450a2',
    ];

    public static function allowsRemoval(string $sentence): bool
    {
        return in_array($sentence, self::SENTENCES, true)
            || in_array(hash('sha256', $sentence), self::LEGACY_ENGLISH_SENTENCE_HASHES, true);
    }

    public static function preview(string $body, array $sentences): array
    {
        $counts = [];
        foreach ($sentences as $sentence) {
            $counts[$sentence] = substr_count($body, $sentence);
        }
        if (max($counts) > 1 || max($counts) === 0) {
            return ['counts'=>$counts, 'body'=>null, 'diff'=>[]];
        }

        $pattern = '/(?:'.implode('|', array_map(static fn (string $sentence): string => preg_quote($sentence, '/'), $sentences)).') ?/';
        $lines = explode("\n", $body);
        $diff = [];
        foreach ($lines as $i => $before) {
            $after = preg_replace($pattern, '', $before);
            if ($after !== $before) {
                $diff[] = ['line'=>$i + 1, 'before'=>$before, 'after'=>$after];
                $lines[$i] = $after;
            }
        }
        return ['counts'=>$counts, 'body'=>implode("\n", $lines), 'diff'=>$diff];
    }

    public static function previewReplacement(string $body, array $pairs): array
    {
        $counts = $edits = [];
        foreach ($pairs as [$old, $new]) {
            $offset = strpos($body, $old);
            $count = $offset === false ? 0 : (strpos($body, $old, $offset + 1) === false ? 1 : 2);
            $counts[] = $count;
            if ($count === 1) $edits[] = [$offset, $old, $new];
        }
        $preview = ['counts'=>$counts, 'body'=>null, 'diff'=>[]];
        if (max($counts) > 1) return $preview + ['reason'=>'sentence_repeated'];
        if (!$edits) return $preview + ['reason'=>'sentence_missing'];

        usort($edits, static fn (array $left, array $right): int => $left[0] <=> $right[0]);
        $result = '';
        $end = 0;
        $diff = [];
        foreach ($edits as [$offset, $old, $new]) {
            if ($offset < $end) return $preview + ['reason'=>'sentences_overlap'];
            $result .= substr($body, $end, $offset - $end).$new;
            $end = $offset + strlen($old);
            $diff[] = ['line'=>substr_count($body, "\n", 0, $offset) + 1, 'before'=>$old, 'after'=>$new];
        }
        $result .= substr($body, $end);
        if ($result === $body) return $preview + ['reason'=>'replacement_unchanged'];
        if (strlen($result) > self::MAX_BODY_BYTES) return $preview + ['reason'=>'gmail_request_too_large'];

        return ['counts'=>$counts, 'body'=>$result, 'diff'=>$diff];
    }
}
