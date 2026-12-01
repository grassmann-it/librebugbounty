<?php

namespace App\Tests;

use App\Entity\Setting;
use App\Service\SettingsService;


final class SettingsServiceTest extends DatabaseTestCase
{
    public function testDefaultsAreAvailableWhenUnset(): void
    {
        $service = new SettingsService($this->entityManager);

        self::assertSame('OPENBUGBOUNTY', $service->getDefaultPayload());
        self::assertSame(45000, $service->getReviewScanTimeoutMs());
        self::assertSame(0, $service->getReviewDecisionDelaySeconds());
        self::assertSame(5, $service->getReviewPreloadCount());
        self::assertSame('25', $service->getInventoryPageSize());
        self::assertSame(200, $service->getInventoryBatchLimit());
        self::assertSame('report', $service->getExportProfile());
        self::assertSame('latest', $service->getExportScreenshotMode());
    }

    public function testSettingsCanBeSavedAndReloaded(): void
    {
        $service = new SettingsService($this->entityManager);
        $service->save([
            'intake.default_payload' => 'PAYLOAD123',
            'review.scan_timeout_ms' => '30000',
            'review.decision_delay_seconds' => '3',
            'review.preload_count' => '30',
            'inventory.page_size' => '50',
            'inventory.batch_limit' => '35',
            'export.default_profile' => 'state',
            'export.screenshot_mode' => 'none',
        ]);

        self::assertSame('PAYLOAD123', $service->getDefaultPayload());
        self::assertSame(30000, $service->getReviewScanTimeoutMs());
        self::assertSame(3, $service->getReviewDecisionDelaySeconds());
        self::assertSame(30, $service->getReviewPreloadCount());
        self::assertSame('50', $service->getInventoryPageSize());
        self::assertSame(35, $service->getInventoryBatchLimit());
        self::assertSame('state', $service->getExportProfile());
        self::assertSame('none', $service->getExportScreenshotMode());
    }

    public function testScreenshotTimeoutIsAlwaysClampedToTheWorkerLimits(): void
    {
        $service = new SettingsService($this->entityManager);

        $service->save(['review.scan_timeout_ms' => '999']);
        self::assertSame(1000, $service->getReviewScanTimeoutMs());
        $service->save(['review.scan_timeout_ms' => '120001']);
        self::assertSame(120000, $service->getReviewScanTimeoutMs());
    }

    public function testDecisionPauseOnlyUsesSupportedDurations(): void
    {
        $service = new SettingsService($this->entityManager);

        foreach (['0', '3', '5'] as $value) {
            $service->save(['review.decision_delay_seconds' => $value]);
            self::assertSame((int) $value, $service->getReviewDecisionDelaySeconds());
        }
        foreach ([null, '', '2', '-1', '3.5', '3e0', '03', 'invalid'] as $value) {
            $service->save(['review.decision_delay_seconds' => $value]);
            self::assertSame(0, $service->getReviewDecisionDelaySeconds());
        }
    }

    public function testReviewPreloadCountAcceptsTheRangeWithoutChangingStoredValues(): void
    {
        $service = new SettingsService($this->entityManager);

        foreach (['0', '5', '30', '50', ' 30 ', '030', '000'] as $value) {
            $service->save(['review.preload_count' => $value]);
            self::assertSame((int) $value, $service->getReviewPreloadCount());
            self::assertSame($value, $this->entityManager->find(Setting::class, 'review.preload_count')->getValue());
        }
        foreach ([null, '', ' ', '-1', '51', '30.0', '3e1', '+30', 'invalid', str_repeat('9', 100)] as $value) {
            $service->save(['review.preload_count' => $value]);
            self::assertSame(5, $service->getReviewPreloadCount());
            self::assertSame($value, $this->entityManager->find(Setting::class, 'review.preload_count')->getValue());
        }
    }

    public function testInvalidStoredPreferencesFallBackWithoutRepairingTheDatabase(): void
    {
        $service = new SettingsService($this->entityManager);
        foreach ([
            [null, null, null],
            ['', '', ''],
            ['all', 'zip', 'assessment'],
            ['025', 'REPORT', 'LATEST'],
            ['25.0', 'unknown', 'unknown'],
        ] as [$pageSize, $profile, $screenshots]) {
            $service->save([
                'inventory.page_size' => $pageSize,
                'export.default_profile' => $profile,
                'export.screenshot_mode' => $screenshots,
            ]);
            self::assertSame('25', $service->getInventoryPageSize());
            self::assertSame('report', $service->getExportProfile());
            self::assertSame('latest', $service->getExportScreenshotMode());
            self::assertSame($pageSize, $this->entityManager->find(Setting::class, 'inventory.page_size')->getValue());
            self::assertSame($profile, $this->entityManager->find(Setting::class, 'export.default_profile')->getValue());
            self::assertSame($screenshots, $this->entityManager->find(Setting::class, 'export.screenshot_mode')->getValue());
        }
    }
}
