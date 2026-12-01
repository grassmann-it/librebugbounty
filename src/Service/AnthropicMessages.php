<?php

declare(strict_types=1);

namespace App\Service;

/** Wire format for the direct Claude Messages and Models APIs. */
final class AnthropicMessages
{
    public const PROTOCOL = 'anthropic-messages';
    public const BASE = 'https://api.anthropic.com/v1';

    public static function headers(#[\SensitiveParameter] string $key): array
    {
        return ['x-api-key'=>$key, 'anthropic-version'=>'2023-06-01', 'Accept'=>'application/json'];
    }

    /** Translate only final text into the editorial adapter's existing validation path. */
    public static function completion(array $message): array
    {
        $result = ['model'=>$message['model'] ?? null, 'usage'=>self::usage($message['usage'] ?? null), 'choices'=>[]];
        if (($message['type'] ?? '') !== 'message' || ($message['role'] ?? '') !== 'assistant' || !is_array($message['content'] ?? null)) return $result;
        $text = [];
        foreach ($message['content'] as $block) {
            if (in_array($block['type'] ?? null, ['thinking','redacted_thinking'], true)) continue;
            if (($block['type'] ?? '') !== 'text' || !is_string($block['text'] ?? null)) return $result;
            $text[] = $block['text'];
        }
        $result['choices'][] = ['finish_reason'=>match ($message['stop_reason'] ?? '') {
            'end_turn'=>'stop', 'refusal'=>'content_filter', default=>'incomplete',
        }, 'message'=>['role'=>'assistant', 'content'=>self::unfenced(implode('', $text))]];
        return $result;
    }

    /** Claude has no JSON response mode and sometimes wraps the requested object in one Markdown fence. */
    private static function unfenced(string $text): string
    {
        return preg_match('/^\s*\x60{3}(?:json)?\s*(\{.*\})\s*\x60{3}\s*$/isD', $text, $match) ? $match[1] : $text;
    }

    private static function usage(mixed $usage): ?array
    {
        if (!is_array($usage) || ($usage['cache_creation_input_tokens'] ?? 0) !== 0) return null;
        $input = $usage['input_tokens'] ?? null;
        $cached = $usage['cache_read_input_tokens'] ?? 0;
        $output = $usage['output_tokens'] ?? null;
        foreach ([$input, $cached, $output] as $n) if (!is_int($n) || $n < 0 || $n > 1000000000) return null;
        return ['prompt_tokens'=>$input + $cached, 'prompt_tokens_details'=>['cached_tokens'=>$cached], 'completion_tokens'=>$output];
    }
}
