<?php

declare(strict_types=1);

namespace App\Pipeline\Operator;

interface ForeignClaimRegistry
{
    /**
     * Serialize this short, local transaction with foreign reservation writers.
     * The shared registry must expose committed LBB reservations to R_GEN, too.
     * Acquire the shared lock before any SQLite write. No external I/O here.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function synchronized(callable $operation): mixed;

    /**
     * Look up A2 import claims, R_GEN reservations and generation markers
     * using exact host, finding, or stable operator identity keys.
     * Return an opaque conflict reference. Throw if the relevant scope is
     * unavailable or incomplete. Null means the checked scope is clear.
     *
     * @param list<string> $resourceKeys
     */
    public function conflict(array $resourceKeys): ?string;
}
