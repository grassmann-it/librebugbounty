<?php

declare(strict_types=1);

namespace App\Cribrum\Detector;

final class HtmlEntityComparison
{
    /** @return array{text:string,endpoints:array<int,int>} Decoded codepoint boundaries mapped to raw byte offsets. */
    public static function decode(string $raw): array
    {
        CheckedRegex::matchAll('~&(?:\#(?:[0-9]{1,7}|[xX][0-9a-fA-F]{1,6})|[A-Za-z][A-Za-z0-9]{1,31});|[\s\S]~u', $raw, $tokens, PREG_OFFSET_CAPTURE);
        $text = ''; $endpoints = [0 => 0]; $length = 0;
        foreach ($tokens[0] as [$token, $byte]) {
            $value = html_entity_decode($token, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text .= $value;
            if ($value === $token) {
                $rawEnd = $byte;
                foreach (mb_str_split($token, 1, 'UTF-8') as $char) $endpoints[++$length] = $rawEnd += strlen($char);
            } else {
                $length += mb_strlen($value, 'UTF-8');
                $endpoints[$length] = $byte + strlen($token);
            }
        }
        return ['text' => $text, 'endpoints' => $endpoints];
    }
}
