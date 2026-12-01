<?php

declare(strict_types=1);

namespace App\Value;

use App\Pipeline\Operator\ExactHost;

final class RegistrableDomain
{
    private static ?array $rules = null;

    public static function forHost(string $hostname): ?string
    {
        try {
            $host = ExactHost::normalize($hostname);
        } catch (\InvalidArgumentException) {
            return null;
        }
        self::$rules ??= self::loadRules();
        $labels = explode('.', $host);
        $size = count($labels);
        for ($i = 0; $i < $size - 1; ++$i) {
            $suffix = implode('.', array_slice($labels, $i));
            if (isset(self::$rules['!'.$suffix])) return $suffix;
            $wildcard = '*.'.implode('.', array_slice($labels, $i + 1));
            if (isset(self::$rules[$suffix]) || isset(self::$rules[$wildcard])) {
                return $i === 0 ? null : implode('.', array_slice($labels, $i - 1));
            }
        }

        return implode('.', array_slice($labels, -2));
    }

    private static function loadRules(): array
    {
        $rules = [];
        foreach (file(dirname(__DIR__, 2).'/resources/domains/public-suffix-list.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $rule) {
            if (str_starts_with($rule, '//')) continue;
            if (preg_match('/[^\x00-\x7f]/', $rule)) {
                $prefix = str_starts_with($rule, '*.') ? '*.' : (str_starts_with($rule, '!') ? '!' : '');
                $rule = $prefix.idn_to_ascii(substr($rule, strlen($prefix)), IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            }
            $rules[$rule] = true;
        }

        return $rules;
    }
}
