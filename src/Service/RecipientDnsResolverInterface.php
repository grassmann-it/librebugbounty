<?php

declare(strict_types=1);

namespace App\Service;

interface RecipientDnsResolverInterface
{
    /** @return list<array>|null Null means the lookup failed. An empty list means no records. */
    public function records(string $domain, int $type): ?array;
}
