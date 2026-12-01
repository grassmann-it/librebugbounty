<?php

declare(strict_types=1);

namespace App\Pipeline\Legacy;

final class LegacySource
{
    public const MARKER = '[REPORT-GEN email_generated ';

    public static function json(mixed $value): string
    {
        return json_encode(self::canonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }

    public static function id(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:-]{0,159}\z/', $value) ? $value : null;
    }

    public static function host(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $host = strtolower(rtrim($value, '.'));

        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ? $host : null;
    }

    public static function digest(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value) ? $value : null;
    }

    public static function scope(mixed $id = null, mixed $host = null, mixed $instance = null): array
    {
        return ['finding_id' => self::id($id), 'exact_host' => self::host($host), 'source_instance' => self::id($instance)];
    }

    public static function entry(string $kind, string $key, mixed $source, array $scopes = [], ?string $protection = null,
        array $details = [], ?string $diagnostic = null, ?string $digest = null): array
    {
        return [
            'source_kind' => $kind, 'source_key' => $key, 'content_hash' => $digest ?? hash('sha256', self::json($source)),
            'scopes' => $scopes, 'protection' => $protection, 'details' => $details, 'diagnostic' => $diagnostic,
        ];
    }

    public static function object(string $bytes): array
    {
        $data = json_decode($bytes, true);
        if (!is_array($data) || !str_starts_with(ltrim($bytes), '{')) {
            throw new \RuntimeException('invalid_json');
        }

        return $data;
    }

    public static function path(string $root, string $relative): ?string
    {
        $path = $root;
        foreach (explode('/', $relative) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
            $path .= '/'.$segment;
            if (is_link($path)) {
                return null;
            }
        }

        return $path;
    }
}
