<?php

namespace App\Service;

use App\Entity\Setting;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

final class SettingsService
{
    public const REVIEW_SCAN_TIMEOUT = [1000, 120000];
    public const UI_THEMES = ['system', 'dark', 'light'];
    public const REVIEW_PRELOAD_COUNT = [0, 50];
    public const REVIEW_OFFLINE_DEFER_DAYS = [1, 90];
    public const REVIEW_DECISION_DELAYS = ['0', '3', '5'];
    public const RECHECK_PERIODIC_ENABLED = [0, 1];
    public const RECHECK_INTERVAL = [1, 90];
    public const RECHECK_ERROR_BACKOFF = [1, 30];
    public const RECHECK_FIXED_REVIEW = [1, 90];
    public const GMAIL_INTERVAL = [5, 1440];
    public const GMAIL_SYNC_MAX_MESSAGES = [20, 2000];
    public const WORKER_ID_PATTERN = '[a-z0-9][a-z0-9-]{0,40}';
    public const GMAIL_REMINDER_DAYS = [1, 365];
    public const EXPORT_PROFILES = ['report', 'state', 'urls'];
    public const EXPORT_SCREENSHOT_MODES = ['latest', 'basis', 'all', 'none'];
    public const INVENTORY_PAGE_SIZES = ['10', '25', '50', '100'];
    public const INVENTORY_BATCH_MIN = 1;
    public const INVENTORY_BATCH_MAX = 1000;

    public const PALETTE_SEARCH_LIMITS = [
        'page_size' => ['default' => 8, 'min' => 1, 'max' => 30],
        'max_pages' => ['default' => 10, 'min' => 1, 'max' => 50],
        'query_length' => ['default' => 120, 'min' => 36, 'max' => 256],
    ];

    // [default, minimum, maximum]. Paid research is opt-in per installation or rule.
    /** Writer revisions a full review may request per staged draft: [default, min, max]. */
    public const EMAIL_LINT_MODES = ['off', 'dry_run', 'enforce'];

    public const REVIEW_REVISIONS = [4, 0, 5];
    public const PLATFORM_BUNDLE_TENANTS = [25, 1, 25];

    public const STAGE_COSTS = [
        'hunter_credits' => [0, 0, 4],
        'web_microusd' => [0, 0, 250000],
    ];

    public const DEFAULTS = [
        'ui.theme' => 'system',
        'intake.default_payload' => 'OPENBUGBOUNTY',
        'intake.paste_submit' => '1',
        'review.scan_timeout_ms' => '45000',
        'review.decision_delay_seconds' => '0',
        'review.preload_count' => '5',
        'review.offline_defer_days' => '7',
        'review.contact_board' => '0',
        'inventory.page_size' => '25',
        'inventory.batch_limit' => '200',
        'export.default_profile' => 'report',
        'export.screenshot_mode' => 'latest',
        'recheck.periodic_enabled' => '0',
        'recheck.interval_days' => '14',
        'recheck.error_backoff_days' => '3',
        'recheck.fixed_review_days' => '14',
        'stages.platform_domains' => '',
        'stages.platform_bundle_tenants' => '25',
        'stages.hunter_credits' => '0',
        'stages.web_microusd' => '0',
        'stages.review_revisions' => '4',
        'stages.email_lint' => 'dry_run',
        'gmail.track_interval_minutes' => '30',
        'gmail.sent_sync' => '0',
        'gmail.auto_mutations' => '0',
        'gmail.sync_max_messages' => '200',
        'gmail.worker_ids' => '',
        'gmail.deleted_reminder_days' => '1',
        'gmail.follow_up_days' => '14',
        'writing.instruction_length' => '4000',
        'writing.example_count' => '4',
        'writing.example_length' => '10000',
    ];

    public const WRITING_LIMITS = [
        'writing.instruction_length' => [1, 16000],
        'writing.example_count' => [1, 12],
        'writing.example_length' => [1, 16000],
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function getString(string $key, ?string $fallback = null): string
    {
        $value = $this->getRaw($key);
        if ($value === null || trim($value) === '') {
            return $fallback ?? self::DEFAULTS[$key] ?? '';
        }

        return $value;
    }

    public function platformDomainsSetting(): string
    {
        return $this->getRaw('stages.platform_domains') ?? self::DEFAULTS['stages.platform_domains'];
    }

    public function platformBundleTenants(): int
    {
        [$default, $min, $max] = self::PLATFORM_BUNDLE_TENANTS;
        $value = $this->entityManager->getConnection()->fetchOne("SELECT value FROM setting WHERE id='stages.platform_bundle_tenants'");
        return is_numeric($value) ? max($min, min($max, (int)$value)) : $default;
    }

    public static function parsePlatformDomains(string $value): ?array
    {
        $domains = preg_split('/[\s,]+/', strtolower($value), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($domains as $domain) {
            if (\App\Value\RegistrableDomain::forHost($domain) !== $domain) return null;
        }
        return array_values(array_unique($domains));
    }

    public function getInt(string $key, int $fallback = 0): int
    {
        $value = trim($this->getString($key, (string) $fallback));
        if ($value === '' || !is_numeric($value)) {
            return $fallback;
        }

        return (int) $value;
    }

    public function getBool(string $key, bool $fallback = false): bool
    {
        $value = strtolower(trim($this->getString($key, $fallback ? '1' : '0')));

        return in_array($value, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        $settings = self::DEFAULTS;
        foreach ($this->entityManager->getRepository(Setting::class)->findAll() as $setting) {
            \assert($setting instanceof Setting);
            $settings[$setting->getId()] = $setting->getValue() ?? '';
        }

        return $settings;
    }

    /**
     * @param array<string, string|null> $values
     */
    public function save(array $values): void
    {
        foreach (array_intersect_key($values, self::WRITING_LIMITS) as $key => $value) {
            if ($value !== null && self::parseWritingLimit($key, $value) === null) {
                throw new \InvalidArgumentException('Writing profile limit is out of range.');
            }
        }
        $this->entityManager->getConnection()->transactional(static function (Connection $connection) use ($values): void {
            $updatedAt = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            foreach ($values as $key => $value) {
                $connection->executeStatement(
                    'INSERT INTO setting (id, value, updated_at) VALUES (?, ?, ?)
                     ON CONFLICT(id) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at',
                    [(string) $key, $value !== null ? (string) $value : null, $updatedAt],
                );
            }
        });
        $unitOfWork = $this->entityManager->getUnitOfWork();
        foreach (array_keys($values) as $key) {
            $setting = $unitOfWork->tryGetById((string) $key, Setting::class);
            if ($setting instanceof Setting) {
                $this->entityManager->detach($setting);
            }
        }
    }

    public static function parseWritingLimit(string $key, mixed $value): ?int
    {
        [$min, $max] = self::WRITING_LIMITS[$key];
        return (is_int($value) || (is_string($value) && ctype_digit(trim($value)))) && (int)$value >= $min && (int)$value <= $max
            ? (int)$value : null;
    }

    public static function writingLimits(?self $settings): array
    {
        $limits = [];
        foreach (self::WRITING_LIMITS as $key => [$min, $max]) {
            $default = (int)self::DEFAULTS[$key];
            $limits[$key] = ['min' => $min, 'max' => $max, 'default' => $default,
                'value' => self::parseWritingLimit($key, $settings?->getString($key)) ?? $default];
        }
        return $limits;
    }

    public function emailLintMode(): string
    {
        return self::emailLintModeFor($this->entityManager->getConnection());
    }

    public static function emailLintModeFor(Connection $connection): string
    {
        $key = 'stages.email_lint';
        // Long-running queue workers pick up changes before the next checkpoint.
        $value = trim((string) $connection->fetchOne('SELECT value FROM setting WHERE id = ?', [$key]));
        return in_array($value, self::EMAIL_LINT_MODES, true) ? $value : self::DEFAULTS[$key];
    }

    public function reviewRevisions(): int
    {
        [$default, $min, $max] = self::REVIEW_REVISIONS;
        return max($min, min($max, $this->getInt('stages.review_revisions', $default)));
    }

    public function getDefaultPayload(): string
    {
        return $this->getString('intake.default_payload', self::DEFAULTS['intake.default_payload']);
    }

    public function uiTheme(): string
    {
        $theme = $this->getString('ui.theme');

        return in_array($theme, self::UI_THEMES, true) ? $theme : self::DEFAULTS['ui.theme'];
    }

    public function isPasteSubmitEnabled(): bool
    {
        return $this->getBool('intake.paste_submit', self::DEFAULTS['intake.paste_submit'] === '1');
    }

    public function getReviewScanTimeoutMs(): int
    {
        return min(self::REVIEW_SCAN_TIMEOUT[1], max(self::REVIEW_SCAN_TIMEOUT[0], $this->getInt('review.scan_timeout_ms', (int) self::DEFAULTS['review.scan_timeout_ms'])));
    }

    public function getReviewDecisionDelaySeconds(): int
    {
        $value = trim($this->getString('review.decision_delay_seconds', self::DEFAULTS['review.decision_delay_seconds']));

        return in_array($value, self::REVIEW_DECISION_DELAYS, true) ? (int) $value : 0;
    }

    public function getReviewPreloadCount(): int
    {
        $value = trim($this->getString('review.preload_count', self::DEFAULTS['review.preload_count']));

        return ctype_digit($value) && (int) $value <= self::REVIEW_PRELOAD_COUNT[1]
            ? (int) $value
            : (int) self::DEFAULTS['review.preload_count'];
    }

    public function getReviewOfflineDeferDays(): int
    {
        return $this->liveBoundedInt('review.offline_defer_days', self::REVIEW_OFFLINE_DEFER_DAYS);
    }

    public function getInventoryPageSize(): string
    {
        return $this->getChoice('inventory.page_size', self::INVENTORY_PAGE_SIZES);
    }

    public function getInventoryBatchLimit(): int
    {
        $value = trim($this->getString('inventory.batch_limit'));

        return self::isInventoryBatchLimit($value) ? (int) $value : (int) self::DEFAULTS['inventory.batch_limit'];
    }

    public static function isInventoryBatchLimit(string $value): bool
    {
        return ctype_digit($value) && (int) $value >= self::INVENTORY_BATCH_MIN && (int) $value <= self::INVENTORY_BATCH_MAX;
    }

    /** @return array{page_size: int, max_pages: int, query_length: int} */
    public function paletteSearchLimits(): array
    {
        $values = [];
        foreach (self::PALETTE_SEARCH_LIMITS as $name => $limit) {
            $value = $this->getString('palette.search_'.$name, (string) $limit['default']);
            $values[$name] = ctype_digit($value) && (int) $value >= $limit['min'] && (int) $value <= $limit['max']
                ? (int) $value : $limit['default'];
        }

        return $values;
    }

    public function getExportProfile(): string
    {
        return $this->getChoice('export.default_profile', self::EXPORT_PROFILES);
    }

    public function getExportScreenshotMode(): string
    {
        return $this->getChoice('export.screenshot_mode', self::EXPORT_SCREENSHOT_MODES);
    }

    public function isPeriodicRecheckEnabled(): bool
    {
        return $this->liveBoundedInt('recheck.periodic_enabled', self::RECHECK_PERIODIC_ENABLED) === 1;
    }

    public function getRecheckIntervalDays(): int
    {
        return min(self::RECHECK_INTERVAL[1], max(self::RECHECK_INTERVAL[0], $this->getInt('recheck.interval_days', (int) self::DEFAULTS['recheck.interval_days'])));
    }

    public function getRecheckErrorBackoffDays(): int
    {
        return min(self::RECHECK_ERROR_BACKOFF[1], max(self::RECHECK_ERROR_BACKOFF[0], $this->getInt('recheck.error_backoff_days', (int) self::DEFAULTS['recheck.error_backoff_days'])));
    }

    public function getRecheckFixedReviewDays(): int
    {
        $value = trim($this->getString('recheck.fixed_review_days'));

        return ctype_digit($value) && (int) $value >= self::RECHECK_FIXED_REVIEW[0] && (int) $value <= self::RECHECK_FIXED_REVIEW[1]
            ? (int) $value
            : (int) self::DEFAULTS['recheck.fixed_review_days'];
    }

    public function gmailTrackingIntervalMinutes(): int
    {
        return $this->liveBoundedInt('gmail.track_interval_minutes', self::GMAIL_INTERVAL);
    }

    public function gmailSentSyncEnabled(): bool
    {
        return $this->liveBoundedInt('gmail.sent_sync', [0, 1]) === 1;
    }

    public function gmailAutoMutationsEnabled(): bool
    {
        return $this->liveBoundedInt('gmail.auto_mutations', [0, 1]) === 1;
    }

    public function gmailSyncMaxMessages(): int
    {
        return $this->liveBoundedInt('gmail.sync_max_messages', self::GMAIL_SYNC_MAX_MESSAGES);
    }

    /** @return list<string> */
    public function gmailWorkerIds(): array
    {
        $value = trim((string) $this->entityManager->getConnection()->fetchOne('SELECT value FROM setting WHERE id = ?', ['gmail.worker_ids']));
        return $value === '' ? [] : array_values(array_unique(array_map('trim', explode(',', $value))));
    }

    public function gmailDeletedReminderDays(): int
    {
        return $this->liveBoundedInt('gmail.deleted_reminder_days', self::GMAIL_REMINDER_DAYS);
    }

    public function gmailFollowUpDays(): int
    {
        return $this->liveBoundedInt('gmail.follow_up_days', self::GMAIL_REMINDER_DAYS);
    }

    private function liveBoundedInt(string $key, array $range): int
    {
        // Workers remain resident while settings can change in another request.
        $value = trim((string) $this->entityManager->getConnection()->fetchOne('SELECT value FROM setting WHERE id = ?', [$key]));
        return ctype_digit($value) && (int) $value >= $range[0] && (int) $value <= $range[1]
            ? (int) $value : (int) self::DEFAULTS[$key];
    }

    /** @param list<string> $choices */
    private function getChoice(string $key, array $choices): string
    {
        $value = trim($this->getString($key));

        return in_array($value, $choices, true) ? $value : self::DEFAULTS[$key];
    }

    private function getRaw(string $key): ?string
    {
        $setting = $this->entityManager->find(Setting::class, $key);
        if (!$setting instanceof Setting) {
            return null;
        }

        return $setting->getValue();
    }
}
