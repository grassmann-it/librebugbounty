<?php

declare(strict_types=1);
namespace App\Controller;

use App\Entity\Finding;
use App\Repository\FindingRepository;
use App\Service\CaseEmailQueue;
use App\Service\DisclosureStageOverview;
use App\Service\EmailPreparationException;
use App\Service\EmailPreparationService;
use App\Service\EmailWritingProfileService;
use App\Service\GmailDraftService;
use App\Service\ReportRoundBillingIssue;
use App\Service\ReportRoundCatalog;
use App\Service\ReportWritingStyle;
use App\Service\StudioView;
use App\Service\UiTranslator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

final class EmailPreparationController
{
    public function __construct(private readonly FindingRepository $findings, private readonly EmailPreparationService $emails,
        private readonly CsrfTokenManagerInterface $csrf, private readonly UiTranslator $i18n, private readonly GmailDraftService $gmail,
        private readonly CaseEmailQueue $queue, private readonly ?ReportWritingStyle $writingStyles = null,
        private readonly ?EmailWritingProfileService $writingProfiles = null) {}

    #[Route('/findings/{id}/prepare-email', name: 'finding_prepare_email', methods: ['GET'])]
    public function page(string $id, Request $request): Response
    {
        $finding = Uuid::isValid($id) ? $this->findings->find($id) : null;
        if (!$finding instanceof Finding) return new Response($this->i18n->trans('Fall nicht gefunden.'), 404, ['Cache-Control' => 'no-store']);
        return $this->renderPage($finding, $request);
    }

    private function renderPage(Finding $finding, Request $request, ?string $queueError = null, int $status = 200, ?array $queueBillingError = null): Response
    {
        $id = $finding->getId();
        $locale = $this->i18n->locale();
        $t = fn (string $key, array $parameters = []): string => $this->i18n->trans($key, $parameters);
        $languageReturnPath = $request->getRequestUri();
        $csrfToken = $this->csrf->getToken('email_prepare_'.$id)->getValue();
        $initialState = $this->emails->initialState($finding, $locale);
        $initialState['gmail'] = $this->gmail->state($finding);
        if ($initialState['error'] !== null) $initialState['error'] = $this->publicMessage($initialState['code'] ?? '', $initialState['error']);
        $query = $request->query->all();
        $workflowReturn = DisclosureStageOverview::returnPath($query['return'] ?? null);
        $language = $request->isMethod('POST') ? ($request->request->all()['language'] ?? null) : ($query['queueLang'] ?? null);
        $language = in_array($language, ['de', 'en'], true) ? $language : $locale;
        try {
            $initialState['emailQueue'] = $this->queue->state($finding, $language);
            if (isset($initialState['emailQueue']['errorCode'])) {
                $queueError ??= $this->publicMessage('queue_unavailable', 'The model configuration could not be read. Check the connection settings.');
            }
            if (isset($query['round']) || isset($query['job'])) {
                if (!is_string($query['round'] ?? null) || !is_string($query['job'] ?? null) || (isset($query['contactBasis']) && !is_string($query['contactBasis']))) {
                    throw new EmailPreparationException('queue_draft_unavailable', 'Choose a finished email draft in this case.', 400);
                }
                $initialState['emailQueue']['draft'] = $this->queue->draft($finding, $query['round'], $query['job'], $query['contactBasis'] ?? null);
            }
        } catch (EmailPreparationException $error) {
            $queueError ??= $this->publicMessage($error->errorCode, $error->getMessage());
        } catch (\Throwable) {
            $queueError ??= $this->publicMessage('queue_unavailable', 'The email queue is unavailable. Check the connection settings and the case.');
        }
        if ($queueError !== null) $initialState['emailQueue']['error'] = $queueError;
        $styleChoices = $this->writingStyles?->choices() ?? [];
        $legacyDefaultToken = $this->writingProfiles?->canAdoptLegacyDefault(EmailWritingProfileService::legacyOwner($request))
            ? $this->csrf->getToken('ai_settings')->getValue() : null;
        return StudioView::response('prepare-email', get_defined_vars(), $status);
    }

    #[Route('/findings/{id}/prepare-email/queue', name: 'finding_prepare_email_queue', methods: ['POST'])]
    public function queue(string $id, Request $request): Response
    {
        $input = $request->request->all();
        if (strlen($request->getContent()) > 8192 || !is_string($input['_token'] ?? null)
            || !$this->csrf->isTokenValid(new CsrfToken('email_prepare_'.$id, $input['_token']))) {
            return new Response($this->publicMessage('invalid_csrf', 'Invalid form. Reload the case.'), 403, ['Cache-Control' => 'no-store']);
        }
        $finding = Uuid::isValid($id) ? $this->findings->find($id) : null;
        if (!$finding instanceof Finding) return new Response($this->i18n->trans('Fall nicht gefunden.'), 404, ['Cache-Control' => 'no-store']);
        foreach (['round', 'language', 'basis', 'profile', 'catalog'] as $field) {
            if (!is_string($input[$field] ?? null)) return $this->renderPage($finding, $request, $this->publicMessage('invalid_input', 'Invalid request. Reload the case.'), 400);
        }
        try {
            $style = $this->writingStyles?->grant($request->request->getString('writingStyle'));
            $this->queue->enqueue($finding, $input['round'], $input['language'], $input['basis'], $input['profile'], ($input['live'] ?? '') === '1', $input['catalog'], writingStyle: $style);
        } catch (ReportRoundBillingIssue $error) {
            return $this->renderPage($finding, $request, status: 409, queueBillingError: $error->notice());
        } catch (EmailPreparationException $error) {
            return $this->renderPage($finding, $request, $this->publicMessage($error->errorCode, $error->getMessage()), 409);
        } catch (\DomainException $error) {
            return $this->renderPage($finding, $request, $this->publicMessage('queue_changed', $error->getMessage()), 409);
        }
        $workflowReturn = DisclosureStageOverview::returnPath($request->query->all()['return'] ?? null);
        $query = http_build_query(['queueLang' => $input['language'], 'return' => $workflowReturn], '', '&', PHP_QUERY_RFC3986);
        return new RedirectResponse('/findings/'.$id.'/prepare-email?'.$query.'#email-queue', 303, ['Cache-Control' => 'no-store']);
    }

    #[Route('/findings/{id}/prepare-email/preview', name: 'finding_prepare_email_preview', methods: ['POST'])]
    public function preview(string $id, Request $request): Response { return $this->action($id, $request, false); }

    #[Route('/findings/{id}/prepare-email/generate', name: 'finding_prepare_email_generate', methods: ['POST'])]
    public function generate(string $id, Request $request): Response { return $this->action($id, $request, true); }

    private function action(string $id, Request $request, bool $generate): JsonResponse
    {
        try {
            if (strlen($request->getContent()) > 8192 || $request->getContentTypeFormat() !== 'json') throw new EmailPreparationException('invalid_input', 'Invalid request. Reload the page.', 400);
            try { $input = json_decode($request->getContent(), true, 8, JSON_THROW_ON_ERROR); }
            catch (\JsonException) { throw new EmailPreparationException('invalid_input', 'Invalid request. Reload the page.', 400); }
            if (!is_array($input) || array_is_list($input) || array_diff(array_keys($input), ['_token', 'language', 'fingerprint', 'profileId'])
                || !is_string($input['_token'] ?? null) || !is_string($input['language'] ?? null)
                || (array_key_exists('profileId', $input) && !is_string($input['profileId']))
                || ($generate && !is_string($input['fingerprint'] ?? null))) throw new EmailPreparationException('invalid_input', 'Invalid request. Reload the page.', 400);
            if (!$this->csrf->isTokenValid(new CsrfToken('email_prepare_'.$id, $input['_token']))) throw new EmailPreparationException('invalid_csrf', 'Invalid form. Reload the page.', 403);
            $finding = Uuid::isValid($id) ? $this->findings->find($id) : null;
            if (!$finding instanceof Finding) throw new EmailPreparationException('not_found', 'Case not found.', 404);
            // Release PHP's session lock before the provider call, keeping Review usable in another tab.
            if ($request->hasSession() && $request->getSession()->isStarted()) $request->getSession()->save();
            $profileId = $input['profileId'] ?? EmailWritingProfileService::BUILTIN;
            if ($generate) {
                $result = $this->emails->generate($finding, $input['language'], $input['fingerprint'], $profileId);
            } else {
                $result = $this->emails->preview($finding, $input['language'], $profileId);
                $requestData = json_decode($result['request']['input'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
                if (isset($requestData['writing_style'])) {
                    unset($requestData['writing_style']);
                    $result['request']['input'][1]['content'] = ReportRoundCatalog::json($requestData);
                }
            }
            return $this->json(['ok' => true] + $result);
        } catch (EmailPreparationException $error) {
            return $this->json(['ok' => false, 'error' => $this->publicMessage($error->errorCode, $error->getMessage()), 'code' => $error->errorCode], $error->httpStatus);
        } catch (\Throwable) {
            return $this->json(['ok' => false, 'error' => $this->publicMessage('source_unavailable', 'The current report information could not be read. Reload the case and review its findings.'), 'code' => 'source_unavailable'], 503);
        }
    }

    private function json(array $body, int $status = 200): JsonResponse
    {
        return new JsonResponse($body, $status, ['Cache-Control' => 'no-store']);
    }

    private function publicMessage(string $code, string $fallback): string
    {
        if ($this->i18n->locale() !== 'de') return $fallback;
        return match ($code) {
            'not_configured' => 'Hinterlege zuerst einen OpenAI-API-Schlüssel und ein unterstütztes E-Mail-Modell auf dem Server.',
            'invalid_input', 'invalid_csrf' => 'Ungültige Anfrage. Bitte lade die Seite neu.',
            'invalid_language' => 'Wähle Deutsch oder Englisch.',
            'not_found' => 'Fall nicht gefunden.',
            'stale_preview' => 'Fall, Kontakt oder Anfrage haben sich geändert. Zeige vor dem nächsten Generieren eine neue Vorschau an.',
            'profile_missing', 'profile_stale' => 'Das Schreibprofil wurde geändert oder archiviert. Wähle ein verfügbares Profil und zeige die Anfrage erneut an.',
            'projection_stale', 'projection_ineligible', 'no_components', 'unsupported_component' => 'Die ausgewählten Erkenntnisse sind noch nicht für eine Meldung freigegeben. Bitte prüfe den Fall zuerst.',
            'workflow_blocked' => 'Für diesen Fall kann kein neuer Erstkontakt vorbereitet werden. Prüfe Status und Meldeverlauf.',
            'contact_blocked' => 'Die Kontaktaufnahme ist gesperrt oder der Fall wurde geändert. Prüfe zuerst die Kontaktsperren.',
            'contact_missing' => 'Wähle zuerst einen Meldekontakt oder ein Meldeformular im Fall aus.',
            'email_contact_required' => 'Wähle im Fall zuerst eine E-Mail-Adresse als Meldeweg aus.',
            'queue_draft_unavailable' => 'Diese Textfassung ist für den aktuellen Fall und Meldekontakt nicht verfügbar. Prüfe die Berichtsrunde und den gewählten Meldeweg.',
            'queue_changed' => 'Der Auftrag konnte nicht eingereiht werden. Prüfe Fall, Meldekontakt, Modellauswahl, Budget und Freigabe des externen Aufrufs.',
            'queue_unavailable' => 'Die E-Mail-Warteschlange ist nicht verfügbar. Prüfe die Verbindungen und den Fall.',
            'contact_expired' => 'Die Quelle des gewählten Kontakts ist abgelaufen. Prüfe und wähle einen aktuellen Meldeweg.',
            'poc_changed', 'invalid_host' => 'Der Original-PoC fehlt oder wurde geändert. Lade den Fall neu und prüfe die Fundstelle.',
            'provider_limit' => 'OpenAI konnte die Anfrage nicht annehmen. Prüfe dein API-Kontingent und versuche es später erneut.',
            'refused_output' => 'OpenAI hat die Erstellung abgelehnt. Du kannst die Meldung manuell verfassen.',
            'incomplete_output' => 'OpenAI hat den Entwurf nicht fertiggestellt. Es wurde nichts gespeichert; versuche es bei Bedarf erneut.',
            'unsafe_prose' => 'Die generierte Einleitung enthielt nicht belegte Details. Es wurde kein Entwurf übernommen; versuche es erneut oder verfasse ihn manuell.',
            'provider_error', 'invalid_output' => 'Die API-Anfrage oder Antwort konnte nicht abgeschlossen werden. Prüfe die Vorschau und Serverkonfiguration, bevor du es erneut versuchst.',
            default => 'Die aktuellen Fallinformationen konnten nicht gelesen werden. Lade den Fall neu und prüfe seine Erkenntnisse.',
        };
    }
}
