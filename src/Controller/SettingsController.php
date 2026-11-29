<?php

namespace App\Controller;

use App\AppInfo;
use App\Service\RecheckScheduleService;
use App\Service\SettingsService;
use App\Service\ShortcutSettings;
use App\Service\StudioView;
use App\Service\SystemHealthService;
use App\Service\StudioErrorPage;
use App\Service\UiTranslator;
use App\Service\ReleaseUpdateService;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SettingsController
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly UiTranslator $i18n,
        private readonly StudioErrorPage $errorPage,
        private readonly RecheckScheduleService $recheckSchedule,
        private readonly SystemHealthService $health,
        private readonly \App\Service\FollowUpService $followUp,
        private readonly \Symfony\Component\Security\Csrf\CsrfTokenManagerInterface $csrf,
        private readonly ReleaseUpdateService $updates,
        private readonly \App\Service\CribrumStatusService $cribrumStatus,
        private readonly ShortcutSettings $shortcuts,
    ) {
    }

    #[Route(path: '/settings', name: 'studio_settings', methods: ['GET'])]
    #[Route(path: '/legacy/settings', name: 'legacy_settings', methods: ['GET'])]
    public function show(Request $request): Response
    {
        $settings = $this->settings->all();

        return $this->render(
            request: $request,
            defaultPayload: (string) ($settings['intake.default_payload'] ?? SettingsService::DEFAULTS['intake.default_payload']),
            reviewTimeout: (string) $this->settings->getReviewScanTimeoutMs(),
            reviewDecisionDelay: (string) $this->settings->getReviewDecisionDelaySeconds(),
            reviewPreloadCount: (string) $this->settings->getReviewPreloadCount(),
            inventoryPageSize: $this->settings->getInventoryPageSize(),
            inventoryBatchLimit: (string) $this->settings->getInventoryBatchLimit(),
            exportProfile: $this->settings->getExportProfile(),
            exportScreenshotMode: $this->settings->getExportScreenshotMode(),
            recheckIntervalDays: (string) $this->settings->getRecheckIntervalDays(),
            recheckErrorBackoffDays: (string) $this->settings->getRecheckErrorBackoffDays(),
            recheckFixedReviewDays: (string) $this->settings->getRecheckFixedReviewDays(),
            errors: [],
            message: $request->query->getString('message') ?: null,
        );
    }

    #[Route(path: '/settings', name: 'studio_settings_save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        $parameters = $request->request->all();
        $token = $parameters['_token'] ?? null;
        if (!is_string($token) || !$this->csrf->isTokenValid(new \Symfony\Component\Security\Csrf\CsrfToken('settings_preferences', $token))) {
            return $this->errorPage->render($request, Response::HTTP_FORBIDDEN, 'Das Formular ist abgelaufen oder ungültig. Bitte lade die Seite neu.', '/settings', 'Zurück zu Einstellungen');
        }
        $shortcutBindings = $this->shortcuts->bindings();
        $pasteSubmitEnabled = $this->settings->isPasteSubmitEnabled();
        if (array_key_exists('paste_submit_present', $parameters)) {
            if ($parameters['paste_submit_present'] !== '1' || !in_array($parameters['paste_submit'] ?? '0', ['0', '1'], true)) {
                return $this->errorPage->render($request, Response::HTTP_BAD_REQUEST, 'Ungültige Einstellungsangaben.', '/settings', 'Zurück zu Einstellungen');
            }
            $pasteSubmitEnabled = ($parameters['paste_submit'] ?? '0') === '1';
        }
        $optional = [
            'review_decision_delay_seconds' => (string) $this->settings->getReviewDecisionDelaySeconds(),
            'review_preload_count' => (string) $this->settings->getReviewPreloadCount(),
            'inventory_page_size' => $this->settings->getInventoryPageSize(),
            'inventory_batch_limit' => (string) $this->settings->getInventoryBatchLimit(),
            'export_profile' => $this->settings->getExportProfile(),
            'export_screenshot_mode' => $this->settings->getExportScreenshotMode(),
            'recheck_interval_days' => (string) $this->settings->getRecheckIntervalDays(),
            'recheck_error_backoff_days' => (string) $this->settings->getRecheckErrorBackoffDays(),
            'recheck_fixed_review_days' => (string) $this->settings->getRecheckFixedReviewDays(),
        ];
        if (!is_string($parameters['default_payload'] ?? null)
            || !is_string($parameters['review_timeout_ms'] ?? null)
        ) {
            return $this->errorPage->render($request, Response::HTTP_BAD_REQUEST, 'Ungültige Einstellungsangaben.', '/settings', 'Zurück zu Einstellungen');
        }
        foreach (array_keys($optional) as $field) {
            if (array_key_exists($field, $parameters)) {
                if (!is_string($parameters[$field])) {
                    return $this->errorPage->render($request, Response::HTTP_BAD_REQUEST, 'Ungültige Einstellungsangaben.', '/settings', 'Zurück zu Einstellungen');
                }
                $optional[$field] = trim($parameters[$field]);
            }
        }

        $defaultPayload = trim($parameters['default_payload']);
        $reviewTimeout = trim($parameters['review_timeout_ms']);
        $reviewDecisionDelay = $optional['review_decision_delay_seconds'];
        $reviewPreloadCount = $optional['review_preload_count'];
        $inventoryPageSize = $optional['inventory_page_size'];
        $inventoryBatchLimit = $optional['inventory_batch_limit'];
        $exportProfile = $optional['export_profile'];
        $exportScreenshotMode = $optional['export_screenshot_mode'];
        $recheckIntervalDays = $optional['recheck_interval_days'];
        $recheckErrorBackoffDays = $optional['recheck_error_backoff_days'];
        $recheckFixedReviewDays = $optional['recheck_fixed_review_days'];
        $errors = [];
        $paletteLimits = $this->settings->paletteSearchLimits();
        $paletteInput = $parameters['palette_search'] ?? [];
        if (!is_array($paletteInput)) {
            return $this->errorPage->render($request, Response::HTTP_BAD_REQUEST, 'Ungültige Einstellungsangaben.', '/settings', 'Zurück zu Einstellungen');
        }
        foreach (SettingsService::PALETTE_SEARCH_LIMITS as $name => $limit) {
            if (!array_key_exists($name, $paletteInput)) {
                continue;
            }
            $value = $paletteInput[$name];
            if (!is_string($value)) {
                return $this->errorPage->render($request, Response::HTTP_BAD_REQUEST, 'Ungültige Einstellungsangaben.', '/settings', 'Zurück zu Einstellungen');
            }
            $paletteLimits[$name] = trim($value);
            if (!ctype_digit($paletteLimits[$name]) || (int) $paletteLimits[$name] < $limit['min'] || (int) $paletteLimits[$name] > $limit['max']) {
                $errors['palette_search_'.$name] = $this->i18n->trans('Gib eine ganze Zahl zwischen {min} und {max} ein.', $limit);
            }
        }
        if (array_key_exists('shortcut_bindings', $parameters)) {
            try {
                $shortcutBindings = ShortcutSettings::validate($parameters['shortcut_bindings']);
            } catch (\InvalidArgumentException $error) {
                $errors['shortcut_bindings'] = $this->i18n->trans($error->getMessage());
                if (is_array($parameters['shortcut_bindings'])) {
                    foreach (ShortcutSettings::DEFAULTS as $action => $default) {
                        $value = $parameters['shortcut_bindings'][$action] ?? $default;
                        $shortcutBindings[$action] = is_string($value) ? $value : $default;
                    }
                }
            }
        }
        if ($defaultPayload === '') {
            $errors['default_payload'] = $this->i18n->trans('Das Standardkennzeichen darf nicht leer sein.');
        }
        if ($reviewTimeout === '' || !ctype_digit($reviewTimeout)) {
            $errors['review_timeout_ms'] = $this->i18n->trans('Das Zeitlimit muss eine ganze Zahl zwischen 1000 und 120000 Millisekunden sein.');
        } else {
            $timeout = (int) $reviewTimeout;
            if ($timeout < 1000 || $timeout > 120000) {
                $errors['review_timeout_ms'] = $this->i18n->trans('Das Zeitlimit muss zwischen 1000 und 120000 Millisekunden liegen.');
            }
        }
        if (!in_array($reviewDecisionDelay, ['0', '3', '5'], true)) {
            $errors['review_decision_delay_seconds'] = $this->i18n->trans('Wähle für die Entscheidungspause Aus, 3 oder 5 Sekunden.');
        }
        if (!ctype_digit($reviewPreloadCount) || (int) $reviewPreloadCount > 50) {
            $errors['review_preload_count'] = $this->i18n->trans('Die Anzahl der Vorladungen muss eine ganze Zahl zwischen 0 und 50 sein.');
        }
        if (!in_array($inventoryPageSize, SettingsService::INVENTORY_PAGE_SIZES, true)) {
            $errors['inventory_page_size'] = $this->i18n->trans('Wähle 10, 25, 50 oder 100 Fälle pro Seite.');
        }
        if (!SettingsService::isInventoryBatchLimit($inventoryBatchLimit)) {
            $errors['inventory_batch_limit'] = $this->i18n->trans('Die Sammelgrenze muss eine ganze Zahl zwischen {min} und {max} sein.', [
                'min' => SettingsService::INVENTORY_BATCH_MIN,
                'max' => SettingsService::INVENTORY_BATCH_MAX,
            ]);
        }
        if (!in_array($exportProfile, ['urls', 'state', 'report'], true)) {
            $errors['export_profile'] = $this->i18n->trans('Wähle eine verfügbare Exportvorlage.');
        }
        if (!in_array($exportScreenshotMode, ['basis', 'latest', 'all', 'none'], true)) {
            $errors['export_screenshot_mode'] = $this->i18n->trans('Wähle eine verfügbare Screenshot-Auswahl.');
        }
        if ($recheckIntervalDays === '' || !ctype_digit($recheckIntervalDays) || (int) $recheckIntervalDays < 1 || (int) $recheckIntervalDays > 90) {
            $errors['recheck_interval_days'] = $this->i18n->trans('Das Recheck-Intervall muss eine ganze Zahl zwischen 1 und 90 Tagen sein.');
        }
        if ($recheckErrorBackoffDays === '' || !ctype_digit($recheckErrorBackoffDays) || (int) $recheckErrorBackoffDays < 1 || (int) $recheckErrorBackoffDays > 30) {
            $errors['recheck_error_backoff_days'] = $this->i18n->trans('Der Fehler-Backoff muss eine ganze Zahl zwischen 1 und 30 Tagen sein.');
        }
        if (!ctype_digit($recheckFixedReviewDays) || (int) $recheckFixedReviewDays < 1 || (int) $recheckFixedReviewDays > 90) {
            $errors['recheck_fixed_review_days'] = $this->i18n->trans('Die Prüffrist muss eine ganze Zahl zwischen 1 und 90 Tagen sein.');
        }

        if ($errors !== []) {
            return $this->render(
                request: $request,
                defaultPayload: $defaultPayload,
                reviewTimeout: $reviewTimeout,
                reviewDecisionDelay: $reviewDecisionDelay,
                reviewPreloadCount: $reviewPreloadCount,
                inventoryPageSize: $inventoryPageSize,
                inventoryBatchLimit: $inventoryBatchLimit,
                exportProfile: $exportProfile,
                exportScreenshotMode: $exportScreenshotMode,
                recheckIntervalDays: $recheckIntervalDays,
                recheckErrorBackoffDays: $recheckErrorBackoffDays,
                recheckFixedReviewDays: $recheckFixedReviewDays,
                errors: $errors,
                message: null,
                status: Response::HTTP_UNPROCESSABLE_ENTITY,
                shortcutBindings: $shortcutBindings,
                pasteSubmitEnabled: $pasteSubmitEnabled,
                paletteLimits: $paletteLimits,
            );
        }

        $previousIntervalDays = $this->settings->getRecheckIntervalDays();
        $values = [
            'intake.default_payload' => $defaultPayload,
            'review.scan_timeout_ms' => (string) (int) $reviewTimeout,
        ];
        if (array_key_exists('shortcut_bindings', $parameters)) {
            $values['ui.shortcuts'] = json_encode($shortcutBindings, JSON_THROW_ON_ERROR);
        }
        if (array_key_exists('paste_submit_present', $parameters)) {
            $values['intake.paste_submit'] = $pasteSubmitEnabled ? '1' : '0';
        }
        foreach ([
            'review_decision_delay_seconds' => 'review.decision_delay_seconds',
            'review_preload_count' => 'review.preload_count',
            'inventory_page_size' => 'inventory.page_size',
            'inventory_batch_limit' => 'inventory.batch_limit',
            'export_profile' => 'export.default_profile',
            'export_screenshot_mode' => 'export.screenshot_mode',
            'recheck_interval_days' => 'recheck.interval_days',
            'recheck_error_backoff_days' => 'recheck.error_backoff_days',
            'recheck_fixed_review_days' => 'recheck.fixed_review_days',
        ] as $field => $key) {
            if (array_key_exists($field, $parameters)) {
                $values[$key] = $optional[$field];
            }
        }
        foreach (array_intersect_key($paletteLimits, $paletteInput) as $name => $value) {
            $values['palette.search_'.$name] = (string) (int) $value;
        }
        $this->settings->save($values);
        $newIntervalDays = $this->settings->getRecheckIntervalDays();
        $this->recheckSchedule->applyIntervalChange($previousIntervalDays, $newIntervalDays, new \DateTimeImmutable());

        return new RedirectResponse('/settings?message='.rawurlencode($this->i18n->trans('Einstellungen gespeichert.')));
    }

    #[Route(path: '/about', name: 'studio_about', methods: ['GET'])]
    public function about(Request $request): Response
    {
        return $this->renderUtility($request, 'about');
    }

    #[Route(path: '/about/check-update', name: 'studio_release_check', methods: ['POST'])]
    public function checkUpdate(Request $request): Response
    {
        $token = $request->request->all()['_token'] ?? null;
        if (!is_string($token) || !$this->csrf->isTokenValid(new \Symfony\Component\Security\Csrf\CsrfToken('release_check', $token))) {
            return $this->errorPage->render($request, Response::HTTP_FORBIDDEN, 'Das Formular ist abgelaufen oder ungültig. Bitte lade die Seite neu.', '/about', 'Zurück zu Über');
        }
        $this->updates->check(force: true);

        return $request->query->getString('fragment') === '1'
            ? $this->renderUtility($request, 'about')
            : new RedirectResponse('/about');
    }

    #[Route(path: '/status', name: 'studio_status', methods: ['GET'])]
    public function status(Request $request): Response
    {
        return $this->renderUtility($request, 'status');
    }

    private function renderUtility(Request $request, string $utility): Response
    {
        $utilityTitle = $utility === 'about'
            ? $this->i18n->trans('Über {name}', ['name' => AppInfo::NAME])
            : $this->i18n->trans('Status & Gesundheit');
        $utilityTemplate = dirname(__DIR__, 2).'/templates/studio/'.$utility.'-content.php';
        $app = [
            'name' => AppInfo::NAME,
            'version' => AppInfo::VERSION,
            'releaseName' => AppInfo::RELEASE_NAME,
            'author' => AppInfo::AUTHOR,
            'homepage' => AppInfo::HOMEPAGE,
            'flickrUrl' => AppInfo::FLICKR_URL,
            'donationUrl' => AppInfo::DONATION_URL,
            'profile' => AppInfo::OPENBUGBOUNTY_PROFILE,
            'profileUrl' => AppInfo::OPENBUGBOUNTY_URL,
            'repository' => AppInfo::REPOSITORY,
            'license' => AppInfo::LICENSE,
        ];
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $locale = $this->i18n->locale();
        $languageReturnPath = $request->getRequestUri();
        $t = fn (string $key, array $parameters = []): string => $this->i18n->trans($key, $parameters);
        $formatTime = fn (?\DateTimeInterface $at, bool $withSeconds = false): string => $this->i18n->formatDateTime($at, $withSeconds);
        $formatNumber = fn (int|float $value, int $decimals = 0): string => $this->i18n->formatNumber($value, $decimals);
        $i18nJson = $this->i18n->browserCatalogJson();
        if ($utility === 'status') {
            $cribrum = $this->cribrumStatus->snapshot();
            $health = $this->health->snapshot();
            $utilityWarning = $health['recheck']['state'] !== 'ok' || $health['screenshot']['state'] !== 'ok'
                || $health['interactive']['state'] !== 'ok' || $health['pendingMigrations'] !== 0;
            foreach ([...$health['recheck']['workers'], ...$health['screenshot']['workers'], ...$health['backgroundWorkers']] as $worker) {
                $utilityWarning = $utilityWarning || $worker['state'] !== 'ok' || $worker['codeState'] === 'outdated';
            }
        } else {
            $releaseUpdate = $this->updates->snapshot();
            $updateCsrfToken = $this->csrf->getToken('release_check')->getValue();
        }

        $template = $request->query->getString('fragment') === '1' ? $utility.'-content' : 'utility';
        return StudioView::response($template, get_defined_vars());
    }

    /** @param array<string, string> $errors */
    private function render(
        Request $request,
        string $defaultPayload,
        string $reviewTimeout,
        string $reviewDecisionDelay,
        string $reviewPreloadCount,
        string $inventoryPageSize,
        string $inventoryBatchLimit,
        string $exportProfile,
        string $exportScreenshotMode,
        string $recheckIntervalDays,
        string $recheckErrorBackoffDays,
        string $recheckFixedReviewDays,
        array $errors,
        ?string $message,
        int $status = Response::HTTP_OK,
        ?array $shortcutBindings = null,
        ?bool $pasteSubmitEnabled = null,
        ?array $paletteLimits = null,
    ): Response {
        $shortcutBindings ??= $this->shortcuts->bindings();
        $pasteSubmitEnabled ??= $this->settings->isPasteSubmitEnabled();
        $paletteLimits ??= $this->settings->paletteSearchLimits();
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $locale = $this->i18n->locale();
        $languageReturnPath = $request->getRequestUri();
        $t = fn (string $key, array $parameters = []): string => $this->i18n->trans($key, $parameters);
        $formatTime = fn (?\DateTimeInterface $at, bool $withSeconds = false): string => $this->i18n->formatDateTime($at, $withSeconds);
        $formatNumber = fn (int|float $value, int $decimals = 0): string => $this->i18n->formatNumber($value, $decimals);
        $i18nJson = $this->i18n->browserCatalogJson();
        $cribrum = $this->cribrumStatus->snapshot();
        $restrictions = $this->followUp->restrictions();
        $csrfField = fn (string $tokenId): string => '<input type="hidden" name="_token" value="'.$escape($this->csrf->getToken($tokenId)->getValue()).'">';
        $query = $request->query->all();
        $restrictionError = is_string($query['error'] ?? null) ? $query['error'] : null;

        return StudioView::response('settings', get_defined_vars(), $status);
    }
}
