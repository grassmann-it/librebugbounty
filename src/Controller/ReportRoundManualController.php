<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Finding;
use App\Repository\FindingRepository;
use App\Service\{AiConnectionStore, AiModelPromptStore, EmailPreparationException, ReportRoundAdapter, ReportRoundCatalog, ReportRoundJobHandoff, ReportRoundManualHandoff, ReportRoundService, SettingsService, UiTranslator};
use App\Service\StudioView;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\{RedirectResponse, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};
use Symfony\Component\Uid\Uuid;

final class ReportRoundManualController
{
    private readonly ReportRoundManualHandoff $manual;

    public function __construct(
        private readonly ReportRoundService $rounds,
        private readonly AiConnectionStore $connections,
        private readonly FindingRepository $findings,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly UiTranslator $i18n,
        private readonly ?SettingsService $settings = null,
        private readonly ?AiModelPromptStore $promptStore = null,
        ?ReportRoundManualHandoff $manual = null,
        private readonly ?ReportRoundJobHandoff $jobs = null,
    ) {
        $this->manual = $manual ?? new ReportRoundManualHandoff($this->rounds);
    }

    #[Route('/findings/{id}/report-rounds/manual', name: 'finding_report_round_manual', methods: ['GET', 'POST'])]
    public function handoff(string $id, Request $request): Response
    {
        $locale = $this->i18n->locale();
        $tr = static fn (string $de, string $en): string => $locale === 'de' ? $de : $en;
        $headers = ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store'];
        $finding = Uuid::isValid($id) ? $this->findings->find($id) : null;
        if (!$finding instanceof Finding) return new Response($tr('Fall nicht verfügbar.', 'Case unavailable.'), 404, $headers);

        $id = $finding->getId();
        $back = '/findings/'.$id.'/report-rounds';
        $path = $back.'/manual';
        $post = $request->isMethod('POST');
        $params = $post ? $request->request : $request->query;
        if ($params->has('job')) return $this->queuedHandoff($finding, $request, $post, $path, $back, $locale, $headers);

        $choices = $fields = [];
        $token = $prompt = $error = $answer = '';
        $round = $target = null;
        $selected = $suggested = '';
        $language = $locale;
        $status = 200;

        try {
            if ($post && strlen($request->getContent()) > ReportRoundManualHandoff::MAX_ANSWER_BYTES) {
                return new Response($tr('Die Antwort ist zu groß.', 'The response is too large.'), 413, $headers);
            }
            $round = $params->getString('round') ?: null;
            $target = $params->getString('target') ?: null;
            $language = $params->getString('lang', $locale);
            $selected = $params->getString('selection');
            if (($round !== null && !Uuid::isValid($round)) || ($target !== null && (!Uuid::isValid($target) || $round === null))
                || !in_array($language, ['de', 'en'], true)) {
                return new Response($tr('Ungültige Auswahl.', 'Invalid selection.'), 400, $headers);
            }
            $role = $target === null ? 'writer' : 'reviewer';
            ['choices'=>$choices, 'suggested'=>$suggested] = ReportRoundManualHandoff::choices(
                $this->promptStore?->connections() ?? $this->connections->connections(), $role,
                $this->settings?->getString('ai.manual.'.$role));
            if ($selected !== '' && !isset($choices[$selected])) {
                throw new \DomainException($tr('Das gewählte Programm oder Modell ist nicht mehr verfügbar.', 'The selected program or model is no longer available.'));
            }
            if ($post) {
                $basis = $params->getString('basis');
                $fingerprint = $params->getString('handoff');
                $scope = $this->scope($id, $round, $target, $language, $selected, $basis, $fingerprint);
                if ($round === null || $selected === '' || !$this->csrf->isTokenValid(new CsrfToken($scope, $params->getString('_token')))) {
                    return new Response($tr('Das Formular ist ungültig. Lade die Übergabe neu.', 'Invalid form. Reload the handoff.'), 403, $headers);
                }
                $answer = $params->getString('answer');
                try {
                    $saved = $this->manual->submit($finding, $round, $language, $basis,
                        $target, $choices[$selected], $fingerprint, $answer, $locale);
                    return new RedirectResponse($back.'?round='.rawurlencode($saved), 303, ['Cache-Control' => 'no-store']);
                } catch (\JsonException|\DomainException|EmailPreparationException $e) {
                    $error = match (true) {
                        $e instanceof \JsonException => $tr('Die Antwort muss ein gültiges JSON-Objekt sein.', 'Paste a valid JSON object.'),
                        $e instanceof EmailPreparationException && $e->errorCode === 'cli_handoff_changed' =>
                            $tr('CLI-Verbindung oder Prompt geändert. Bereite die Übergabe neu vor.', $e->getMessage()),
                        default => $e->getMessage(),
                    };
                    $status = 409;
                }
            }

            $context = $this->rounds->manualContext($finding, $round, $language, $target, !$post);
            $language = $context['input']['language'];
            $round = $context['round'] ? $context['id'] : null;
            if ($selected !== '' && (!$post || (hash_equals($context['source']['hash'], $basis)
                && (!$context['round'] || $context['round']['state'] === 'open')))) {
                $handoff = ReportRoundService::manualPrompt($context['input'], $choices[$selected], $context['editorial'] !== null);
                if (!$post || hash_equals($handoff['fingerprint'], $fingerprint)) {
                    $fields = ['round' => $context['id'], 'target' => $target, 'lang' => $language, 'selection' => $selected,
                        'basis' => $context['source']['hash'], 'handoff' => $handoff['fingerprint']];
                    $token = $this->csrf->getToken($this->scope($id, $context['id'], $target, $language, $selected, $fields['basis'], $fields['handoff']))->getValue();
                    $prompt = $handoff['text'];
                }
            }
        } catch (\DomainException|EmailPreparationException $e) {
            $error = $e->getMessage();
            $status = 409;
        } catch (BadRequestException) {
            $error = $tr('Ungültige Formularfelder.', 'Invalid form fields.');
            $status = 400;
        } catch (\Throwable) {
            $error = $tr('Die Übergabe konnte nicht geladen werden.', 'The handoff could not be loaded.');
            $status = 503;
        }

        if ($round !== null) $back .= '?round='.rawurlencode($round);
        elseif (in_array($language, ['de', 'en'], true)) $back .= '?lang='.$language;
        $t = fn (string $key, array $args = []) => $this->i18n->trans($key, $args);
        $languageReturnPath = $post ? $back : $request->getRequestUri();
        return StudioView::response('report-round-manual', get_defined_vars(), $status, $headers);
    }

    private function queuedHandoff(Finding $finding, Request $request, bool $post, string $path, string $back,
        string $locale, array $headers): Response
    {
        $tr = static fn (string $de, string $en): string => $locale === 'de' ? $de : $en;
        $params = $post ? $request->request : $request->query;
        if ($post && strlen($request->getContent()) > ReportRoundManualHandoff::MAX_ANSWER_BYTES) {
            return new Response($tr('Die Antwort ist zu groß.', 'The response is too large.'), 413, $headers);
        }

        $choices = $fields = [];
        $prompt = $token = $answer = $error = $selected = '';
        $target = null;
        $status = 200;
        try {
            $id = $params->getString('job');
            if ($this->jobs === null || !Uuid::isValid($id)) throw new \DomainException('Job unavailable.');
            $load = function () use ($finding, $id): array {
                $now = time();
                $job = $this->jobs->queued($id, $now);
                if (($job['finding_id'] ?? null) !== $finding->getId()) throw new \DomainException('Job unavailable.');
                if ((int)$job['lease_expires'] > $now) throw new \DomainException('The job is leased by a worker.');
                $handoff = $this->jobs->prepare($job, $this->jobs->profiles());
                if ($handoff === null) throw new \DomainException('The report basis or CLI assignment changed.');
                return [$job, $handoff];
            };
            $scope = static fn (string $fingerprint): string => 'queued_report_'.$fingerprint;
            if ($post) {
                $fingerprint = $params->getString('handoff');
                if (!$this->csrf->isTokenValid(new CsrfToken($scope($fingerprint), $params->getString('_token')))) {
                    return new Response($tr('Das Formular ist ungültig. Lade die Übergabe neu.', 'Invalid form. Reload the handoff.'), 403, $headers);
                }
                $answer = $params->getString('answer');
                try {
                    $round = $this->rounds->write(function () use ($load, $fingerprint, $answer, $locale): string {
                        [$job, $handoff] = $load();
                        if (!hash_equals($handoff['fingerprint'], $fingerprint)) throw new \DomainException('The report handoff changed.');
                        $this->jobs->submit($job, $handoff, $answer, $locale);
                        return $job['round_id'];
                    });
                    return new RedirectResponse($back.'?round='.rawurlencode($round), 303, ['Cache-Control'=>'no-store']);
                } catch (\JsonException|\DomainException|EmailPreparationException $e) {
                    $error = $e instanceof \JsonException ? $tr('Die Antwort muss ein gültiges JSON-Objekt sein.', 'Paste a valid JSON object.') : $e->getMessage();
                    $status = 409;
                }
            }

            [$job, $handoff] = $load();
            $target = $job['kind'] === 'review' ? $job['parent_id'] : null;
            $back .= '?round='.rawurlencode($job['round_id']);
            if (!$post || hash_equals($handoff['fingerprint'], $fingerprint)) {
                $choices[$selected] = ['name'=>$handoff['profile']['connection']['host'], 'model'=>$handoff['profile']['model'], 'included'=>true];
                $fields = ['job'=>$id, 'handoff'=>$handoff['fingerprint']];
                $token = $this->csrf->getToken($scope($handoff['fingerprint']))->getValue();
                $prompt = $handoff['text'];
            }
        } catch (\DomainException|EmailPreparationException $e) {
            $error = $e->getMessage();
            $status = 409;
        } catch (BadRequestException) {
            $error = $tr('Ungültige Formularfelder.', 'Invalid form fields.');
            $status = 400;
        } catch (\Throwable) {
            $error = $tr('Die Übergabe konnte nicht geladen werden.', 'The handoff could not be loaded.');
            $status = 503;
        }
        $queuedJob = true;
        $t = fn (string $key, array $args = []) => $this->i18n->trans($key, $args);
        $languageReturnPath = $post ? $back : $request->getRequestUri();
        return StudioView::response('report-round-manual', get_defined_vars(), $status, $headers);
    }

    private function scope(string $finding, ?string $round, ?string $target, string $language, string $selection, string $basis, string $fingerprint): string
    {
        return 'manual_report_'.hash('sha256', ReportRoundCatalog::json([
            ReportRoundAdapter::VERSION, $finding, $round, $target, $language, $selection, $basis, $fingerprint,
        ]));
    }
}
