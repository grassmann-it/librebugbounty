<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;

final class StageMcpRoutes
{
    public function __construct(private readonly Connection $db, private readonly ReportRoundCatalog $catalog) {}

    public function available(): bool
    {
        return (bool)$this->db->fetchOne("SELECT 1 FROM pragma_table_info('mcp_job_lease') WHERE name='kind'");
    }

    public function profile(string $setting, ?string $role = null): ?array
    {
        $id = (string)$this->db->fetchOne('SELECT value FROM setting WHERE id=?', [$setting]);
        if (!str_starts_with($id, 'ui-') || !$this->available()) return null;
        $profile = $this->catalog->cliProfiles()[$id] ?? null;
        return $profile !== null && ($role === null || in_array($role, $profile['roles'], true)) ? $profile : null;
    }

    public static function revision(array $profile): string
    {
        return 'mcp:'.hash('sha256', ReportRoundCatalog::json([$profile['id'], $profile['cliGeneration'], $profile['roles']]));
    }

    public function researchRevision(): ?string
    {
        $profile = $this->profile(OpenAiWebContactProvider::SETTING);
        return $profile === null ? null : self::revision($profile);
    }

    public static function researchJob(array $job): bool
    {
        return str_starts_with($job['web_revision'] ?? '', 'mcp:');
    }
}
