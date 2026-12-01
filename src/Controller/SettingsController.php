<?php

namespace App\Controller;

use App\AppInfo;
use App\Service\RecheckScheduleService;
use App\Service\SettingsForm;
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
        private readonly SettingsForm $form,
        private readonly \App\Service\SetupChecklist $checklist,
        private readonly UiTranslator $i18n,
        private readonly StudioErrorPage $errorPage,
        private readonly RecheckScheduleService $recheckSchedule,
        private readonly SystemHealthService $health,
        private readonly \App\Service\FollowUpService $followUp,
        private readonly \Symfony\Component\Security\Csrf\CsrfTokenManagerInterface $csrf,
        private readonly ReleaseUpdateService $updates,
        private readonly \App\Service\CribrumStatusService $cribrumStatus,
        private readonly ShortcutSettings $shortcuts,
        private readonly \App\Service\GmailReceiptSync $gmailSync,
    ) {
    }

    #[Route(path: '/settings', name: 'studio_settings', methods: ['GET'])]
    #[Route(path: '/legacy/settings', name: 'legacy_settings', methods: ['GET'])]
    public function show(Request $request): Response
    {
        return $this->render($request, $this->form->fields(), message: $request->query->getString('message') ?: null);
    }

    #[Route(path: '/settings', name: 'studio_settings_save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        $parameters = $request->request->all();
        $token = $parameters['_token'] ?? null;
        if (!is_string($token) || !$this->csrf->isTokenValid(new \Symfony\Component\Security\Csrf\CsrfToken('settings_preferences', $token))) {
            return $this->errorPage->render($request, Response::HTTP_FORBIDDEN, 'Das Formular ist abgelaufen oder ungültig. Bitte lade die Seite neu.', '/settings', 'Zurück zu Einstellungen');
        }

        $fields = $this->form->fields();
        try {
            [$submitted, $values, $errors] = $this->form->validate($fields, $parameters, $this->i18n);
        } catch (\InvalidArgumentException) {
            return $this->errorPage->render($request, Response::HTTP_BAD_REQUEST, 'Ungültige Einstellungsangaben.', '/settings', 'Zurück zu Einstellungen');
        }

        $savedShortcuts = $shortcutBindings = $this->shortcuts->bindings();
        $shortcutErrorActions = [];
        if (array_key_exists('shortcut_bindings', $parameters)) {
            try {
                $shortcutBindings = ShortcutSettings::validate($parameters['shortcut_bindings'], $shortcutErrorActions);
                $values['ui.shortcuts'] = json_encode($shortcutBindings, JSON_THROW_ON_ERROR);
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
        if ($errors !== []) {
            return $this->render($request, $fields, $submitted, $errors, shortcutBindings: $shortcutBindings, savedShortcuts: $savedShortcuts, shortcutErrorActions: $shortcutErrorActions);
        }

        $previousIntervalDays = $this->settings->getRecheckIntervalDays();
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
            $gmail = $this->gmailSync->status();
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

    private function render(
        Request $request,
        array $fields,
        array $submitted = [],
        array $errors = [],
        ?string $message = null,
        ?array $shortcutBindings = null,
        ?array $savedShortcuts = null,
        array $shortcutErrorActions = [],
    ): Response {
        $savedShortcuts ??= $this->shortcuts->bindings();
        $shortcutBindings ??= $savedShortcuts;
        $invalidShortcuts = $this->shortcuts->invalidBindings();
        $setup = $this->checklist->steps();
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

        return StudioView::response('settings', get_defined_vars(), $errors === [] ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
