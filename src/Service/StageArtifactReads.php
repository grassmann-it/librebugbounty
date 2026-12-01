<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Keep decoded observation artifacts for one optimistic stage attempt. */
#[Exclude]
final class StageArtifactReads
{
    private static ?self $active = null;
    private array $values = [];
    private bool $sealed = false;
    private bool $missed = false;

    public function prepare(\Closure $operation): void
    {
        self::$active = $this;
        try {
            $operation();
        } finally {
            self::$active = null;
        }
    }

    /** Run inside the transaction, with the same artifact identity checks as the read preflight. */
    public function commit(\Closure $operation): mixed
    {
        $this->sealed = true;
        self::$active = $this;
        try {
            return $operation();
        } finally {
            self::$active = null;
            // Some readers map unavailable evidence to a stale result. Roll back
            // even if such a reader caught the cache miss inside the transition.
            if ($this->missed) throw new UnpreparedStageArtifact();
        }
    }

    public static function read(string $key, \Closure $load): mixed
    {
        $cache = self::$active;
        if ($cache === null) return $load();
        if (!isset($cache->values[$key])) {
            if ($cache->sealed) {
                $cache->missed = true;
                throw new UnpreparedStageArtifact();
            }
            try {
                $cache->values[$key] = ['value' => $load()];
            } catch (\Throwable $error) {
                $cache->values[$key] = ['error' => $error];
            }
        }

        $result = $cache->values[$key];
        if (isset($result['error'])) throw $result['error'];
        return $result['value'];
    }
}
