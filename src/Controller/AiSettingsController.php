<?php

declare(strict_types=1);
namespace App\Controller;

use App\Service\EmailDraftClientInterface;
use App\Service\EmailPreparationException;
use App\Service\EmailWritingProfileService;
use App\Service\EmailWritingProfileImport;
use App\Service\ReportWritingStyle;
use App\Service\SettingsService;
use App\Service\StudioView;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use App\Service\UiTranslator;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

final class AiSettingsController
{
    private const IMPORT_PREVIEW = 'ai.writing_profile_import_preview';
    private const IMPORT_PREVIEW_TTL = 1800;

    public function __construct(private readonly EmailWritingProfileService $writingProfiles, private readonly EmailDraftClientInterface $client,
        private readonly CsrfTokenManagerInterface $csrf, private readonly UiTranslator $i18n,
        private readonly EmailWritingProfileImport $imports, private readonly SettingsService $settings,
        private readonly ReportWritingStyle $writingStyles, private readonly \App\Service\GmailFollowUpService $gmailFollowUps,
        private readonly ?\App\Service\HunterContactProvider $hunter = null) {}

    #[Route('/settings/ai', name: 'studio_ai_settings', methods: ['GET'])]
    public function show(Request $request): Response
    {
        // Previews only render in response to a POST. The cancel link returns here.
        if ($request->hasSession()) $request->getSession()->remove(self::IMPORT_PREVIEW);
        $id = $request->query->all()['profile'] ?? null;
        if ($id !== null && !is_string($id)) return $this->render($request, null, [], ['form' => $this->message('profile_invalid', 'Choose a writing profile.')], null, 400);
        if ($request->query->get('new') === '1') $id = '';
        $messages = ['imported' => $this->i18n->trans('Schreibprofil importiert.'),
            'import_reused' => $this->i18n->trans('Vorhandenes Schreibprofil erkannt. Die gespeicherte Version bleibt erhalten.'),
            'limits_saved' => $this->i18n->trans('Grenzen für Schreibprofile gespeichert.'),
            'saved' => $this->copy('Schreibprofil gespeichert.', 'Writing profile saved.'), 'archived' => $this->copy('Schreibprofil archiviert. Seine Versionen bleiben erhalten.', 'Writing profile archived. Its revisions are retained.'),
            'restored' => $this->i18n->trans('ai.profile.restored'),
            'default' => $this->copy('Standardprofil gespeichert. Bereits geöffnete Entwürfe behalten ihr gewähltes Profil.', 'Default profile saved. Existing drafts keep their selected profile.')];
        $code = $request->query->all()['message'] ?? '';
        return $this->render($request, $id, [], [], is_string($code) ? ($messages[$code] ?? null) : null);
    }

    #[Route('/settings/ai/export', name: 'studio_ai_settings_export', methods: ['GET'])]
    public function export(Request $request): Response
    {
        try {
            $json = $this->imports->export($request->query->getString('profile'));
            return new Response($json, 200, ['Content-Type' => 'application/json; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="writing-profile.json"', 'Cache-Control' => 'no-store']);
        } catch (EmailPreparationException) {
            return new Response($this->i18n->trans('Das gewählte Schreibprofil ist nicht verfügbar.'), 404, ['Cache-Control' => 'no-store']);
        }
    }

    #[Route('/settings/ai', name: 'studio_ai_settings_save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        $input = $request->request->all();
        $id = is_string($input['profileId'] ?? null) ? $input['profileId'] : '';
        $action = $input['action'] ?? null;
        $values = in_array($action, ['create', 'update'], true) ? $this->formValues($input) : [];
        $isImport = in_array($action, ['import_preview', 'import_seed', 'import_confirm', 'import_cancel'], true);
        $pasted = is_string($input['import_json'] ?? null) ? $input['import_json'] : '';
        try {
            if (strlen($request->getContent()) > 524288) throw new EmailPreparationException('profile_limit', 'The submitted writing profile is too large.', 413);
            if (!is_string($input['_token'] ?? null) || !$this->csrf->isTokenValid(new CsrfToken('ai_settings', $input['_token']))) throw new EmailPreparationException('invalid_csrf', 'Invalid form. Reload the page before saving.', 403);
            if ($action === 'import_cancel') {
                $request->getSession()->remove(self::IMPORT_PREVIEW);
                return new RedirectResponse('/settings/ai', 303, ['Cache-Control' => 'no-store']);
            }
            if (in_array($action, ['create', 'update'], true)) {
                $profile = $this->writingProfiles->save($input);
                return $this->redirect($profile['id'], 'saved');
            }
            if ($isImport) return $this->handleImport($request, $action, $input, $pasted);
            if ($action === 'writing_limits') return $this->saveLimits($request, $input, $id);
            if ($action === 'archive') {
                if (($input['confirmArchive'] ?? null) !== '1') {
                    throw new EmailPreparationException('profile_archive_confirmation', 'Confirm that you want to archive the writing profile.', 422);
                }
                $this->writingProfiles->archive($id, $this->revision($input['revision'] ?? null));
                return $this->redirect($id, 'archived');
            }
            if ($action === 'unarchive') {
                $this->writingProfiles->unarchive($id, $this->revision($input['revision'] ?? null));
                return $this->redirect($id, 'restored');
            }
            if ($action === 'adopt_legacy_default') {
                $adopted = $this->writingProfiles->adoptLegacyDefault(EmailWritingProfileService::legacyOwner($request));
                $finding = $input['returnFinding'] ?? null;
                if (is_string($finding) && Uuid::isValid($finding)) {
                    return new RedirectResponse('/findings/'.Uuid::fromString($finding)->toRfc4122().'/prepare-email', 303);
                }
                return $adopted ? new RedirectResponse('/settings/ai?message=default', 303) : new RedirectResponse('/settings/ai', 303);
            }
            if ($action === 'default') {
                $this->writingProfiles->setDefault($id, $this->revision($input['revision'] ?? null), $this->revision($input['defaultRevision'] ?? null));
                return $this->redirect($id, 'default');
            }
            throw new EmailPreparationException('profile_invalid', 'Choose a writing profile action.', 400);
        } catch (EmailPreparationException $error) {
            if ($isImport) {
                $json = in_array($action, ['import_preview', 'import_seed'], true) && strlen($pasted) <= EmailWritingProfileImport::MAX_BYTES ? $pasted : '';
                return $this->render($request, '', [], ['import' => $this->importMessage($error)], null, $error->httpStatus, ['json' => $json]);
            }
            $field = match ($error->errorCode) { 'profile_name' => 'name', 'profile_examples' => 'examples', 'profile_blocks' => 'blocks', default => 'form' };
            return $this->render($request, $id, $values, [$field => $this->message($error->errorCode, $error->getMessage())], null, $error->httpStatus);
        }
    }

    private function saveLimits(Request $request, array $input, string $id): Response
    {
        $errors = $values = [];
        foreach ($this->writingProfiles->limits() as $key => $limit) {
            $raw = $input['limits'][$key] ?? null;
            $value = SettingsService::parseWritingLimit($key, $raw);
            if ($value === null) {
                $errors[$key] = $this->i18n->trans('Gib eine ganze Zahl zwischen {min} und {max} ein.', $limit);
            }
            $values[$key] = is_string($raw) ? $raw : '';
        }
        if ($errors) return $this->render($request, $id, errors: $errors, status: 422, limitValues: $values);
        $this->settings->save($values);
        return $this->redirect($id, 'limits_saved');
    }

    private function handleImport(Request $request, string $action, array $input, string $pasted): Response
    {
        if (!$this->writingProfiles->available()) {
            throw new EmailPreparationException('profile_migration_required', 'Apply the writing profile migration first.', 503);
        }

        $session = $request->getSession();
        if ($action !== 'import_confirm') {
            $session->remove(self::IMPORT_PREVIEW);
            $file = $request->files->get('import_file');
            if ($file !== null && trim($pasted) !== '') {
                throw new EmailPreparationException('profile_import_source', 'Choose a file or paste JSON.');
            }
            $json = $action === 'import_seed'
                ? $this->imports->genericProfile()
                : ($file === null ? $pasted : $this->readImportFile($file));
            $preview = $this->imports->preview($json);
            $hash = hash('sha256', $json);
            if (count($preview) !== 1 || !$preview[0]['reused']) {
                $session->set(self::IMPORT_PREVIEW, ['hash' => $hash, 'json' => $json, 'created_at' => time()]);
            }

            return $this->render($request, '', import: ['preview' => $preview, 'hash' => $hash]);
        }

        $preview = $session->get(self::IMPORT_PREVIEW);
        $createdAt = $preview['created_at'] ?? null;
        $now = time();
        if (!is_int($createdAt) || $createdAt > $now || $createdAt <= $now - self::IMPORT_PREVIEW_TTL
            || !is_string($preview['hash'] ?? null) || !is_string($preview['json'] ?? null)) {
            $session->remove(self::IMPORT_PREVIEW);
            $preview = null;
        }
        $hash = $input['preview_hash'] ?? null;
        if ($preview === null || !is_string($hash) || !hash_equals($preview['hash'], $hash)) {
            throw new EmailPreparationException('profile_import_preview', 'Preview this bundle again before importing it.', 409);
        }

        $profiles = $this->imports->import($preview['json']);
        $session->remove(self::IMPORT_PREVIEW);

        return $this->redirect($profiles[0]['id'], in_array(false, array_column($profiles, 'reused'), true) ? 'imported' : 'import_reused');
    }

    private function readImportFile(mixed $file): string
    {
        if ($file instanceof UploadedFile && $file->isValid()) {
            $json = file_get_contents($file->getPathname(), length: EmailWritingProfileImport::MAX_BYTES + 1);
            if (is_string($json)) return $json;
        }

        throw new EmailPreparationException('profile_import_file', 'Choose a readable JSON file.');
    }

    private function importMessage(EmailPreparationException $error): string
    {
        $key = match ($error->errorCode) {
            'profile_import_json' => 'Erwartet wird ein JSON-Schreibprofil oder eine Liste von Schreibprofilen.',
            'profile_import_size' => 'Die JSON-Datei darf höchstens 192 KiB groß sein.',
            'profile_import_source' => 'Wähle eine Datei oder füge JSON ein.',
            'profile_import_file' => 'Wähle eine lesbare JSON-Datei.',
            'profile_import_preview' => 'Prüfe die Vorschau erneut, bevor du das Profil importierst.',
            'invalid_csrf' => 'Das Formular ist abgelaufen oder ungültig. Lade die Seite neu.',
            'profile_migration_required' => 'Führe zuerst die Datenbankmigration für Schreibprofile aus.',
            'profile_name' => 'Gib dem Schreibprofil einen Namen.',
            'profile_examples' => 'Verwende höchstens {count} Beispiele, jeweils mit Name und Mailtext.',
            'profile_blocks' => 'Prüfe die Namen, Positionen und Längen der Bausteine.',
            'profile_mode' => 'Prüfe Schreibmodus und Kontexteinstellung.',
            'profile_limit' => 'Das Größenlimit ist erreicht. Erlaubt sind 50 aktive Profile und höchstens 128 KiB pro Profil.',
            default => 'Prüfe Feldlängen und Textformat des Schreibprofils.',
        };

        return $this->i18n->trans($key, ['count' => $this->writingProfiles->limits()['writing.example_count']['value']]);
    }

    private function render(Request $request, ?string $id, array $values = [], array $errors = [], ?string $message = null, int $status = 200, array $import = [], array $limitValues = []): Response
    {
        $locale = $this->i18n->locale();
        $t = fn (string $key, array $parameters = []): string => $this->i18n->trans($key, $parameters);
        $languageReturnPath = $request->getRequestUri();
        $csrfToken = $this->csrf->getToken('ai_settings')->getValue();
        $canAdoptLegacyDefault = $this->writingProfiles->canAdoptLegacyDefault(EmailWritingProfileService::legacyOwner($request));
        $available = $this->writingProfiles->available();
        $profiles = $this->writingProfiles->summaries(true);
        $selection = $this->writingProfiles->defaultSelection();
        $defaultProfileId = $selection['id']; $defaultRevision = $selection['revision'];
        $selectedProfile = null;
        $id ??= $defaultProfileId;
        if ($id !== '') {
            try { $selectedProfile = $this->writingProfiles->get($id, true); }
            catch (EmailPreparationException $error) { $errors['form'] ??= $this->message($error->errorCode, $error->getMessage()); $status = $status === 200 ? 404 : $status; }
        }
        $profileHistory = $selectedProfile === null ? [] : $this->writingProfiles->history($selectedProfile['id']);
        $gmailFeedback = $selectedProfile === null ? [] : $this->gmailFollowUps->profileFeedback($selectedProfile['id']);
        $formValues = $values ?: ['profileId' => $selectedProfile['id'] ?? '', 'revision' => $selectedProfile['revision'] ?? '', 'name' => $selectedProfile['name'] ?? '',
            'instructions' => $selectedProfile['instructions'] ?? '', 'example_names' => array_column($selectedProfile['examples'] ?? [], 'name'), 'example_texts' => array_column($selectedProfile['examples'] ?? [], 'text')];
        $formValues += array_intersect_key($selectedProfile ?? [], array_flip(['mode', 'compactContext', 'blocks']));
        $limits = $this->writingProfiles->limits();
        $tokenEstimates = [];
        if ($selectedProfile && !$selectedProfile['builtin']) {
            foreach ([EmailWritingProfileService::WITH_EXAMPLES, EmailWritingProfileService::STRUCTURE_ONLY] as $mode) {
                $tokenEstimates[$mode] = ReportWritingStyle::estimateTokens($this->writingStyles->profileMaterial($selectedProfile, $mode));
            }
        }
        $retainedEdit = $values !== [] && $errors !== [];
        $connection = ['configured' => $this->client->configured(), 'model' => $this->client->model(), 'reasoning' => $this->client->reasoning(), 'hunterConfigured' => $this->hunter?->configured() ?? false];
        $hunterConnection = ['configured' => $this->hunter?->configured() ?? false];
        return StudioView::response('ai-settings', get_defined_vars(), $status);
    }

    private function redirect(string $id, string $message): RedirectResponse { return new RedirectResponse('/settings/ai?'.http_build_query(['profile' => $id, 'message' => $message], '', '&', PHP_QUERY_RFC3986), 303, ['Cache-Control' => 'no-store']); }
    private function revision(mixed $value): int
    {
        if ((is_int($value) && $value > 0) || (is_string($value) && preg_match('/^[1-9][0-9]{0,8}$/D', $value))) return (int)$value;
        throw new EmailPreparationException('profile_stale', 'The profile revision is missing. Reload before saving.', 409);
    }
    private function formValues(array $input): array
    {
        $values = [];
        foreach (['profileId', 'revision', 'name', 'instructions'] as $field) $values[$field] = is_string($input[$field] ?? null) ? $input[$field] : '';
        foreach (['example_names', 'example_texts'] as $field) $values[$field] = is_array($input[$field] ?? null) ? array_values(array_filter($input[$field], 'is_string')) : [];
        if (is_string($input['mode'] ?? null)) $values['mode'] = $input['mode'];
        if (is_string($input['compactContext'] ?? null)) $values['compactContext'] = $input['compactContext'] === '1';
        if (is_array($input['blocks'] ?? null)) {
            $values['blocks'] = [];
            foreach (array_slice($input['blocks'], 0, EmailWritingProfileService::MAX_BLOCKS) as $block) {
                if (is_array($block)) $values['blocks'][] = array_filter($block, 'is_string');
            }
        }
        return $values;
    }
    private function copy(string $de, string $en): string { return $this->i18n->locale() === 'de' ? $de : $en; }
    private function message(string $code, string $fallback): string
    {
        if ($code === 'profile_archive_confirmation') return $this->i18n->trans('ai.profile.confirm_archive_error');
        if ($code === 'profile_restore_limit') return $this->i18n->trans('ai.profile.restore_limit');
        if (in_array($code, ['profile_examples', 'profile_mode', 'profile_blocks'], true)) {
            return $this->importMessage(new EmailPreparationException($code, $fallback));
        }
        if ($this->i18n->locale() !== 'de') return $fallback;
        return match ($code) {
            'invalid_csrf' => 'Das Formular ist abgelaufen oder ungültig. Lade die Seite vor dem Speichern neu.',
            'profile_name' => 'Gib dem Schreibprofil einen Namen.',
            'profile_read_only' => 'Das mitgelieferte Profil ist schreibgeschützt. Lege ein eigenes Profil an.',
            'profile_stale' => 'Das Profil oder die Standardauswahl wurde inzwischen geändert. Lade den aktuellen Stand vor dem Speichern neu; deine Eingaben bleiben hier erhalten.',
            'profile_missing' => 'Das gewählte Schreibprofil ist nicht verfügbar. Wähle ein vorhandenes Profil.',
            'profile_is_default' => 'Wähle vor dem Archivieren zuerst ein anderes Standardprofil.',
            'profile_migration_required' => 'Führe zuerst die Datenbankmigration für Schreibprofile aus.',
            'profile_limit' => 'Das Größenlimit ist erreicht. Erlaubt sind 50 aktive Profile und höchstens 128 KiB pro Profil.',
            default => 'Prüfe Feldlängen und Textformat des Schreibprofils.',
        };
    }
}
