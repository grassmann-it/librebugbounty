<?php

namespace App\Controller;

use App\Service\SettingsService;
use App\Service\FindingDetailService;
use App\Service\FindingFormException;
use App\Service\FindingListService;
use App\Service\FindingNavigation;
use App\Service\StatisticsService;
use App\Service\StudioErrorPage;
use App\Service\StudioView;
use App\Service\UiTranslator;
use App\Service\ScreenshotComparisonService;
use App\Service\FindingProblemService;
use App\Service\InventoryViewService;
use App\Repository\FindingRepository;
use App\Repository\FindingReadRepository;
use App\Repository\RetestRunRepository;
use App\Repository\ScreenshotJobRepository;
use App\Entity\Finding;
use App\Entity\FindingClaim;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

final class StudioController
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly LoggerInterface $logger,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly FindingDetailService $findingDetail,
        private readonly FindingRepository $findings,
        private readonly FindingListService $findingList,
        private readonly FindingNavigation $navigation,
        private readonly StatisticsService $statistics,
        private readonly UiTranslator $i18n,
        private readonly StudioErrorPage $errorPage,
        private readonly ScreenshotComparisonService $comparison,
        private readonly FindingProblemService $problems,
        private readonly InventoryViewService $inventoryViews,
        private readonly \App\Service\FollowUpService $followUp,
        private readonly \App\Service\ContactDiscoveryService $contacts,
        private readonly \App\Service\ContactRouteService $contactRoutes,
        private readonly \App\Service\DisclosureRecordService $disclosureRecords,
        private readonly \App\Service\GmailFollowUpService $gmailFollowUps,
        private readonly \App\Service\DisclosureStageQueue $disclosureStages,
        private readonly \App\Service\FollowUpStatisticsService $followUpStatistics,
        private readonly \App\Service\ReviewQueueService $reviewQueue,
        private readonly \App\Service\FindingStatusProjection $findingStatus,
        private readonly FindingReadRepository $findingReads,
        private readonly ScreenshotJobRepository $screenshotJobs,
        private readonly RetestRunRepository $retestRuns,
        private readonly ?\App\Service\ReportProjectionService $reportProjections = null,
        private readonly ?\App\Service\CribrumClaimService $cribrumClaims = null,
        private readonly ?\App\Service\CribrumReviewSelectionService $cribrumSelection = null,
        private readonly ?\App\Service\ContactResearchQueue $contactResearch = null,
        private readonly ?\App\Service\ContactWorklist $contactWorklist = null,
        private readonly ?\App\Service\FindingAnalysisStore $findingAnalyses = null,
        private readonly ?\App\Service\FindingAnalysisSuggestion $findingAnalysisSuggestions = null,
        private readonly ?\App\Service\DisclosureStageQueue $stages = null,
        private readonly ?\App\Service\ReviewContactHandoff $contactHandoff = null,
        private readonly ?\App\Service\ErrorLeadReview $errorLeads = null,
    ) {
    }

    #[Route(path: '/', name: 'studio', methods: ['GET'])]
    public function intake(Request $request): Response
    {
        if ($this->findingList->hasListQuery($request->query->all())) {
            return $this->redirectWithQuery('/findings', $request);
        }
        $query = $request->query->all();
        $message = is_string($query['message'] ?? null) ? $query['message'] : null;
        $error = is_string($query['error'] ?? null) ? $query['error'] : null;
        $defaultPayload = $this->settings->getDefaultPayload();
        $pasteSubmitEnabled = $this->settings->isPasteSubmitEnabled();
        $recheckIntervalDays = $this->settings->getRecheckIntervalDays();
        $recheckErrorBackoffDays = $this->settings->getRecheckErrorBackoffDays();
        $helpDialogExample = $this->intakeHelpDialogExample($defaultPayload);
        $csrfToken = $this->csrf->getToken('finding_create')->getValue();
        $configurationCsrfToken = $this->csrf->getToken('finding_intake_configuration')->getValue();
        $pasteSubmitCsrfToken = $this->csrf->getToken('intake_paste_submit')->getValue();
        $languageReturnPath = $request->getRequestUri();
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $this->i18nVariables($locale, $t, $formatTime, $formatDate, $formatNumber, $i18nJson);

        return StudioView::response('intake', get_defined_vars());
    }

    #[Route(path: '/intake/paste-preference', name: 'studio_intake_paste_preference', methods: ['POST'])]
    public function savePastePreference(Request $request): Response
    {
        $parameters = $request->request->all();
        $token = $parameters['_token'] ?? null;
        if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken('intake_paste_submit', $token))) {
            return new Response(null, Response::HTTP_FORBIDDEN);
        }

        $enabled = $parameters['paste_submit'] ?? null;
        if (!in_array($enabled, ['0', '1'], true)) {
            return new Response(null, Response::HTTP_BAD_REQUEST);
        }

        $this->settings->save(['intake.paste_submit' => $enabled]);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route(path: '/intake/help', name: 'studio_intake_help', methods: ['GET'])]
    public function intakeHelp(Request $request): Response
    {
        $recheckIntervalDays = $this->settings->getRecheckIntervalDays();
        $recheckErrorBackoffDays = $this->settings->getRecheckErrorBackoffDays();
        $helpDialogExample = $this->intakeHelpDialogExample($this->settings->getDefaultPayload());
        $languageReturnPath = $request->getRequestUri();
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $this->i18nVariables($locale, $t, $formatTime, $formatDate, $formatNumber, $i18nJson);

        return StudioView::response('intake-help-page', get_defined_vars());
    }

    #[Route(path: '/studio', name: 'studio_alias', methods: ['GET'])]
    public function canonicalIntake(Request $request): RedirectResponse
    {
        return $this->redirectWithQuery('/', $request);
    }

    #[Route(path: '/findings', name: 'studio_findings', methods: ['GET'])]
    public function inventory(Request $request, ScreenshotJobRepository $jobs, RetestRunRepository $runs): Response
    {
        try {
            $view = $this->findingList->get($request->query->all(), '/findings');
        } catch (\InvalidArgumentException $exception) {
            return $this->errorPage->render($request, Response::HTTP_BAD_REQUEST, $exception->getMessage(), '/findings', 'Filter zurücksetzen');
        }
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $this->i18nVariables($locale, $t, $formatTime, $formatDate, $formatNumber, $i18nJson);
        $query = $request->query->all();
        $session = $request->getSession();
        $density = $query['density'] ?? null;
        if ($view->filter->view !== 'workbasket' && in_array($density, ['standard', 'compact'], true)) {
            $session->set('studio_inventory_density', $density);
        }
        $compactInventory = $session->get('studio_inventory_density') === 'compact';
        $message = is_string($query['message'] ?? null) ? $query['message'] : null;
        $error = is_string($query['error'] ?? null) ? $query['error'] : null;
        $languageReturnPath = $request->getRequestUri();
        $savedViews = $this->inventoryViews->all();
        $viewQuery = $this->inventoryViews->normalize($view->filterQuery);
        $viewDescription = $this->inventoryViews->describe($viewQuery);
        $viewVocabulary = $this->inventoryViews->vocabulary();
        $i18n = $this->i18n;
        $listStatuses = $view->filter->view === 'workbasket' ? [] : $this->findingStatus->projectList($view->findings, $jobs, $runs);
        $recordRecentView = !array_key_exists('page', $query) && $message === null && $error === null
            && $viewQuery !== ['scope' => 'active'];
        $csrfToken = fn (string $tokenId): string => $this->csrf->getToken($tokenId)->getValue();
        $csrfField = fn (string $tokenId): string => '<input type="hidden" name="_token" value="'.$escape($csrfToken($tokenId)).'">';
        $inventoryBoardAvailable = $this->contactWorklist?->available() ?? false;
        $inventoryContactToken = $inventoryBoardAvailable ? $csrfToken('contact_worklist') : '';
        $inventoryResearchAvailable = $this->contactResearch?->available() ?? false;
        $inventoryExportToken = $csrfToken('inventory_export');
        $batchToken = $csrfToken(FindingBatchController::CSRF_TOKEN_ID);
        $inventoryStages = $this->stages?->available() ?? false;
        $inventoryCribrum = $this->findingAnalysisSuggestions?->configured() ?? false;
        $batchLimit = $this->settings->getInventoryBatchLimit();
        return StudioView::response('inventory', get_defined_vars());
    }

    #[Route(path: '/statistics', name: 'studio_statistics', methods: ['GET'])]
    public function statistics(Request $request): Response
    {
        try {
            $view = $this->statistics->get($request->query->all());
        } catch (\InvalidArgumentException $exception) {
            return $this->errorPage->render($request, Response::HTTP_BAD_REQUEST, $exception->getMessage(), '/statistics', 'Statistikfilter zurücksetzen');
        }
        $followUpStats = $this->followUpStatistics->get($view['filters']['tld'] ?? '');
        $gmailFeedbackStats = $this->gmailFollowUps->stats();
        $isFirstStart = $this->findings->count([]) === 0;
        $languageReturnPath = $request->getRequestUri();
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $this->i18nVariables($locale, $t, $formatTime, $formatDate, $formatNumber, $i18nJson);
        return StudioView::response('statistics', get_defined_vars());
    }

    #[Route(path: '/errors', name: 'studio_errors', methods: ['GET'])]
    public function errors(Request $request): Response
    {
        try {
            $problems = $this->problems->get($request->query->all());
        } catch (\InvalidArgumentException $exception) {
            return $this->errorPage->render($request, Response::HTTP_BAD_REQUEST, $exception->getMessage(), '/errors', 'Filter zurücksetzen');
        }
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $this->i18nVariables($locale, $t, $formatTime, $formatDate, $formatNumber, $i18nJson);
        $languageReturnPath = $request->getRequestUri();
        $csrfToken = $this->csrf->getToken('missing_image_recovery')->getValue();
        return StudioView::response('errors', get_defined_vars());
    }

    #[Route(path: '/studio/statistics', name: 'studio_statistics_alias', methods: ['GET'])]
    public function canonicalStatistics(Request $request): RedirectResponse
    {
        return $this->redirectWithQuery('/statistics', $request);
    }

    #[Route(path: '/studio/findings', name: 'studio_findings_alias', methods: ['GET'])]
    public function canonicalInventory(Request $request): RedirectResponse
    {
        return $this->redirectWithQuery('/findings', $request);
    }

    #[Route(path: '/studio/findings/{id}', name: 'studio_finding_alias', methods: ['GET'])]
    public function canonicalFinding(string $id, Request $request): RedirectResponse
    {
        return $this->redirectWithQuery('/findings/'.rawurlencode($id), $request);
    }

    #[Route(path: '/findings/{id}', name: 'studio_finding_show', methods: ['GET'])]
    public function finding(string $id, Request $request): Response
    {
        $finding = Uuid::isValid($id) ? $this->findings->find($id) : null;
        if (!$finding instanceof Finding) {
            return $this->errorPage->render($request, Response::HTTP_NOT_FOUND, 'Fall nicht gefunden.');
        }
        if (($request->query->all()['inventory_note'] ?? null) === '1' && $request->getPreferredFormat() === 'json') {
            return new JsonResponse([
                'notes' => $finding->getPrivateNotes() ?? '',
                'token' => $this->csrf->getToken('finding_notes_'.$id)->getValue(),
            ], headers: ['Cache-Control' => 'no-store']);
        }

        return $this->renderFinding($id, $request, $request->query->all());
    }

    public function renderFindingFormError(string $id, Request $request, string $form, \Throwable $exception): Response
    {
        $input = $request->request->all();
        $tab = match ($form) {
            'contact-manual', 'contact-suggestion' => 'contacts',
            'activity', 'reminder', 'reminder-complete', 'disclosure', 'gmail-follow-up' => 'disclosure',
            default => null,
        };
        if (!$exception instanceof FindingFormException) {
            $this->logger->error('Finding form failed: {exception}', ['exception' => $exception]);

            return $this->errorPage->render($request, Response::HTTP_INTERNAL_SERVER_ERROR, 'Die Änderung am Fall konnte nicht gespeichert werden.',
                $this->navigation->findingReturnPath($id, $input, $tab), 'Zurück zum Fall');
        }

        return $this->renderFinding($id, $request, ['return_to' => $input['return_to'] ?? null, 'tab' => $tab], [
            'form' => $form,
            'message' => $this->i18n->trans($exception->getMessage()),
            'field' => $exception->field,
            'conflict' => $exception->conflict,
            'draft' => array_filter($input, is_string(...)),
        ], $exception->conflict ? Response::HTTP_CONFLICT : Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /** @param array{form: string, message: string, field: ?string, conflict: bool, draft: array<string, string>}|null $formError */
    private function renderFinding(string $id, Request $request, array $query, ?array $formError = null, int $status = Response::HTTP_OK): Response
    {
        $view = $this->findingDetail->get($id);
        $i18n = $this->i18n;
        $readFinding = $this->findingReads->findOneById($id);
        $status4 = $readFinding === null ? [] : $this->findingStatus->projectList(
            [$readFinding],
            $this->screenshotJobs,
            $this->retestRuns,
        )[$id];
        $errorLeadProposals = $this->errorLeads?->open($view->finding) ?? [];
        $findingAnalysis = $this->findingAnalyses?->view($view->finding);
        $findingAnalysisAiReady = !empty($findingAnalysis['aiAvailable']) && $this->findingAnalysisSuggestions?->configured();
        $reportProjection = $this->reportProjections?->current($view->finding);
        $reportProjectionCurrent = $this->reportProjections?->isCurrent($view->finding);
        $cribrumClaims = $this->cribrumClaims?->readClaims($view->finding) ?? [];
        $reportEvidence = $this->reportProjections?->evidence($view->finding) ?? [];
        $reportProofCandidates = $this->reportProjections?->workerProofCandidates($view->finding) ?? [];
        $reportHistory = $this->reportProjections?->history($view->finding) ?? [];
        $reviewContextToken = $this->reviewQueue->contextToken($id, $this->reviewQueue->fingerprint($id));
        $workState = $this->followUp->state($view->finding);
        $workHistory = $this->followUp->history($view->finding);
        $contactProviders = $this->contacts->providers();
        $contactProviderOptions = $this->contacts->providerOptions($view->finding);
        $contactHistory = $this->contacts->history($view->finding);
        $contactResearchAvailable = $this->contactResearch?->available() ?? false;
        $worklistAvailable = $this->contactWorklist?->available() ?? false;
        $reviewContactBoard = $worklistAvailable && $this->settings->getBool('review.contact_board');
        $reviewStageTarget = $this->contactHandoff?->stageDefault($view->finding);
        $onContactList = $worklistAvailable && $this->contactWorklist->contains($id);
        $contactListPage = $onContactList ? $this->contactWorklist->pageOf($id) : 1;
        $contactResearchJobs = $this->contactResearch?->history($view->finding) ?? [];
        $contactRoute = $this->contactRoutes->state($view->finding);
        $disclosureRecord = $this->disclosureRecords->state($view->finding);
        try {
            $comparison = $this->comparison->get($view, $query);
        } catch (\InvalidArgumentException $exception) {
            return $this->errorPage->render($request, Response::HTTP_BAD_REQUEST, $exception->getMessage(),
                $this->navigation->findingReturnPath($id, $query), 'Zurück zum Fall');
        }
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $this->i18nVariables($locale, $t, $formatTime, $formatDate, $formatNumber, $i18nJson);
        $csrfField = fn (string $tokenId): string => '<input type="hidden" name="_token" value="'.$escape($this->csrf->getToken($tokenId)->getValue()).'">';
        $message = is_string($query['message'] ?? null) ? $query['message'] : null;
        $error = is_string($query['error'] ?? null) ? $query['error'] : null;

        $returnPath = $this->navigation->listReturnPath($query['return_to'] ?? null);
        $caseTabs = FindingNavigation::CASE_TABS;
        $requestedTab = $query['tab'] ?? null;
        $activeTab = is_string($requestedTab) && isset($caseTabs[$requestedTab])
            ? $requestedTab
            : (isset($query['compare_before']) || isset($query['compare_after']) ? 'evidence' : 'overview');
        $manualSql = $this->cribrumSelection?->manualOptions($view->finding, FindingClaim::SQL_SUSPICION);
        // Legacy fragments select panels in the browser. Render their data even without a tab query.
        $gmailTracking = $this->gmailFollowUps->forFinding($id);
        $contactRun = $this->disclosureStages->current($id);
        $contactOverrideRevision = ($contactRun['reason'] ?? null) === 'operator_contacted'
            ? $this->disclosureStages->contactOverrideRevision($id) : null;
        $contactChoice = ($contactRun['finding_id'] ?? null) === $id ? ($contactRun['details']['contactChoice'] ?? null) : null;
        $findingPath = '/findings/'.$id;
        $tabParameters = array_filter(['return_to' => $returnPath]);
        $comparisonParameters = array_intersect_key($query, array_flip(['compare_before', 'compare_after']));
        $tabUrl = static fn (string $tab): string => $findingPath.'?'.http_build_query(
            ['tab' => $tab] + $tabParameters + ($tab === 'evidence' ? $comparisonParameters : []),
            '',
            '&',
            PHP_QUERY_RFC3986,
        );
        $contactResearchRefresh = $this->navigation->findingReturnPath($id, $query).'#kontakte';
        $diagnosticsUrl = $findingPath.'/diagnostics'
            .($returnPath === null ? '' : '?'.http_build_query(['return_to' => $returnPath], '', '&', PHP_QUERY_RFC3986));
        $languageReturnPath = $formError === null ? $request->getRequestUri() : $tabUrl($activeTab);
        $poc = $view->finding->getPocUrl();
        $canInteractiveReview = !$workState['checksBlocked'] && !$view->finding->isDiscarded()
            && \App\Service\ValidationService::findingBrowserUrlMatches($poc, $view->finding->getDomain()->getHostname());

        return StudioView::response('finding', get_defined_vars(), $status);
    }

    private function intakeHelpDialogExample(string $marker): string
    {
        return 'alert('.json_encode($marker, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE).')';
    }

    private function redirectWithQuery(string $path, Request $request): RedirectResponse
    {
        $query = $request->getQueryString();

        return new RedirectResponse($path.($query === null ? '' : '?'.$query), Response::HTTP_PERMANENTLY_REDIRECT);
    }

    private function i18nVariables(
        ?string &$locale,
        mixed &$t,
        mixed &$formatTime,
        mixed &$formatDate,
        mixed &$formatNumber,
        ?string &$i18nJson,
    ): void {
        $locale = $this->i18n->locale();
        $t = fn (string $key, array $parameters = []): string => $this->i18n->trans($key, $parameters);
        $formatTime = fn (?\DateTimeInterface $at, bool $withSeconds = false): string => $this->i18n->formatDateTime($at, $withSeconds);
        $formatDate = fn (\DateTimeInterface|string $date): string => $this->i18n->formatDate($date);
        $formatNumber = fn (int|float $value, int $decimals = 0): string => $this->i18n->formatNumber($value, $decimals);
        $i18nJson = $this->i18n->browserCatalogJson();
    }
}
