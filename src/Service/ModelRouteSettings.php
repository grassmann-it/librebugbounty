<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;

final class ModelRouteSettings
{
    public function __construct(private readonly Connection $db, private readonly DisclosureBudget $budgets) {}

    public function saveRoleDefault(string $key, ?string $value): void
    {
        $this->db->executeStatement('INSERT INTO setting (id, value, updated_at) VALUES (?, ?, ?)
            ON CONFLICT (id) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at',
            [$key, $value, (new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
    }

    /**
     * @param array<string, string> $values
     * @return array<string, array{old: int, new: int}>
     */
    public function updateDisclosureBudgets(array $values, bool $dryRun = false): array
    {
        $limits = [];
        foreach ($values as $key => $usd) {
            if (!array_key_exists($key, DisclosureBudget::DEFAULTS)) throw new \DomainException('budget_key');
            $limits[$key] = DisclosureBudget::parse($usd);
        }
        return $this->db->transactional(function () use ($limits, $dryRun): array {
            if (!$dryRun) {
                // Read the previous value under the same SQLite write lock as the update.
                $this->db->executeStatement('UPDATE setting SET value=value WHERE 0');
            }
            $changes = [];
            foreach ($limits as $key => $limit) {
                $changes[$key] = ['old'=>$this->budgets->limit($key), 'new'=>$limit];
                if (!$dryRun) $this->saveRoleDefault($key, (string) $limit);
            }
            return $changes;
        });
    }
}
