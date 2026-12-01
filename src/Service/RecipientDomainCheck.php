<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class RecipientDomainCheck
{
    public const RETRY_SECONDS = 60;
    public const BLOCK_CODES = ['recipient_mx_missing', 'recipient_mx_null', 'recipient_dns_unknown'];
    private const TTL_SECONDS = 21600;

    public function __construct(
        private readonly RecipientDnsResolverInterface $resolver,
        private readonly CacheItemPoolInterface $cache = new ArrayAdapter(),
    ) {}

    public static function domain(string $recipient): ?string
    {
        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) return null;
        $domain = strtolower(substr(strrchr($recipient, '@'), 1));
        return filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ? $domain : null;
    }

    /** @return array{domain: ?string, status: string, code: ?string} */
    public function check(string $recipient, bool $cache = true, bool $cachedOnly = false): array
    {
        $domain = self::domain($recipient);
        $status = 'unknown';
        if ($domain !== null) {
            $item = ($cache || $cachedOnly) ? $this->cache->getItem('recipient-mx-v2-'.hash('sha256', $domain)) : null;
            if ($item?->isHit()) {
                $status = $item->get();
            } elseif (!$cachedOnly) {
                [$status, $ttl] = $this->lookup($domain);
                if ($item !== null && $ttl > 0) {
                    $this->cache->save($item->set($status)->expiresAfter($ttl));
                }
            }
        }
        $code = match ($status) {
            'ok' => null,
            'mx_null' => 'recipient_mx_null',
            'a_fallback', 'mx_missing' => 'recipient_mx_missing',
            default => 'recipient_dns_unknown',
        };
        return compact('domain', 'status', 'code');
    }

    /** @return array{string, int} */
    private function lookup(string $domain): array
    {
        $records = $this->resolver->records($domain, DNS_MX);
        for ($retry = 0; $records === null && $retry < 2; ++$retry) {
            // The container resolver drops single lookups under load; ask again before reporting "unknown".
            usleep(300000 * ($retry + 1));
            $records = $this->resolver->records($domain, DNS_MX);
        }
        if ($records === null) return ['unknown', self::RETRY_SECONDS];
        // An empty MX answer under resolver load can be a dropped reply rather than a real "no MX".
        // Only conclude a missing exchanger after the empty answer repeats.
        for ($retry = 0; $records === [] && $retry < 2; ++$retry) {
            usleep(300000 * ($retry + 1));
            $records = $this->resolver->records($domain, DNS_MX);
            if ($records === null) return ['unknown', self::RETRY_SECONDS];
        }
        $targets = array_column($records, 'target');
        // Some resolver implementations expose the root label as an empty string.
        if (in_array('.', $targets, true) || in_array('', $targets, true)) return ['mx_null', self::TTL_SECONDS];
        $valid = array_filter($targets, static fn ($target): bool =>
            // Mail exchanger names may contain underscores (e.g. "_dc-mx.example.net"); they are DNS names, not hostnames.
            is_string($target) && filter_var(rtrim($target, '.'), FILTER_VALIDATE_DOMAIN) !== false
            && preg_match('/\A[a-z0-9_-]+(?:\.[a-z0-9_-]+)+\z/i', rtrim($target, '.')) === 1);
        if ($valid) {
            $ttls = array_filter(array_column($records, 'ttl'), static fn ($ttl): bool => is_int($ttl) && $ttl >= 0);
            return ['ok', min([self::TTL_SECONDS, ...$ttls])];
        }
        if ($records !== []) return ['unknown', self::RETRY_SECONDS];
        $addresses = $this->resolver->records($domain, DNS_A | DNS_AAAA);
        if ($addresses === null) return ['unknown', self::RETRY_SECONDS];
        return [array_column($addresses, 'ip') || array_column($addresses, 'ipv6') ? 'a_fallback' : 'mx_missing', self::TTL_SECONDS];
    }
}
