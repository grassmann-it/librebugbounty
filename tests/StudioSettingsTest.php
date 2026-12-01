<?php

namespace App\Tests;

use App\AppInfo;
use App\Service\SettingsService;
use App\Service\UiTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class StudioSettingsTest extends DatabaseTestCase
{
    private Session $session;

    protected function usesGermanCopy(): bool
    {
        return false;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new Session(new MockArraySessionStorage());
    }

    public function testCanonicalAndCachedLegacySettingsPathsRenderTheSameStudioPageWithoutWrites(): void
    {
        $before = $this->rows();
        foreach (['/settings', '/legacy/settings'] as $path) {
            $response = $this->request($path);
            self::assertSame(Response::HTTP_OK, $response->getStatusCode());
            self::assertStringContainsString('text/html', (string) $response->headers->get('Content-Type'));
            self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $xpath = $this->xpath($response->getContent());
            self::assertSame(1, $xpath->query('//body[@data-studio-settings]')->length);
            self::assertSame('/settings', $xpath->evaluate('string(//form[@method="post"]/@action)'));
            self::assertSame(SettingsService::DEFAULTS['intake.default_payload'], $xpath->evaluate('string(//input[@name="default_payload"]/@value)'));
            self::assertSame(SettingsService::DEFAULTS['review.scan_timeout_ms'], $xpath->evaluate('string(//input[@name="review_timeout_ms"]/@value)'));
            self::assertSame('0', $xpath->evaluate('string(//select[@name="review_decision_delay_seconds"]/option[@selected]/@value)'));
            self::assertSame(3, $xpath->query('//select[@name="review_decision_delay_seconds"]/option')->length);
            self::assertSame(1, $xpath->query('//label[@for="settings-review-decision-delay"]')->length);
            self::assertSame('settings-review-decision-delay-hint', $xpath->evaluate('string(//select[@name="review_decision_delay_seconds"]/@aria-describedby)'));
            self::assertSame('5', $xpath->evaluate('string(//input[@name="review_preload_count"]/@value)'));
            self::assertSame('0', $xpath->evaluate('string(//input[@name="review_preload_count"]/@min)'));
            self::assertSame('50', $xpath->evaluate('string(//input[@name="review_preload_count"]/@max)'));
            self::assertSame(1, $xpath->query('//label[@for="settings-review-preload-count"]')->length);
            self::assertSame('settings-review-preload-count-hint', $xpath->evaluate('string(//input[@name="review_preload_count"]/@aria-describedby)'));
            self::assertSame('25', $xpath->evaluate('string(//select[@name="inventory_page_size"]/option[@selected]/@value)'));
            self::assertSame('report', $xpath->evaluate('string(//select[@name="export_profile"]/option[@selected]/@value)'));
            self::assertSame('latest', $xpath->evaluate('string(//select[@name="export_screenshot_mode"]/option[@selected]/@value)'));
            self::assertSame(0, $xpath->query('//select[@name="inventory_page_size"]/option[@value="all"]')->length);
            self::assertSame(6, $xpath->query('//form[@id="settings-preferences"]/section/h2')->length);
            self::assertSame(10, $xpath->query('//*[@data-settings-index]//a')->length);
            self::assertSame('30', $xpath->evaluate('string(//input[@name="gmail_track_interval_minutes"]/@value)'));
            self::assertSame('5', $xpath->evaluate('string(//input[@name="gmail_track_interval_minutes"]/@min)'));
            self::assertSame('1440', $xpath->evaluate('string(//input[@name="gmail_track_interval_minutes"]/@max)'));
            self::assertSame('1', $xpath->evaluate('string(//input[@name="gmail_deleted_reminder_days"]/@value)'));
            self::assertSame('14', $xpath->evaluate('string(//input[@name="gmail_follow_up_days"]/@value)'));
            self::assertSame(SettingsService::DEFAULTS['recheck.interval_days'], $xpath->evaluate('string(//input[@name="recheck_interval_days"]/@value)'));
            self::assertSame(SettingsService::DEFAULTS['recheck.error_backoff_days'], $xpath->evaluate('string(//input[@name="recheck_error_backoff_days"]/@value)'));
            self::assertSame('14', $xpath->evaluate('string(//input[@name="recheck_fixed_review_days"]/@value)'));
            self::assertSame('1', $xpath->evaluate('string(//input[@name="recheck_fixed_review_days"]/@min)'));
            self::assertSame('90', $xpath->evaluate('string(//input[@name="recheck_fixed_review_days"]/@max)'));
            self::assertSame(0, $xpath->query('//*[@data-health-kind or @data-about-release or @data-documentation-links]')->length);
            self::assertSame(1, $xpath->query('//*[@data-restrictions]')->length);
            self::assertSame(0, $xpath->query('//a[starts-with(@href,"/legacy")]')->length);
            self::assertSame(1, $xpath->query('//a[@href="/settings" and @aria-current="page" and @data-shortcut-action="nav.settings"]')->length);
        }
        self::assertSame($before, $this->rows());
    }

    public function testContactBoardPreferenceSurvivesSubmissionsWithoutThatField(): void
    {
        $settings = self::getContainer()->get(SettingsService::class);
        $token = $this->xpath($this->request('/settings')->getContent())->evaluate('string(//form/input[@name="_token"]/@value)');
        $core = ['default_payload'=>'FIXTURE','review_timeout_ms'=>'45000'];
        self::assertFalse($settings->getBool('review.contact_board'));
        self::assertSame(403, $this->request('/settings','POST',$core + ['review_contact_board'=>'1'])->getStatusCode());
        self::assertSame(400, $this->request('/settings','POST',$core + ['_token'=>$token, 'review_contact_board'=>'unknown'])->getStatusCode());
        self::assertSame(302, $this->request('/settings','POST',$core + ['_token'=>$token, 'review_contact_board'=>'1'])->getStatusCode());
        self::assertTrue($settings->getBool('review.contact_board'));
        self::assertSame(302, $this->request('/settings','POST',$core + ['_token'=>$token])->getStatusCode());
        $page = $this->xpath($this->request('/settings')->getContent());
        self::assertSame(1, $page->query('//input[@type="checkbox" and @name="review_contact_board" and @checked]')->length);
        self::assertSame(302, $this->request('/settings','POST',$core + ['_token'=>$token, 'review_contact_board'=>'0'])->getStatusCode());
        self::assertFalse($settings->getBool('review.contact_board'));
    }

    public function testThemePersistsAcrossStudioPagesAndRejectsUnknownChoices(): void
    {
        $page = $this->xpath($this->request('/settings')->getContent());
        self::assertSame(['system', 'dark', 'light'], array_map(
            static fn (\DOMElement $option): string => $option->getAttribute('value'),
            iterator_to_array($page->query('//select[@id="settings-theme"]/option')),
        ));
        self::assertSame('dark', $page->evaluate('string(/html/@data-theme)'));
        self::assertSame('/theme/light?return=%2Fsettings', $page->evaluate('string(//*[@data-theme-switcher]//a[@data-theme-target="light"]/@href)'));
        self::assertSame(1, $page->query('//*[@data-theme-switcher]//a[@data-theme-target="dark"]')->length);

        self::assertSame(403, $this->request('/theme/light')->getStatusCode());
        $switch = Request::create('/theme/light?return=%2Ffindings');
        $switch->headers->set('Sec-Fetch-Site', 'same-origin');
        $switch->setSession($this->session);
        $switched = self::$kernel->handle($switch);
        self::assertSame(303, $switched->getStatusCode());
        self::assertSame('/findings', $switched->headers->get('Location'));
        self::assertSame('light', $this->xpath($this->request('/')->getContent())->evaluate('string(/html/@data-theme)'));

        $core = ['default_payload' => 'FIXTURE', 'review_timeout_ms' => '45000'];
        foreach (['light' => '#f4f5f6', 'dark' => '#0d0f11'] as $theme => $color) {
            self::assertSame(302, $this->saveSettings($core + ['theme' => $theme])->getStatusCode());
            $intake = $this->xpath($this->request('/')->getContent());
            self::assertSame($theme, $intake->evaluate('string(/html/@data-theme)'));
            self::assertSame($color, $intake->evaluate('string(//meta[@name="theme-color" and not(@media)]/@content)'));
        }

        $invalid = $this->saveSettings($core + ['theme' => 'other']);
        self::assertSame(422, $invalid->getStatusCode());
        self::assertSame('dark', $this->xpath($invalid->getContent())->evaluate('string(/html/@data-theme)'));

        $legacySave = $this->saveSettings($core);
        self::assertSame(302, $legacySave->getStatusCode());
        self::assertSame('dark', self::getContainer()->get(SettingsService::class)->uiTheme());
        self::assertSame(302, $this->saveSettings($core + ['theme' => 'system'])->getStatusCode());
        $system = $this->xpath($this->request('/')->getContent());
        self::assertSame('system', $system->evaluate('string(/html/@data-theme)'));
        self::assertSame(2, $system->query('//meta[@name="theme-color" and @media]')->length);
    }

    public function testCoreSettingsRequireAValidToken(): void
    {
        $parameters = ['default_payload' => 'FIXTURE', 'review_timeout_ms' => '45000'];
        $before = $this->rows();
        foreach ([[], ['_token' => 'wrong'], ['_token' => ['wrong']]] as $token) {
            $response = $this->request('/settings', 'POST', $parameters + $token);
            self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
            self::assertSame($before, $this->rows());
        }

        self::assertSame(Response::HTTP_FOUND, $this->saveSettings($parameters)->getStatusCode());
        self::assertSame('FIXTURE', self::getContainer()->get(SettingsService::class)->getDefaultPayload());
    }

    public function testPaletteLimitsExposeBoundsAndSaveAtomically(): void
    {
        $page = $this->xpath($this->request('/settings')->getContent());
        foreach (SettingsService::PALETTE_SEARCH_LIMITS as $name => $limit) {
            $field = 'palette_search_'.$name;
            foreach (['default' => 'value', 'min' => 'min', 'max' => 'max'] as $key => $attribute) {
                self::assertSame((string) $limit[$key], $page->evaluate('string(//input[@id="'.$field.'"]/@'.$attribute.')'));
            }
        }
        $settings = self::getContainer()->get(SettingsService::class);
        $core = ['default_payload' => 'FIXTURE', 'review_timeout_ms' => '45000'];
        self::assertSame(302, $this->saveSettings($core + ['palette_search' => ['page_size' => '1', 'max_pages' => '50', 'query_length' => '36']])->getStatusCode());
        $expected = ['page_size' => 1, 'max_pages' => 50, 'query_length' => 36];
        self::assertSame($expected, $settings->paletteSearchLimits());
        $invalid = $this->saveSettings($core + ['palette_search' => ['page_size' => '30', 'max_pages' => '51']]);
        self::assertSame(422, $invalid->getStatusCode());
        self::assertSame(1, $this->xpath($invalid->getContent())->query('//input[@id="palette_search_max_pages" and @aria-invalid="true" and @value="51"]')->length);
        self::assertSame($expected, $settings->paletteSearchLimits());
        self::assertSame(302, $this->saveSettings($core)->getStatusCode());
        self::assertSame($expected, $settings->paletteSearchLimits());
    }

    public function testFixedReviewWindowAcceptsBothLimitsAndRejectsInvalidValues(): void
    {
        $settings = self::getContainer()->get(SettingsService::class);
        $core = ['default_payload' => 'FIXTURE', 'review_timeout_ms' => '45000'];
        self::assertSame(14, $settings->getRecheckFixedReviewDays());

        foreach (['1', '90'] as $days) {
            $response = $this->saveSettings($core + ['recheck_fixed_review_days' => $days]);
            self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
            self::assertSame((int) $days, $settings->getRecheckFixedReviewDays());
        }
        foreach (['0', '91', '3.5', '1e1', ''] as $invalid) {
            $response = $this->saveSettings($core + ['recheck_fixed_review_days' => $invalid]);
            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
            self::assertStringContainsString('The review window must be a whole number between 1 and 90 days.', $response->getContent());
            $input = $this->xpath($response->getContent())->query('//*[@id="settings-recheck-fixed-review"]')->item(0);
            self::assertSame($invalid, $input->getAttribute('value'));
            self::assertSame('90', $input->getAttribute('data-saved-value'));
            self::assertSame(90, $settings->getRecheckFixedReviewDays());
        }
    }

    public function testSetupShowsLocalReadinessAndLinksToExistingConfiguration(): void
    {
        $before = $this->rows();
        $xpath = $this->xpath($this->request('/settings')->getContent());
        foreach ([
            'provider' => ['warn', '/ai/models#providers'],
            'writer' => ['sim', '/ai/models?role=writer#role-writer'],
            'reviewer' => ['sim', '/ai/models?role=reviewer#role-reviewer'],
            'cribrum' => ['err', '/ai/models#role-cribrum'],
            'writing' => ['warn', '/settings/ai'],
            'hunter' => ['optional', '/ai/connections/hunter?step=connect'],
            'worker' => ['warn', '/status#health'],
            'backup' => ['manual', '/docs/backup'],
        ] as $step => [$status, $link]) {
            $row = '//*[@data-setup-step="'.$step.'"]';
            self::assertSame($status, $xpath->evaluate('string('.$row.'/@data-setup-status)'), $step);
            self::assertSame($link, $xpath->evaluate('string('.$row.'/a/@href)'), $step);
        }
        self::assertSame($before, $this->rows());
    }

    public static function aboutLocales(): iterable
    {
        yield 'German' => ['de'];
        yield 'English' => ['en'];
    }

    #[DataProvider('aboutLocales')]
    public function testNamedReleaseAndVisibleAboutRenderInBothLanguagesWithoutChangingSettings(string $locale): void
    {
        self::getContainer()->set(UiTranslator::class, new UiTranslator($locale));
        $before = $this->rows();
        $response = $this->request('/about');
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $xpath = $this->xpath($response->getContent());
        self::assertSame($locale, $xpath->evaluate('string(/html/@lang)'));
        self::assertSame(AppInfo::RELEASE_NAME, trim($xpath->evaluate('string(//*[contains(concat(" ", normalize-space(@class), " "), " studio-brand-tag ")])')));
        self::assertStringContainsString(AppInfo::RELEASE_NAME, $xpath->evaluate('string(//title)'));
        self::assertSame(1, $xpath->query('//*[@id="about"]//*[contains(concat(" ", normalize-space(@class), " "), " studio-about-logo ")]')->length);
        self::assertSame(1, $xpath->query('//*[@id="about"]//*[@data-about-release]')->length);
        $release = $xpath->evaluate('string(//*[@data-about-release])');
        self::assertStringContainsString(AppInfo::NAME, $release);
        self::assertStringContainsString('v'.AppInfo::VERSION, $release);
        self::assertStringContainsString(AppInfo::RELEASE_NAME, $release);
        self::assertSame(3, $xpath->query('//*[@data-release-notes]/ul/li')->length);
        $history = $xpath->query('//*[@data-release-history]//*[@data-release-entry]/h4');
        self::assertSame(6, $history->length);
        self::assertSame('2.3.0 Incus', trim($history->item(0)->textContent));
        self::assertSame('2.2.0 Cribrum', trim($history->item(1)->textContent));
        self::assertSame('2.1.0 Moneta (Conatus)', trim($history->item(2)->textContent));
        foreach ([AppInfo::HOMEPAGE, AppInfo::FLICKR_URL, AppInfo::OPENBUGBOUNTY_URL, AppInfo::REPOSITORY] as $href) {
            self::assertSame(1, $xpath->query('//*[@id="about"]//a[@href="'.$href.'" and @target="_blank" and contains(@rel,"noopener")]')->length);
        }
        self::assertSame(1, $xpath->query('//*[@id="about"]//a[@href="/docs/changelog" and not(@target)]')->length);
        foreach (['usage', 'readme', 'backup', 'changelog', 'roadmap'] as $page) {
            self::assertSame(1, $xpath->query('//*[@data-documentation-links]//a[@href="/docs/'.$page.'"]')->length);
        }
        self::assertStringContainsString(AppInfo::LICENSE, $xpath->evaluate('string(//*[@id="about"])'));
        self::assertSame(5, $xpath->query('//*[@id="about"]//dl/div')->length);
        self::assertSame(0, $xpath->query('//*[@id="about"]//details')->length);
        foreach ([AppInfo::FLICKR_URL, AppInfo::OPENBUGBOUNTY_URL] as $href) {
            self::assertSame(1, $xpath->query('//*[@id="about"]//a[not(ancestor::details) and @href="'.$href.'"]')->length);
        }
        self::assertStringContainsString('Proudly vibe-coded.', $xpath->evaluate('string(//*[@id="about"])'));
        self::assertSame(1, $xpath->query('//form[@method="post" and @action="/about/check-update" and @data-release-check-form]')->length);
        self::assertSame(0, $xpath->query('//form[not(@data-release-check-form)]')->length);
        self::assertSame(AppInfo::DONATION_URL, $xpath->evaluate('string(//*[@id="support"]//a/@href)'));
        self::assertSame($before, $this->rows());
    }

    public function testInvalidSubmissionRetainsEveryInputAndDoesNotPartiallySave(): void
    {
        $settings = self::getContainer()->get(SettingsService::class);
        $settings->save([
            'intake.default_payload' => 'ORIGINAL',
            'review.scan_timeout_ms' => '45000',
            'review.decision_delay_seconds' => '3',
        ]);
        $before = $this->rows();

        foreach ([
            ['NEW-PAYLOAD', '999'],
            ['NEW-PAYLOAD', '120001'],
            ['NEW-PAYLOAD', '12.5'],
            ['', '60000'],
        ] as [$payload, $timeout]) {
            $response = $this->saveSettings([
                'default_payload' => $payload,
                'review_timeout_ms' => $timeout,
                'review_decision_delay_seconds' => '5',
                'review_preload_count' => '30',
            ]);
            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
            $xpath = $this->xpath($response->getContent());
            self::assertSame($payload, $xpath->evaluate('string(//input[@name="default_payload"]/@value)'));
            self::assertSame($timeout, $xpath->evaluate('string(//input[@name="review_timeout_ms"]/@value)'));
            self::assertSame('5', $xpath->evaluate('string(//select[@name="review_decision_delay_seconds"]/option[@selected]/@value)'));
            self::assertSame('30', $xpath->evaluate('string(//input[@name="review_preload_count"]/@value)'));
            self::assertGreaterThanOrEqual(1, $xpath->query('//*[@aria-invalid="true"]')->length);
            self::assertSame($before, $this->rows());
        }

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->saveSettings([
            'default_payload' => ['ARRAY'], 'review_timeout_ms' => '45000',
        ])->getStatusCode());
        self::assertSame($before, $this->rows());
    }

    public function testHistoricalTimeoutValuesAreDisplayedWithinTheEffectiveLimits(): void
    {
        $settings = self::getContainer()->get(SettingsService::class);

        foreach ([['999', '1000'], ['120001', '120000']] as [$stored, $displayed]) {
            $settings->save(['review.scan_timeout_ms' => $stored]);
            $xpath = $this->xpath($this->request('/settings')->getContent());

            self::assertSame($displayed, $xpath->evaluate('string(//input[@name="review_timeout_ms"]/@value)'));
        }
    }

    public function testRecheckIntervalsCanBeSavedAndShorteningPullsOldFutureSlotsForward(): void
    {
        $settings = self::getContainer()->get(SettingsService::class);
        $domain = new \App\Entity\Domain();
        $domain->setHostname('settings-shorten.example')->setScheme('https');
        $this->entityManager->persist($domain);
        $finding = new \App\Entity\Finding();
        $finding->setDomain($domain)->setTitle('old-schedule')->setType('stored-case')
            ->setSeverity('medium')->setStatus('reported')
            ->setUrl('https://settings-shorten.example/case')->setMethod('GET');
        $finding->setLastRetestedAt(new \DateTimeImmutable('-30 days'));
        $finding->setNextDueAt(new \DateTimeImmutable('+13 days'));
        $this->entityManager->flush();

        $response = $this->saveSettings([
            'default_payload' => 'RELEASE-MARKER',
            'review_timeout_ms' => '45000',
            'recheck_interval_days' => '7',
            'recheck_error_backoff_days' => '5',
        ]);

        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        self::assertSame(7, $settings->getRecheckIntervalDays());
        self::assertSame(5, $settings->getRecheckErrorBackoffDays());
        $slot = $this->entityManager->getConnection()->fetchOne(
            'SELECT next_due_at FROM finding WHERE id = ?',
            [$finding->getId()],
        );
        self::assertLessThanOrEqual((new \DateTimeImmutable())->format('Y-m-d H:i:s'), $slot);

        $xpath = $this->xpath($this->request('/settings')->getContent());
        self::assertSame('7', $xpath->evaluate('string(//input[@name="recheck_interval_days"]/@value)'));
        self::assertSame('5', $xpath->evaluate('string(//input[@name="recheck_error_backoff_days"]/@value)'));
    }

    public function testInvalidRecheckIntervalsAreRejectedWithoutSavingAnySettings(): void
    {
        $settings = self::getContainer()->get(SettingsService::class);
        $settings->save(['recheck.interval_days' => '14']);
        $before = $this->rows();

        foreach (['0', '91', '-7', '3.5', 'abc', ''] as $interval) {
            $response = $this->saveSettings([
                'default_payload' => 'RELEASE-MARKER',
                'review_timeout_ms' => '45000',
                'recheck_interval_days' => $interval,
                'recheck_error_backoff_days' => '31',
            ]);

            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
            $xpath = $this->xpath($response->getContent());
            self::assertSame($interval, $xpath->evaluate('string(//input[@name="recheck_interval_days"]/@value)'));
            self::assertSame(1, $xpath->query('//input[@name="recheck_interval_days" and @aria-invalid="true"]')->length);
            self::assertSame(1, $xpath->query('//input[@name="recheck_error_backoff_days" and @aria-invalid="true"]')->length);
            self::assertSame($before, $this->rows());
        }
    }

    public function testValidSubmissionSavesBothValuesTogetherAndUsesPostRedirectGet(): void
    {
        $settings = self::getContainer()->get(SettingsService::class);
        $settings->save([
            'review.decision_delay_seconds' => '3',
            'review.preload_count' => '30',
            'inventory.page_size' => '25',
            'export.default_profile' => 'urls',
            'export.screenshot_mode' => 'none',
        ]);
        $response = $this->saveSettings([
            'default_payload' => '  RELEASE-MARKER  ',
            'review_timeout_ms' => '120000',
        ]);

        self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        self::assertSame('/settings', parse_url($response->headers->get('Location'), PHP_URL_PATH));
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        self::assertArrayHasKey('message', $query);
        self::assertSame('RELEASE-MARKER', $settings->getDefaultPayload());
        self::assertSame(120000, $settings->getReviewScanTimeoutMs());
        self::assertSame(3, $settings->getReviewDecisionDelaySeconds());
        self::assertSame(30, $settings->getReviewPreloadCount());
        self::assertSame('25', $settings->getInventoryPageSize());
        self::assertSame('urls', $settings->getExportProfile());
        self::assertSame('none', $settings->getExportScreenshotMode());
        self::assertSame(200, $this->request($response->headers->get('Location'))->getStatusCode());
    }

    #[DataProvider('aboutLocales')]
    public function testReviewPreloadCountCanBeConfiguredAndDisabledInBothLanguages(string $locale): void
    {
        self::getContainer()->set(UiTranslator::class, new UiTranslator($locale));
        $settings = self::getContainer()->get(SettingsService::class);
        foreach (['30', '50', '0', ' 030 '] as $value) {
            $response = $this->saveSettings([
                'default_payload' => 'RELEASE-MARKER',
                'review_timeout_ms' => '45000',
                'review_preload_count' => $value,
            ]);

            self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
            self::assertSame((int) $value, $settings->getReviewPreloadCount());
            $before = $this->rows();
            $xpath = $this->xpath($this->request('/settings')->getContent());
            self::assertSame((string) (int) $value, $xpath->evaluate('string(//input[@name="review_preload_count"]/@value)'));
            self::assertSame($locale === 'de' ? 'Fälle vorladen' : 'Cases to preload', trim($xpath->evaluate('string(//label[@for="settings-review-preload-count"])')));
            self::assertSame($before, $this->rows());
        }
    }

    public function testInvalidReviewPreloadCountRetainsInputsAndDoesNotPartiallySave(): void
    {
        self::getContainer()->get(SettingsService::class)->save([
            'intake.default_payload' => 'ORIGINAL',
            'review.scan_timeout_ms' => '45000',
            'review.preload_count' => '30',
        ]);
        $before = $this->rows();
        $parameters = ['default_payload' => 'CHANGED', 'review_timeout_ms' => '60000'];

        foreach (['', '-1', '51', '30.5', '3e1', '+30', 'invalid', str_repeat('9', 100)] as $value) {
            $response = $this->saveSettings($parameters + ['review_preload_count' => $value]);
            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
            $xpath = $this->xpath($response->getContent());
            self::assertSame('CHANGED', $xpath->evaluate('string(//input[@name="default_payload"]/@value)'));
            self::assertSame('60000', $xpath->evaluate('string(//input[@name="review_timeout_ms"]/@value)'));
            self::assertSame($value, $xpath->evaluate('string(//input[@name="review_preload_count"]/@value)'));
            self::assertSame(1, $xpath->query('//input[@name="review_preload_count" and @aria-invalid="true"]')->length);
            foreach (explode(' ', $xpath->evaluate('string(//input[@name="review_preload_count"]/@aria-describedby)')) as $id) {
                self::assertSame(1, $xpath->query('//*[@id="'.$id.'"]')->length);
            }
            self::assertSame($before, $this->rows());
        }
        foreach ([null, ['30']] as $value) {
            self::assertSame(Response::HTTP_BAD_REQUEST, $this->saveSettings($parameters + ['review_preload_count' => $value])->getStatusCode());
            self::assertSame($before, $this->rows());
        }
    }

    public function testInvalidStoredReviewPreloadCountDisplaysTheDefaultWithoutRepairingIt(): void
    {
        self::getContainer()->get(SettingsService::class)->save(['review.preload_count' => 'invalid']);
        $before = $this->rows();
        $xpath = $this->xpath($this->request('/settings')->getContent());
        self::assertSame('5', $xpath->evaluate('string(//input[@name="review_preload_count"]/@value)'));
        self::assertSame($before, $this->rows());
    }

    public function testReviewOfflineDeferSettingHasBoundsAndCanBeSaved(): void
    {
        $xpath = $this->xpath($this->request('/settings')->getContent());
        $input = '//input[@name="review_offline_defer_days"]';
        self::assertSame('7', $xpath->evaluate('string('.$input.'/@value)'));
        self::assertSame('1', $xpath->evaluate('string('.$input.'/@min)'));
        self::assertSame('90', $xpath->evaluate('string('.$input.'/@max)'));
        $parameters = ['default_payload' => 'OPENBUGBOUNTY', 'review_timeout_ms' => '45000'];
        $settings = self::getContainer()->get(SettingsService::class);
        foreach (['1', '90'] as $valid) {
            self::assertSame(302, $this->saveSettings($parameters + ['review_offline_defer_days' => $valid])->getStatusCode());
            self::assertSame((int) $valid, $settings->getReviewOfflineDeferDays());
        }
        $before = $this->rows();
        foreach (['0', '91', '3.5'] as $invalid) {
            self::assertSame(422, $this->saveSettings($parameters + ['review_offline_defer_days' => $invalid])->getStatusCode());
            self::assertSame($before, $this->rows());
        }
    }

    public function testDecisionPauseCanBeEnabledChangedAndDisabled(): void
    {
        $settings = self::getContainer()->get(SettingsService::class);
        foreach (['3', '5', '0'] as $value) {
            $response = $this->saveSettings([
                'default_payload' => 'RELEASE-MARKER',
                'review_timeout_ms' => '45000',
                'review_decision_delay_seconds' => $value,
            ]);

            self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
            self::assertSame((int) $value, $settings->getReviewDecisionDelaySeconds());
            $xpath = $this->xpath($this->request('/settings')->getContent());
            self::assertSame($value, $xpath->evaluate('string(//select[@name="review_decision_delay_seconds"]/option[@selected]/@value)'));
        }
    }

    public function testInvalidDecisionPauseDoesNotSaveAnySettings(): void
    {
        self::getContainer()->get(SettingsService::class)->save([
            'intake.default_payload' => 'ORIGINAL',
            'review.scan_timeout_ms' => '45000',
            'review.decision_delay_seconds' => '3',
        ]);
        $before = $this->rows();

        foreach (['', '-1', '2', '3.5', '3e0', '03', 'invalid'] as $value) {
            $response = $this->saveSettings([
                'default_payload' => 'CHANGED',
                'review_timeout_ms' => '60000',
                'review_decision_delay_seconds' => $value,
            ]);

            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
            $xpath = $this->xpath($response->getContent());
            self::assertSame('CHANGED', $xpath->evaluate('string(//input[@name="default_payload"]/@value)'));
            self::assertSame('60000', $xpath->evaluate('string(//input[@name="review_timeout_ms"]/@value)'));
            self::assertSame($value, $xpath->evaluate('string(//select[@name="review_decision_delay_seconds"]/option[@selected]/@value)'));
            self::assertSame(1, $xpath->query('//select[@name="review_decision_delay_seconds" and @aria-invalid="true"]')->length);
            self::assertStringContainsString('settings-review-decision-delay-error', $xpath->evaluate('string(//select[@name="review_decision_delay_seconds"]/@aria-describedby)'));
            self::assertSame($before, $this->rows());
        }

        foreach ([['3'], null] as $value) {
            $response = $this->saveSettings([
                'default_payload' => 'CHANGED',
                'review_timeout_ms' => '60000',
                'review_decision_delay_seconds' => $value,
            ]);
            self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
            self::assertSame($before, $this->rows());
        }
    }

    #[DataProvider('aboutLocales')]
    public function testAllPreferencesSaveTogetherAndRenderAfterReloadInBothLanguages(string $locale): void
    {
        self::getContainer()->set(UiTranslator::class, new UiTranslator($locale));
        foreach ([['10', 'report', 'latest'], ['25', 'state', 'basis'], ['50', 'urls', 'all'], ['100', 'report', 'none']] as [$size, $profile, $screenshots]) {
            $response = $this->saveSettings([
                'default_payload' => 'SAVED',
                'review_timeout_ms' => '60000',
                'review_decision_delay_seconds' => '5',
                'inventory_page_size' => $size,
                'export_profile' => $profile,
                'export_screenshot_mode' => $screenshots,
            ]);
            self::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
            $saved = array_column($this->rows(), 'value', 'id');
            self::assertSame([
                'export.default_profile' => $profile,
                'export.screenshot_mode' => $screenshots,
                'intake.default_payload' => 'SAVED',
                'inventory.page_size' => $size,
                'review.decision_delay_seconds' => '5',
                'review.scan_timeout_ms' => '60000',
            ], $saved);
            $xpath = $this->xpath($this->request('/settings')->getContent());
            foreach (['inventory_page_size' => $size, 'export_profile' => $profile, 'export_screenshot_mode' => $screenshots] as $field => $value) {
                self::assertSame($value, $xpath->evaluate('string(//select[@name="'.$field.'"]/option[@selected]/@value)'));
                self::assertSame(1, $xpath->query('//select[@name="'.$field.'"]/option[@selected]')->length);
            }
            self::assertSame($locale === 'de' ? 'Fälle pro Seite' : 'Cases per page', trim($xpath->evaluate('string(//label[@for="settings-inventory-page-size"])')));
            self::assertSame($locale === 'de' ? 'Bevorzugte Exportvorlage' : 'Preferred export preset', trim($xpath->evaluate('string(//label[@for="settings-export-profile"])')));
        }
    }

    public function testInvalidPreferencesRetainAllInputsAndNeverPartiallySave(): void
    {
        self::getContainer()->get(SettingsService::class)->save(SettingsService::DEFAULTS);
        $before = $this->rows();
        $valid = [
            'default_payload' => 'CHANGED',
            'review_timeout_ms' => '60000',
            'review_decision_delay_seconds' => '3',
            'inventory_page_size' => '25',
            'export_profile' => 'state',
            'export_screenshot_mode' => 'none',
        ];
        foreach ([
            'inventory_page_size' => ['', 'all', '0', '13', '025', '25.0'],
            'export_profile' => ['', 'zip', 'REPORT'],
            'export_screenshot_mode' => ['', 'assessment', 'LATEST'],
        ] as $field => $invalidValues) {
            foreach ($invalidValues as $invalid) {
                $submitted = array_replace($valid, [$field => $invalid]);
                $response = $this->saveSettings($submitted);
                self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
                $xpath = $this->xpath($response->getContent());
                foreach (['inventory_page_size', 'export_profile', 'export_screenshot_mode'] as $input) {
                    self::assertSame($submitted[$input], $xpath->evaluate('string(//select[@name="'.$input.'"]/option[@selected]/@value)'));
                }
                self::assertSame('CHANGED', $xpath->evaluate('string(//input[@name="default_payload"]/@value)'));
                self::assertSame(1, $xpath->query('//select[@name="'.$field.'" and @aria-invalid="true"]')->length);
                $describedBy = $xpath->evaluate('string(//select[@name="'.$field.'"]/@aria-describedby)');
                foreach (explode(' ', $describedBy) as $id) {
                    self::assertSame(1, $xpath->query('//*[@id="'.$id.'"]')->length);
                }
                self::assertSame($before, $this->rows());
            }
            foreach ([null, ['25']] as $invalid) {
                self::assertSame(Response::HTTP_BAD_REQUEST, $this->saveSettings(array_replace($valid, [$field => $invalid]))->getStatusCode());
                self::assertSame($before, $this->rows());
            }
        }
    }

    private function saveSettings(array $parameters): Response
    {
        $document = $this->xpath($this->request('/settings')->getContent());
        $token = $document->evaluate('string(//form[@action="/settings"]/input[@name="_token"]/@value)');

        return $this->request('/settings', 'POST', $parameters + ['_token' => $token]);
    }

    private function request(string $path, string $method = 'GET', array $parameters = []): Response
    {
        $request = Request::create($path, $method, $parameters);
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);

        return $response;
    }

    private function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        @$document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new \DOMXPath($document);
    }

    private function rows(): array
    {
        return $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM setting ORDER BY id');
    }
}
