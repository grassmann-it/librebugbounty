<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Finding;
use App\Repository\FindingRepository;
use App\Service\{ContactWorklist, DisclosureStageOverview, EmailPreparationException, ModelRouteOverview, ReportRoundAdapter, ReportRoundCatalog, ReportRoundService, SettingsService, UiTranslator};
use App\Service\StudioView;
use App\Service\{ReportRoundBillingIssue, ReportWritingStyle};
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\{RedirectResponse, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};
use Symfony\Component\Uid\Uuid;

final class ReportRoundController
{
    private const MIN_FORM_BYTES = 32768;
    private const MAX_FORM_BYTES = 1048576;

    public function __construct(private readonly ReportRoundService $rounds, private readonly ReportRoundCatalog $catalog,
        private readonly ReportRoundAdapter $adapter, private readonly SettingsService $settings, private readonly FindingRepository $findings,
        private readonly CsrfTokenManagerInterface $csrf, private readonly UiTranslator $i18n,
        #[Autowire('%env(int:REPORT_ROUND_FORM_MAX_BYTES)%')] private readonly int $formMaxBytes,
        private readonly ?ReportWritingStyle $writingStyles = null) {}

    private function profiles(array $registry): array
    {
        $profiles = ['writer'=>[], 'reviewer'=>[]];
        $ready = [];
        foreach ($registry['profiles'] as $id => $profile) {
            $ready[$profile['connectionId']] ??= $this->adapter->ready($profile);
            foreach ($profile['roles'] as $role) {
                $kind = $role === 'reviewer' ? 'review' : 'writer';
                $reason = ReportRoundCatalog::availability($profile, $ready[$profile['connectionId']], $registry['budget'], $kind);
                $profiles[$role][$id] = $profile + ['ready'=>$reason === 'ready', 'availability'=>$reason, 'estimate'=>ReportRoundCatalog::estimate($profile, $kind)];
            }
        }
        return $profiles;
    }

    #[Route('/ai', name: 'studio_ai_workspace', methods: ['GET'])]
    public function workspace(Request $request, ContactWorklist $worklist, ModelRouteOverview $overview): Response
    {
        $locale = $this->i18n->locale();
        $t = fn (string $key, array $args = []) => $this->i18n->trans($key, $args);
        $filter = $request->query->getString('filter', 'open');
        $page = max(1, min(100000, $request->query->getInt('page', 1)));
        $available = $this->rounds->available();
        if (!in_array($filter, ['open','ready','issues','closed','all'], true)) return new Response('Unknown view.', 400);
        try {
            $matrix = $overview->matrix($overview->configuration());
        } catch (\Throwable) {
            $matrix = ModelRouteOverview::unavailableMatrix();
        }
        $boardAvailable = $worklist->available();
        $queueCases = $boardAvailable ? $worklist->page(1, 5)['rows'] : [];
        $view = $available ? $this->rounds->workspace($filter, $page) : ['rows'=>[], 'next'=>false];
        $languageReturnPath = $request->getRequestUri();
        $formatDate = fn (int $timestamp) => $this->i18n->formatDateTime(new \DateTimeImmutable('@'.$timestamp));
        return StudioView::response('ai-workspace', get_defined_vars());
    }

    #[Route('/findings/{id}/report-rounds', name: 'finding_report_rounds', methods: ['GET','POST'])]
    public function finding(string $id, Request $request): Response
    {
        $finding = Uuid::isValid($id) ? $this->findings->find($id) : null;
        if (!$finding instanceof Finding) return new Response('Case unavailable.', 404, ['Cache-Control' => 'no-store']);
        return $this->page($request, $finding);
    }

    private function page(Request $request, Finding $finding): Response
    {
        $scope = 'report_round_'.$finding->getId();
        $path = '/findings/'.$finding->getId().'/report-rounds';
        $error = null;
        $billingError = null;
        $status = 200;
        $registry = null;
        $source = $details = null;
        $history = $profiles = $defaults = [];
        $submittedEdit = [];
        $editTarget = null;
        $editTooLarge = false;
        $catalogHash = '';
        $locale = $this->i18n->locale();
        $query = $request->query->all();
        $requestedLanguage = in_array($query['lang'] ?? null, ['de', 'en'], true) ? $query['lang'] : null;
        $language = $requestedLanguage ?? $locale;
        $workflowReturn = DisclosureStageOverview::returnPath($query['return'] ?? null);
        $available = $this->rounds->available();
        $isPost = $request->isMethod('POST');
        try {
            if ($isPost) {
                $params = $request->request;
                if (!$this->csrf->isTokenValid(new CsrfToken($scope, $params->getString('_token')))) return new Response('Invalid form token.', 403, ['Cache-Control' => 'no-store']);
                $action = $params->getString('action');
                if ($action === 'edit') {
                    $editTarget = $params->getString('target');
                    $submittedEdit = array_filter($params->all('edit'), 'is_string');
                }
                $formLimit = max(self::MIN_FORM_BYTES, min(self::MAX_FORM_BYTES, $this->formMaxBytes));
                $formTooLarge = strlen($request->getContent()) > $formLimit;
                $editTooLarge = $formTooLarge && $action === 'edit';
            }
            $registry = $this->catalog->withCli($this->catalog->read());
            $catalogHash = hash('sha256', ReportRoundCatalog::json($registry));
            $profiles = $this->profiles($registry);
            foreach (['writer','reviewer'] as $role) $defaults[$role] = $this->settings->getString('ai.round.'.$role, 'dry-run');
            if ($isPost) {
                if ($formTooLarge) {
                    throw new \DomainException($this->i18n->trans(
                        $editTooLarge ? 'report_round.edit_too_large' : 'report_round.form_too_large', ['limit'=>$formLimit],
                    ));
                }
                if (!$available) throw new \DomainException('Apply the report-round migration first.');
                $id = $params->getString('round');
                $live = $params->getString('live') === '1';
                $quote = $params->getString('catalog');
                $style = $this->writingStyles?->grant($params->getString('writingStyle'));
                if ($action === 'start') {
                    $id = $this->rounds->start($finding, $id, $params->getString('language'), $params->getString('basis'),
                        $params->all('writers'), $params->getString('reviewer') ?: null, $params->getString('revise') === '1', $live, $quote, writingStyle: $style);
                } else {
                    $this->rounds->act($finding, $id, $action, $params->getString('profile'), $params->getString('target') ?: null,
                        $params->getString('feedback') ?: null, $params->all('edit'), $live, $quote, $style,
                        confirmedQueued: filter_var($params->all()['confirm_cancel_queued'] ?? null, FILTER_VALIDATE_INT) ?: 0);
                }
                $redirectQuery = http_build_query(['round'=>$id, 'lang'=>$requestedLanguage, 'return'=>$workflowReturn], '', '&', PHP_QUERY_RFC3986);
                return new RedirectResponse($path.'?'.$redirectQuery, 303);
            }
        } catch (ReportRoundBillingIssue $e) {
            $billingError = $e->notice();
            $status = 409;
        } catch (\DomainException|EmailPreparationException $e) {
            $error = $this->i18n->trans($e->getMessage());
            $status = $request->isMethod('POST') ? 409 : 200;
        } catch (\Throwable) {
            $error = 'The report configuration or data could not be read. Reload the page.';
            $status = 503;
        }
        if ($finding && $available) {
            try {
                $history = $this->rounds->history($finding->getId());
                $chosen = $request->query->getString('round', $history[0]['id'] ?? '');
                $posted = $request->request->all()['round'] ?? null;
                if ($posted && in_array($posted, array_column($history, 'id'), true)) $chosen = $posted;
                if ($chosen !== '') $details = $this->rounds->details($finding, $chosen);
                $source = $this->rounds->basis($finding, $language);
            } catch (\DomainException|EmailPreparationException $e) {
                $error ??= $e->getMessage();
            } catch (\Throwable) {
                $error ??= 'The current report basis could not be verified.';
                $status = 503;
            }
        }
        $styleChoices = $this->writingStyles?->choices() ?? [];
        $emailHandoff = null;
        if ($finding && $details && $details['current'] && in_array($details['round']['state'], ['open', 'accepted'], true)) {
            try {
                $roundBasis = json_decode($details['round']['basis'], true, flags: JSON_THROW_ON_ERROR);
                if (isset($roundBasis['emailContact']['destination'])) {
                    $emailHandoff = ['recipient' => $roundBasis['emailContact']['destination'],
                        'contactBasis' => $details['round']['basis_hash']];
                } else {
                    $mailBasis = $this->rounds->basis($finding, $roundBasis['configuredLanguage'] ?? $roundBasis['language'], true);
                    if ($mailBasis['basis']['language'] === $roundBasis['language']) {
                        $emailHandoff = ['recipient' => $mailBasis['basis']['emailContact']['destination'],
                            'contactBasis' => $mailBasis['hash']];
                    }
                }
            } catch (EmailPreparationException) {
                // Choosing a recipient is optional for report-only rounds.
            }
        }
        $token = $this->csrf->getToken($scope)->getValue();
        $t = fn (string $key, array $args = []) => $this->i18n->trans($key, $args);
        $languageReturnPath = $request->getRequestUri();
        return StudioView::response('report-rounds', get_defined_vars(), $status);
    }
}
