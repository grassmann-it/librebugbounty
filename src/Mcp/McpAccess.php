<?php

declare(strict_types=1);

namespace App\Mcp;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class McpAccess
{
    private readonly string $tokenHash;

    public function __construct(
        public readonly string $profile,
        public readonly string $client,
        public readonly string $directory,
        public readonly string $database,
    ) {
        if (!in_array($profile, ['read', 'worker'], true) || !preg_match('/\A[a-z0-9][a-z0-9_-]{0,47}\z/', $client)) {
            throw new McpFault('access_denied');
        }
        self::privateMode($directory, true);
        $tokenFile = getenv('LBB_MCP_TOKEN_FILE');
        $token = getenv('LBB_MCP_TOKEN');
        if ($tokenFile !== false || $token === false) {
            $token = self::privateContents($tokenFile !== false ? $tokenFile : $directory.'/'.$client.'.token');
        }
        $token = is_string($token) ? trim($token) : '';
        if (strlen($token) < 32 || strlen($token) > 128) throw new McpFault('access_denied');
        $this->tokenHash = hash('sha256', $token);
        $this->grants();
    }

    public function grants(): array
    {
        self::privateMode($this->directory, true);
        try {
            $settings = json_decode(self::privateContents($this->directory.'/'.$this->client.'.json'), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new McpFault('access_denied');
        }
        if (!is_array($settings)
            || ($settings['profile'] ?? null) !== $this->profile || ($settings['database'] ?? null) !== $this->database
            || !is_int($settings['expires_at'] ?? null) || $settings['expires_at'] <= time()
            || ($settings['revoked'] ?? false) !== false
            || !is_string($settings['token_sha256'] ?? null) || !hash_equals($this->tokenHash, $settings['token_sha256'])) {
            throw new McpFault('access_denied');
        }
        if ($this->profile === 'worker') {
            $seconds = $settings['lease_seconds'] ?? McpJobs::DEFAULT_LEASE_SECONDS;
            if (!is_int($seconds) || $seconds < McpJobs::MIN_LEASE_SECONDS || $seconds > McpJobs::MAX_LEASE_SECONDS) {
                throw new McpFault('access_denied');
            }
            return ['profile'=>'worker', 'client'=>$this->client, 'lease_seconds'=>$seconds];
        }
        return [
            'client' => $this->client,
            'worker_status' => ($settings['worker_status'] ?? false) === true,
            'workspace_costs' => ($settings['workspace_costs'] ?? false) === true,
        ];
    }

    public static function privateMode(string $path, bool $directory = false): void
    {
        clearstatcache(true, $path);
        $mode = @fileperms($path);
        if ($mode === false || ($mode & 0077) !== 0 || is_link($path) || ($directory ? !is_dir($path) : !is_file($path))
            || (function_exists('posix_geteuid') && fileowner($path) !== posix_geteuid())) {
            throw new McpFault('access_denied');
        }
    }

    private static function privateContents(string $path): string
    {
        self::privateMode($path);
        $contents = @file_get_contents($path, length: 8193);
        if ($contents === false || strlen($contents) > 8192) throw new McpFault('access_denied');
        return $contents;
    }
}
