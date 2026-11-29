<?php

namespace App\Service;

use App\Entity\Setting;
use Doctrine\ORM\EntityManagerInterface;

final class SettingsService
{
    public const INVENTORY_PAGE_SIZES = ['10', '25', '50', '100'];
    public const INVENTORY_BATCH_MIN = 1;
    public const INVENTORY_BATCH_MAX = 1000;

    public const PALETTE_SEARCH_LIMITS = [
        'page_size' => ['default' => 8, 'min' => 1, 'max' => 30],
        'max_pages' => ['default' => 10, 'min' => 1, 'max' => 50],
        'query_length' => ['default' => 120, 'min' => 36, 'max' => 256],
    ];

    public const DEFAULTS = [
        'intake.default_payload' => 'OPENBUGBOUNTY',
        'intake.paste_submit' => '0',
        'review.scan_timeout_ms' => '45000',
        'review.decision_delay_seconds' => '0',
        'review.preload_count' => '5',
        'inventory.page_size' => '25',
        'inventory.batch_limit' => '200',
        'export.default_profile' => 'report',
        'export.screenshot_mode' => 'latest',
        'recheck.interval_days' => '14',
        'recheck.error_backoff_days' => '3',
        'recheck.fixed_review_days' => '14',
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
        foreach ($values as $key => $value) {
            $setting = $this->entityManager->find(Setting::class, (string) $key);
            if (!$setting instanceof Setting) {
                $setting = new Setting();
                $setting->setId((string) $key);
                $this->entityManager->persist($setting);
            }

            $setting->setValue($value !== null ? (string) $value : null);
        }

        $this->entityManager->flush();
    }

    public function getDefaultPayload(): string
    {
        return $this->getString('intake.default_payload', self::DEFAULTS['intake.default_payload']);
    }

    public function isPasteSubmitEnabled(): bool
    {
        return $this->getBool('intake.paste_submit');
    }

    public function getReviewScanTimeoutMs(): int
    {
        return min(120000, max(1000, $this->getInt('review.scan_timeout_ms', (int) self::DEFAULTS['review.scan_timeout_ms'])));
    }

    public function getReviewDecisionDelaySeconds(): int
    {
        $value = trim($this->getString('review.decision_delay_seconds', self::DEFAULTS['review.decision_delay_seconds']));

        return in_array($value, ['0', '3', '5'], true) ? (int) $value : 0;
    }

    public function getReviewPreloadCount(): int
    {
        $value = trim($this->getString('review.preload_count', self::DEFAULTS['review.preload_count']));

        return ctype_digit($value) && (int) $value <= 50
            ? (int) $value
            : (int) self::DEFAULTS['review.preload_count'];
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
        return $this->getChoice('export.default_profile', ['urls', 'state', 'report']);
    }

    public function getExportScreenshotMode(): string
    {
        return $this->getChoice('export.screenshot_mode', ['basis', 'latest', 'all', 'none']);
    }

    public function getRecheckIntervalDays(): int
    {
        return min(90, max(1, $this->getInt('recheck.interval_days', (int) self::DEFAULTS['recheck.interval_days'])));
    }

    public function getRecheckErrorBackoffDays(): int
    {
        return min(30, max(1, $this->getInt('recheck.error_backoff_days', (int) self::DEFAULTS['recheck.error_backoff_days'])));
    }

    public function getRecheckFixedReviewDays(): int
    {
        $value = trim($this->getString('recheck.fixed_review_days'));

        return ctype_digit($value) && (int) $value >= 1 && (int) $value <= 90
            ? (int) $value
            : (int) self::DEFAULTS['recheck.fixed_review_days'];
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
