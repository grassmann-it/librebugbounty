<?php

namespace App\Controller;

use App\Entity\Evidence;
use App\Entity\Finding;
use App\Entity\RetestRun;
use App\Repository\EvidenceRepository;
use App\Repository\RetestRunRepository;
use App\Service\EvidenceStorageInterface;
use App\Service\FindingArtifactCleanupException;
use App\Service\FindingFormException;
use App\Service\FindingNavigation;
use App\Service\FindingService;
use App\Service\RetestService;
use App\Service\ScreenshotQueueService;
use App\Service\SettingsService;
use App\Service\StudioErrorPage;
use App\Service\UiTranslator;
use App\Value\FindingReadLabels;
use App\Value\ScreenshotJobStatus;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

#[Route(path: '/')]
final class WebController
{
    public function __construct(
        private readonly FindingService $findingService,
        private readonly RetestService $retestService,
        private readonly SettingsService $settings,
        private readonly EvidenceRepository $evidenceRepository,
        private readonly RetestRunRepository $retestRunRepository,
        private readonly EvidenceStorageInterface $storage,
        private readonly ScreenshotQueueService $screenshotQueue,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly FindingNavigation $navigation,
        private readonly UiTranslator $i18n,
        private readonly StudioErrorPage $errorPage,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(path: 'legacy', name: 'legacy_redirect', methods: ['GET'])]
    public function legacy(Request $request): RedirectResponse
    {
        return $this->redirectWithQuery('/findings', $request);
    }

    #[Route(path: 'legacy/findings/{id}', name: 'legacy_finding_redirect', methods: ['GET'])]
    public function legacyFinding(string $id, Request $request): RedirectResponse
    {
        return $this->redirectWithQuery('/findings/'.rawurlencode($id), $request);
    }

    #[Route(path: 'legacy/about', name: 'about', methods: ['GET'])]
    public function about(Request $request): RedirectResponse
    {
        $query = $request->getQueryString();

        return new RedirectResponse('/about'.($query === null ? '' : '?'.$query), Response::HTTP_PERMANENTLY_REDIRECT);
    }

    #[Route(path: 'findings', name: 'finding_create', methods: ['POST'])]
    public function createFinding(Request $request): Response
    {
        if (!$this->validCsrf($request, 'finding_create')) {
            return $this->errorPage->render($request, Response::HTTP_FORBIDDEN, 'Ungültiges Formular. Bitte neu laden.', '/', 'Zurück zur URL-Erfassung');
        }

        $parameters = $request->request->all();
        foreach (['url', 'payload', 'annotate', 'surface', 'declaredType'] as $field) {
            if (array_key_exists($field, $parameters) && !is_string($parameters[$field])) {
                return $this->errorPage->render($request, Response::HTTP_BAD_REQUEST, 'Ungültige Eingabe.', '/', 'Zurück zur URL-Erfassung');
            }
        }

        try {
            $payload = trim($request->request->getString('payload'));
            $result = $this->findingService->createIntakeFinding(
                url: $request->request->getString('url'),
                expectedEvidence: $payload !== '' ? $payload : null,
                privateNotes: $request->request->getString('annotate') ?: null,
                declaredType: $request->request->getString('declaredType') ?: null,
            );
            $finding = $result->finding;
            if (!$result->created) {
                return $this->redirectMessage($this->i18n->trans(
                    'URL wurde nicht importiert, weil sie bereits als Fall {id} vorhanden ist.',
                    ['id' => $this->shortId($finding)],
                ), $this->navigation->findingReturnPath($finding->getId(), []));
            }

            return $this->redirectMessage($this->i18n->trans(
                'Fall {id} für {host} gespeichert. Screenshot wurde eingereiht.',
                ['id' => $this->shortId($finding), 'host' => $finding->getDomain()->getHostname()],
            ), $this->navigation->findingReturnPath($finding->getId(), []));
        } catch (\InvalidArgumentException $exception) {
            return $this->redirectFailure($exception, 'Die URL oder ihre Domain ist ungültig.', '/');
        } catch (\Throwable $exception) {
            return $this->redirectFailure($exception, 'Die Speicherung konnte nicht bestätigt werden. Bitte prüfe den Bestand, bevor du die Eingabe erneut sendest.', '/');
        }
    }

    #[Route(path: 'findings/{id}/retest', name: 'finding_retest', methods: ['POST'])]
    public function retestFinding(string $id, Request $request): Response
    {
        if (!$this->validCsrf($request, 'finding_retest_'.$id)) {
            return $this->findingError($request, $id, Response::HTTP_FORBIDDEN, 'Ungültiges Formular. Bitte neu laden.');
        }
        $parameters = $request->request->all();
        if (!$this->validNavigationParameters($parameters)) {
            return $this->findingError($request, $id, Response::HTTP_BAD_REQUEST, 'Ungültige Angaben für die technische Prüfung.');
        }
        $returnPath = $this->navigation->findingReturnPath($id, $parameters, 'review');

        try {
            $finding = $this->findingService->getFindingOrFail($id);
            if ($finding->isDiscarded()) {
                return $this->findingError($request, $id, Response::HTTP_CONFLICT, 'Verworfene Fälle werden im normalen Arbeiten ignoriert.');
            }
            $run = $this->retestService->retest(
                finding: $finding,
                screenshot: false,
                timeoutMs: $this->settings->getReviewScanTimeoutMs(),
                dryRun: false,
                noStatusUpdate: false,
                headless: true,
            );
            if ($run->getRawResult()['invalidTarget'] ?? false) {
                return $this->findingError($request, $id, Response::HTTP_CONFLICT, $run->getErrorMessage());
            }

            return $this->redirectMessage($this->i18n->trans(
                'Technische Prüfung für {id} abgeschlossen: {result}.',
                ['id' => $this->shortId($finding), 'result' => $this->i18n->trans(FindingReadLabels::observation($run->getResult()))],
            ), $returnPath);
        } catch (\Throwable $exception) {
            return $this->redirectFailure($exception, 'Die technische Prüfung konnte nicht abgeschlossen werden.', $returnPath);
        }
    }

    #[Route(path: 'findings/{id}/screenshots', name: 'finding_screenshot_queue', methods: ['POST'])]
    public function queueScreenshot(string $id, Request $request): Response
    {
        $asJson = $request->getPreferredFormat() === 'json';
        $error = fn (int $status, string $message, string $result = 'unavailable'): Response => $asJson
            ? new JsonResponse(['result' => $result, 'message' => $this->i18n->trans($message)], $status, ['Cache-Control' => 'no-store'])
            : $this->findingError($request, $id, $status, $message);
        if (!$this->validCsrf($request, 'finding_screenshot_'.$id)
            && !($asJson && $this->validCsrf($request, 'inventory_screenshot'))) {
            return $error(Response::HTTP_FORBIDDEN, 'Ungültiges Formular. Bitte neu laden.');
        }
        $parameters = $request->request->all();
        if (!$this->validNavigationParameters($parameters)) {
            return $error(Response::HTTP_BAD_REQUEST, 'Ungültige Angaben für den Screenshot-Auftrag.');
        }
        $returnPath = $this->navigation->findingReturnPath($id, $parameters, 'technical');

        try {
            $finding = $this->findingService->getFindingOrFail($id);
            if ($finding->isDiscarded()) {
                return $error(Response::HTTP_CONFLICT, 'Verworfene Fälle werden im normalen Arbeiten ignoriert.');
            }
            $queued = $this->screenshotQueue->enqueue($finding);

            $message = $this->i18n->trans(
                'Screenshot für {id} {state}.',
                [
                    'id' => $this->shortId($finding),
                    'state' => $queued->created
                        ? $this->i18n->trans('wurde eingereiht')
                        : $this->i18n->trans('ist bereits {status}', ['status' => $this->i18n->trans(match ($queued->job->getStatus()) {
                            ScreenshotJobStatus::QUEUED => 'Screenshot in Warteschlange',
                            ScreenshotJobStatus::RUNNING => 'Screenshot wird erstellt',
                            ScreenshotJobStatus::AVAILABLE => 'Screenshot verfügbar',
                            ScreenshotJobStatus::FAILED => 'Screenshot fehlgeschlagen',
                            default => 'Screenshot-Status unbekannt',
                        })]),
                ],
            );
            return $asJson
                ? new JsonResponse(['result' => $queued->created ? 'queued' : 'present', 'message' => $message], headers: ['Cache-Control' => 'no-store'])
                : $this->redirectMessage($message, $returnPath);
        } catch (\Throwable $exception) {
            if ($asJson) {
                return $exception instanceof FindingFormException
                    ? $error(Response::HTTP_CONFLICT, $exception->getMessage())
                    : $error(Response::HTTP_INTERNAL_SERVER_ERROR, $this->failureMessage($exception, 'Der Screenshot-Auftrag konnte nicht bestätigt werden.'), 'unknown');
            }
            return $this->redirectFailure($exception, 'Der Screenshot-Auftrag konnte nicht bestätigt werden.', $returnPath);
        }
    }

    #[Route(path: 'findings/{id}/assessment', name: 'finding_assessment', methods: ['POST'])]
    public function assessFinding(string $id, Request $request, \Doctrine\DBAL\Connection $db, \App\Service\ReviewContactHandoff $handoff): Response
    {
        if (!$this->validCsrf($request, 'finding_assessment_'.$id)) {
            return $this->findingError($request, $id, Response::HTTP_FORBIDDEN, 'Die Bewertung wurde nicht gespeichert. Formular bitte neu laden.');
        }
        $parameters = $request->request->all();
        if (array_key_exists('contact_board', $parameters) && !in_array($parameters['contact_board'], ['0','1'], true)) {
            return $this->findingError($request, $id, Response::HTTP_BAD_REQUEST, 'Ungültige Bewertungsangaben.');
        }
        if (array_key_exists('stage_target', $parameters) && !in_array($parameters['stage_target'], ['0','1','2','3','4','5'], true)) {
            return $this->findingError($request, $id, Response::HTTP_BAD_REQUEST, 'Ungültige Bewertungsangaben.');
        }
        foreach (['assessment', 'discard_reason', 'observation_id', 'evidence_id', 'surface', 'return_to', 'fix_window'] as $field) {
            if (array_key_exists($field, $parameters) && !is_string($parameters[$field])) {
                return $this->findingError($request, $id, Response::HTTP_BAD_REQUEST, 'Ungültige Bewertungsangaben.');
            }
        }
        $returnPath = $this->navigation->findingReturnPath($id, $parameters, ($parameters['assessment'] ?? null) === 'discarded' ? 'technical' : ($parameters['tab'] ?? null));

        try {
            $finding = $this->findingService->getFindingOrFail($id);
            $assessment = $request->request->getString('assessment');
            $reason = trim($request->request->getString('discard_reason')) ?: null;
            if (!in_array($assessment, ['confirmed', 'fixed', 'discarded'], true)
                || !in_array($reason, [null, 'duplicate'], true)
            ) {
                return $this->findingError($request, $id, Response::HTTP_BAD_REQUEST, 'Ungültige Bewertung oder ungültiger Verwerfungsgrund.');
            }

            // References are explicit user choices. An empty field must never
            // imply that the newest technical result was reviewed.
            $observationId = trim($request->request->getString('observation_id')) ?: null;
            $evidenceId = trim($request->request->getString('evidence_id')) ?: null;
            if ($observationId !== null) {
                $observation = $this->retestRunRepository->find($observationId);
                if (!$observation instanceof RetestRun || $observation->getFinding()->getId() !== $finding->getId()) {
                    return $this->findingError($request, $id, Response::HTTP_BAD_REQUEST, 'Die gewählte Beobachtung gehört nicht zu diesem Fall.');
                }
            }
            if ($evidenceId !== null) {
                $evidence = $this->evidenceRepository->find($evidenceId);
                if (!$evidence instanceof Evidence || $evidence->getFinding()->getId() !== $finding->getId()) {
                    return $this->findingError($request, $id, Response::HTTP_BAD_REQUEST, 'Der gewählte Beleg gehört nicht zu diesem Fall.');
                }
            }

            $db->transactional(function () use ($db, $handoff, $finding, $assessment, $reason, $observationId, $evidenceId, $parameters): void {
                $db->executeStatement('UPDATE finding SET id = id WHERE id = ?', [$finding->getId()]);
                $this->findingService->assess($finding, $assessment, $assessment === 'discarded' ? $reason : null, $observationId, $evidenceId, $parameters['fix_window'] ?? null);
                if ($assessment === 'confirmed') {
                    $handoff->confirmed($finding, isset($parameters['stage_target']) ? (int)$parameters['stage_target']
                        : (isset($parameters['contact_board']) ? $parameters['contact_board'] === '1' : null));
                }
            });

            return $this->redirectMessage($this->i18n->trans('Bewertung gespeichert: {assessment}.', ['assessment' => $this->i18n->trans(FindingReadLabels::assessment($assessment, $assessment === 'discarded' ? $reason : null))]), $returnPath);
        } catch (FindingFormException $exception) {
            return $this->findingError($request, $id, Response::HTTP_BAD_REQUEST, $exception->getMessage());
        } catch (\UnexpectedValueException $exception) {
            return $this->findingError($request, $id, Response::HTTP_CONFLICT, $exception->getMessage());
        } catch (\Throwable $exception) {
            return $this->redirectFailure($exception, 'Die Bewertung konnte nicht gespeichert werden.', $returnPath);
        }
    }

    #[Route(path: 'findings/{id}/correct-expired-fix', name: 'finding_correct_expired_fix', methods: ['POST'])]
    public function correctExpiredFix(string $id, Request $request): Response
    {
        $parameters = $request->request->all();
        $window = $parameters['fix_window'] ?? null;
        if (!is_string($window) || !$this->validCsrf($request, 'finding_fix_correction_'.$id.'_'.$window)) {
            return $this->findingError($request, $id, Response::HTTP_FORBIDDEN, 'Die Bewertung wurde nicht gespeichert. Formular bitte neu laden.');
        }
        if (($parameters['confirm_correction'] ?? null) !== '1') {
            return $this->findingError($request, $id, Response::HTTP_BAD_REQUEST, 'Bitte bestätige die Wiederöffnung des Falls.');
        }
        $returnPath = $this->navigation->findingReturnPath($id, $parameters, $parameters['tab'] ?? null);

        try {
            $this->findingService->correctExpiredFix($this->findingService->getFindingOrFail($id), $window);

            return $this->redirectMessage($this->i18n->trans('Fall wieder geöffnet und bestätigt.'), $returnPath);
        } catch (\UnexpectedValueException $exception) {
            return $this->findingError($request, $id, Response::HTTP_CONFLICT, $exception->getMessage());
        } catch (\Throwable $exception) {
            return $this->redirectFailure($exception, 'Die Bewertung konnte nicht gespeichert werden.', $returnPath);
        }
    }

    #[Route(path: 'findings/{id}/notes', name: 'finding_notes', methods: ['POST'])]
    public function updateFindingNotes(string $id, Request $request): Response
    {
        if (!$this->validCsrf($request, 'finding_notes_'.$id)) {
            return $this->findingError($request, $id, Response::HTTP_FORBIDDEN, 'Die Notiz wurde nicht gespeichert. Formular bitte neu laden.');
        }
        $parameters = $request->request->all();
        if (!is_string($parameters['notes'] ?? null) || !$this->validNavigationParameters($parameters)) {
            return $this->findingError($request, $id, Response::HTTP_BAD_REQUEST, 'Ungültige Notizangaben.');
        }
        $returnPath = $this->navigation->findingReturnPath($id, $parameters, 'overview');
        try {
            $finding = $this->findingService->getFindingOrFail($id);
            $this->findingService->updateNotes($finding, $parameters['notes']);

            return $this->redirectMessage($this->i18n->trans('Notiz gespeichert.'), $returnPath);
        } catch (\Throwable $exception) {
            return $this->redirectFailure($exception, 'Die Notiz konnte nicht gespeichert werden.', $returnPath);
        }
    }

    #[Route(path: 'findings/{id}/mark-contacted', name: 'finding_mark_contacted', methods: ['POST'])]
    public function markContacted(string $id, Request $request): Response
    {
        if (!$this->validCsrf($request, 'finding_mark_contacted_'.$id)) {
            return $this->findingError($request, $id, Response::HTTP_FORBIDDEN, 'Ungültiges Formular. Bitte neu laden.');
        }
        $parameters = $request->request->all();
        if (!$this->validNavigationParameters($parameters)) {
            return $this->findingError($request, $id, Response::HTTP_BAD_REQUEST, 'Ungültige Kontaktangaben.');
        }
        $returnPath = $this->navigation->findingReturnPath($id, $parameters, 'contacts');
        try {
            $finding = $this->findingService->getFindingOrFail($id);
            $this->findingService->markContacted($finding);

            return $this->redirectMessage($this->i18n->trans('Kontaktzeitpunkt für {id} gespeichert.', ['id' => $this->shortId($finding)]), $returnPath);
        } catch (\Throwable $exception) {
            return $this->redirectFailure($exception, 'Der Kontaktzeitpunkt konnte nicht gespeichert werden.', $returnPath);
        }
    }

    #[Route(path: 'findings/{id}/mark-sent', name: 'finding_mark_sent', methods: ['POST'])]
    public function markSent(string $id, Request $request): Response
    {
        if (!$this->validCsrf($request, 'finding_mark_sent_'.$id)) {
            return $this->findingError($request, $id, Response::HTTP_FORBIDDEN, 'Ungültiges Formular. Bitte neu laden.');
        }
        $parameters = $request->request->all();
        if (!$this->validNavigationParameters($parameters)) {
            return $this->findingError($request, $id, Response::HTTP_BAD_REQUEST, 'Ungültige Versandangaben.');
        }
        $returnPath = $this->navigation->findingReturnPath($id, $parameters, 'disclosure');
        try {
            $finding = $this->findingService->getFindingOrFail($id);
            $this->findingService->markSent($finding);

            return $this->redirectMessage($this->i18n->trans('Versandzeitpunkt für {id} gespeichert.', ['id' => $this->shortId($finding)]), $returnPath);
        } catch (\Throwable $exception) {
            return $this->redirectFailure($exception, 'Der Versandzeitpunkt konnte nicht gespeichert werden.', $returnPath);
        }
    }

    #[Route(path: 'findings/{id}/delete', name: 'finding_delete', methods: ['POST'])]
    public function deleteFinding(string $id, Request $request): Response
    {
        if (!$this->validCsrf($request, 'finding_delete_'.$id)) {
            return $this->findingError($request, $id, Response::HTTP_FORBIDDEN, 'Ungültiges Formular. Bitte neu laden.');
        }
        $parameters = $request->request->all();
        foreach (['surface', 'return_to', 'confirm_delete'] as $field) {
            if (array_key_exists($field, $parameters) && !is_string($parameters[$field])) {
                return $this->findingError($request, $id, Response::HTTP_BAD_REQUEST, 'Ungültige Löschangaben.');
            }
        }
        $failurePath = $this->navigation->findingReturnPath($id, $parameters, 'technical');
        if (($parameters['confirm_delete'] ?? null) !== '1') {
            return $this->redirectError($this->i18n->trans('Bitte bestätige das endgültige Löschen dieses Falls und seiner Belege.'), $failurePath);
        }
        $successPath = $this->navigation->returnPathAfterDeletion($id, $parameters['return_to'] ?? null) ?? '/findings';
        try {
            $finding = $this->findingService->getFindingOrFail($id);
            $hostname = $finding->getDomain()->getHostname();
            $shortId = $this->shortId($finding);
            $this->findingService->deleteFinding($finding);

            return $this->redirectMessage($this->i18n->trans('Fall {id} von {host} endgültig gelöscht.', ['id' => $shortId, 'host' => $hostname]), $successPath);
        } catch (FindingArtifactCleanupException $exception) {
            $this->logger->error('Finding deleted with incomplete artifact cleanup: {exception}', ['exception' => $exception]);
            return $this->redirectError($this->i18n->trans($exception->getMessage()), $successPath);
        } catch (\Throwable $exception) {
            return $this->redirectFailure($exception, 'Das Löschen des Falls konnte nicht bestätigt werden.', $failurePath);
        }
    }

    #[Route(path: 'artifacts/{path}', name: 'artifact_show', methods: ['GET'], requirements: ['path' => '.+'])]
    public function showArtifact(string $path): Response
    {
        $normalizedPath = ltrim(str_replace('\\', '/', $path), '/');
        $headers = [
            'Cache-Control' => 'private, max-age=0, no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ];
        if (preg_match('#(^|/)\.\.(?:/|$)#', $normalizedPath)
            || str_starts_with($normalizedPath, 'storage/artifacts/')
            || preg_match('~(?:^|/|-)observation\.json\.gz$~iD', $normalizedPath)
            || !$this->evidenceRepository->hasArtifactPath($normalizedPath)
        ) {
            return new Response('Not found', Response::HTTP_NOT_FOUND, $headers);
        }

        try {
            $contents = $this->storage->read($normalizedPath);
        } catch (\InvalidArgumentException|\RuntimeException) {
            return new Response('Not found', Response::HTTP_NOT_FOUND, $headers);
        }

        $image = @getimagesizefromstring($contents);
        $mimeType = match ($image[2] ?? null) {
            IMAGETYPE_PNG => 'image/png',
            IMAGETYPE_JPEG => 'image/jpeg',
            IMAGETYPE_GIF => 'image/gif',
            IMAGETYPE_WEBP => 'image/webp',
            default => null,
        };
        $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($normalizedPath)) ?: 'evidence.bin';

        return new Response($contents, Response::HTTP_OK, $headers + [
            'Content-Type' => $mimeType ?? 'application/octet-stream',
            'Content-Disposition' => ($mimeType === null ? 'attachment' : 'inline').'; filename="'.$filename.'"',
        ]);
    }

    private function findingError(Request $request, string $id, int $status, string $reason): Response
    {
        if (!Uuid::isValid($id)) {
            return $this->errorPage->render($request, $status, $reason);
        }

        return $this->errorPage->render($request, $status, $reason,
            $this->navigation->findingReturnPath($id, $request->request->all()), 'Zurück zum Fall');
    }

    /** @param array<string, mixed> $parameters */
    private function validNavigationParameters(array $parameters): bool
    {
        foreach (['surface', 'return_to'] as $field) {
            if (array_key_exists($field, $parameters) && !is_string($parameters[$field])) {
                return false;
            }
        }

        return true;
    }

    private function validCsrf(Request $request, string $tokenId): bool
    {
        $token = $request->request->all()['_token'] ?? null;

        return is_string($token) && $this->csrf->isTokenValid(new CsrfToken($tokenId, $token));
    }

    private function redirectMessage(string $message, string $path): RedirectResponse
    {
        return new RedirectResponse($path.(str_contains($path, '?') ? '&' : '?').'message='.rawurlencode($message));
    }

    private function redirectError(string $error, string $path): RedirectResponse
    {
        return new RedirectResponse($path.(str_contains($path, '?') ? '&' : '?').'error='.rawurlencode($error));
    }

    private function redirectFailure(\Throwable $exception, string $message, string $path): RedirectResponse
    {
        return $this->redirectError($this->i18n->trans($this->failureMessage($exception, $message)), $path);
    }

    private function failureMessage(\Throwable $exception, string $message): string
    {
        if ($exception instanceof FindingFormException) {
            return $exception->getMessage();
        }
        $this->logger->error($message.' {exception}', ['exception' => $exception]);
        return $message;
    }

    private function redirectWithQuery(string $path, Request $request): RedirectResponse
    {
        $query = $request->getQueryString();

        return new RedirectResponse($path.($query === null ? '' : '?'.$query), Response::HTTP_PERMANENTLY_REDIRECT);
    }

    private function shortId(Finding $finding): string
    {
        return substr($finding->getId(), 0, 8);
    }
}
