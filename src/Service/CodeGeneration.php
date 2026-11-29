<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class CodeGeneration
{
    private string $generation;
    private float $checkAfter = 0;

    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
        #[Autowire('%kernel.build_dir%')] private readonly ?string $buildDir = null,
        private readonly ?\Closure $monotonicSeconds = null,
    ) {
    }

    public function current(): string
    {
        $now = $this->monotonicSeconds === null ? hrtime(true) / 1_000_000_000 : ($this->monotonicSeconds)();
        if (isset($this->generation) && $now < $this->checkAfter) {
            return $this->generation;
        }

        clearstatcache(true);
        $migrations = glob($this->projectDir.'/migrations/Version*.php') ?: [];
        $this->checkAfter = $now + 10;

        return $this->generation = hash('sha256', serialize([
            $this->commit(),
            $migrations === [] ? null : basename(end($migrations)),
            @filemtime($this->projectDir.'/vendor/composer/installed.php'),
            @filemtime($this->projectDir.'/composer.lock'),
            // A worker can boot during a deploy, before the compiled container is replaced.
            $this->buildDir === null ? null : @fileinode($this->buildDir),
        ]));
    }

    private function commit(): ?string
    {
        $gitDir = $this->projectDir.'/.git';
        if (is_file($gitDir) && preg_match('/^gitdir: (.+)$/D', $this->read($gitDir), $match)) {
            $gitDir = self::absolutePath($this->projectDir, $match[1]);
        }
        $head = $this->read($gitDir.'/HEAD');
        if (!preg_match('~^ref: (refs/[A-Za-z0-9_./-]+)$~D', $head, $match) || str_contains($match[1], '..')) {
            return self::hashOrNull($head);
        }

        $common = $this->read($gitDir.'/commondir');
        $commonDir = $common === '' ? $gitDir : self::absolutePath($gitDir, $common);
        $ref = $match[1];
        $hash = self::hashOrNull($this->read($gitDir.'/'.$ref)) ?? self::hashOrNull($this->read($commonDir.'/'.$ref));
        if ($hash !== null) {
            return $hash;
        }

        $packed = @fopen($commonDir.'/packed-refs', 'r');
        if ($packed !== false) {
            try {
                while (($line = fgets($packed)) !== false) {
                    if (str_ends_with(rtrim($line), ' '.$ref)) {
                        return self::hashOrNull(explode(' ', $line, 2)[0]);
                    }
                }
            } finally {
                fclose($packed);
            }
        }

        return null;
    }

    private function read(string $path): string
    {
        return trim((string) @file_get_contents($path, length: 4096));
    }

    private static function absolutePath(string $base, string $path): string
    {
        return str_starts_with($path, '/') ? $path : $base.'/'.$path;
    }

    private static function hashOrNull(string $hash): ?string
    {
        return preg_match('/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/D', $hash) ? $hash : null;
    }
}
