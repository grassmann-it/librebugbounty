<?php

declare(strict_types=1);

namespace App\Pipeline\Operator;

final class ExactHost
{
    public static function normalize(string $host): string
    {
        $host = strtolower(trim($host));
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }
        if (preg_match('/[^\x00-\x7f]/', $host) && function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            $host = $ascii === false ? $host : strtolower($ascii);
        }
        if (strlen($host) > 253 || !str_contains($host, '.') || str_ends_with($host, '.')
            || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || filter_var($host, FILTER_VALIDATE_IP)) {
            throw new \InvalidArgumentException('A valid exact DNS hostname is required.');
        }

        return $host;
    }
}
