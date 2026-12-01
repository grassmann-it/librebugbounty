<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Finding;
use App\Repository\FindingRepository;
use App\Service\{ContactWorkflowRules, DisclosureBudget, DisclosureStageOverview, DisclosureStageQueue, FindingFormException, SettingsService, StudioView, UiTranslator};
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\{JsonResponse, RedirectResponse, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};
use Symfony\Component\Uid\Uuid;

final class DisclosureStageController
{
    public function __construct(
        private readonly DisclosureStageQueue $stages,
        private readonly ContactWorkflowRules $rules,
        private readonly FindingRepository $findings,
        private readonly SettingsService $settings,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly UiTranslator $i18n,
        private readonly DisclosureBudget $budgets,
    ) {}

    #[Route(DisclosureStageOverview::PATH, name: 'disclosure_workflow', methods: ['GET'])]
    public function index(Request $request, DisclosureStageOverview $overview): Response
    {
        $query = $request->query->all();
        $choice = static fn (string $key, array $choices, string $default = '') =>
            in_array($query[$key] ?? null, $choices, true) ? $query[$key] : $default;
        $segment = $choice('stage', DisclosureStageOverview::SEGMENTS, 'research');
        $tld = $choice('tld', DisclosureStageOverview::TLDS);
        $state = $choice('state', DisclosureStageOverview::STATES);
        $type = is_string($query['type'] ?? null) ? mb_substr($query['type'], 0, 32) : '';
        $page = is_scalar($query['page'] ?? null) ? max(1, (int) $query['page']) : 1;
        $sort = $choice('sort', ['cost']);
        $dir = $sort === 'cost' ? $choice('dir', ['asc', 'desc'], 'desc') : null;
        $runId = is_string($query['run'] ?? null) && Uuid::isValid($query['run']) ? $query['run'] : null;
        $view = $overview->page($segment, $tld, $type, $state, $page, $sort, $dir ?? 'asc', $runId);
        $segment = $view['segment'];
        $gmailAccount = $segment === 'gmail' ? $this->stages->gmailBatchAccount() : null;
        $sortQuery = $query;
        unset($sortQuery['page'], $sortQuery['sort'], $sortQuery['dir']);
        if ($dir !== 'asc') $sortQuery += ['sort' => 'cost', 'dir' => $dir === 'desc' ? 'asc' : 'desc'];
        $costSortUrl = DisclosureStageOverview::PATH.($sortQuery ? '?'.http_build_query($sortQuery, '', '&', PHP_QUERY_RFC3986) : '');
        $url = static fn (string $stage, int $page = 1) => DisclosureStageOverview::PATH.'?'.http_build_query(
            array_filter(['stage'=>$stage, 'tld'=>$tld, 'type'=>$type, 'state'=>$state, 'page'=>$page > 1 ? $page : null,
                'sort'=>$sort, 'dir'=>$dir],
                static fn ($value) => $value !== '' && $value !== null),
            '', '&', PHP_QUERY_RFC3986,
        );
        $back = $url($segment, $view['page']).($runId === null ? '' : '&run='.rawurlencode($runId));
        $results = $request->getSession()->getFlashBag()->get('disclosure_workflow');
        $stageToken = $this->csrf->getToken(FindingBatchController::CSRF_TOKEN_ID)->getValue();
        $limit = $this->settings->getInventoryBatchLimit();
        $languageReturnPath = $request->getRequestUri();
        $locale = $this->i18n->locale();
        $t = $this->i18n->trans(...);
        $formatTime = $this->i18n->formatDateTime(...);
        $formatNumber = $this->i18n->formatNumber(...);
        $formatUsd = $this->i18n->formatUsd(...);
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return StudioView::response('disclosure-workflow', get_defined_vars());
    }

    #[Route('/findings/{id}/contact-override', name: 'stages_case_contact_override', methods: ['POST'])]
    public function contactOverride(string $id, Request $request): Response
    {
        $token = $request->request->getString('_token');
        if (!Uuid::isValid($id) || !$this->csrf->isTokenValid(new CsrfToken('finding_contact_override_'.$id, $token))) {
            return $this->error('csrf', 403);
        }
        $query = ['tab'=>'disclosure'];
        try {
            if ($request->request->getString('confirm') !== '1') throw new \DomainException('confirm_contact_override');
            $this->stages->overrideContact($id, $request->request->getString('revision'));
            $query['message'] = $this->i18n->trans('stages.contact_overridden');
        } catch (\DomainException $error) {
            $query['error'] = $this->i18n->trans('stages.'.$error->getMessage());
        }
        return new RedirectResponse('/findings/'.rawurlencode($id).'?'.http_build_query($query), 303);
    }

    #[Route('/stages/enqueue', name: 'stages_enqueue', defaults: ['operation'=>'enqueue'], methods: ['POST'])]
    #[Route('/stages/advance', name: 'stages_advance', defaults: ['operation'=>'advance'], methods: ['POST'])]
    #[Route('/stages/hold', name: 'stages_hold', defaults: ['operation'=>'hold'], methods: ['POST'])]
    #[Route('/stages/defer', name: 'stages_defer', defaults: ['operation'=>'defer'], methods: ['POST'])]
    #[Route('/stages/resume', name: 'stages_resume', defaults: ['operation'=>'resume'], methods: ['POST'])]
    #[Route('/stages/contact', name: 'stages_contact', defaults: ['operation'=>'contact'], methods: ['POST'])]
    #[Route('/gmail/batch', name: 'stages_gmail_batch', defaults: ['operation'=>'gmail'], methods: ['POST'])]
    #[Route('/stages/feedback', name: 'stages_feedback', defaults: ['operation'=>'feedback'], methods: ['POST'])]
    public function run(Request $request, string $operation): Response
    {
        try {
            $input = $request->getPayload()->all();
        } catch (JsonException) {
            return $this->error('target_invalid', 400);
        }
        $token = $input['_token'] ?? null;
        if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken(FindingBatchController::CSRF_TOKEN_ID, $token))) {
            return $this->error('csrf', 403);
        }
        $board = ($input['_board'] ?? null) === '1';
        $revisions = [];
        if ($board) {
            $selection = $input['selection'] ?? null;
            if (!is_array($selection) || !array_is_list($selection) || count($selection) > $this->settings->getInventoryBatchLimit()) {
                return $this->boardResult($request, $input, [$this->outcome('', 'failed', 'target_invalid')]);
            }
            foreach ($selection as $value) {
                if (!is_string($value) || !preg_match('/^([0-9a-f-]{36}):([0-9a-f]{64})$/D', $value, $parts)) {
                    return $this->boardResult($request, $input, [$this->outcome('', 'failed', 'run_changed')]);
                }
                $revisions[$parts[1]] = $parts[2];
            }
        }
        $ids = $board ? array_keys($revisions) : ($input['ids'] ?? (isset($input['id']) ? [$input['id']] : []));
        $target = $board && !in_array($operation, ['enqueue', 'advance'], true) ? null : ($input['target'] ?? null);
        $contactAdvance = !$board && $operation === 'advance';
        if ($contactAdvance) $revisions = is_array($input['revisions'] ?? null) ? $input['revisions'] : [];
        $feedback = $input['feedback'] ?? null;
        $expectedAccount = $operation === 'gmail' ? ($input['expectedAccount'] ?? null) : null;
        if (in_array($operation, ['contact', 'defer', 'resume'], true) && !$board) return $this->error('target_invalid', 400);
        if (!is_array($ids) || !array_is_list($ids) || !$ids || count($ids) > $this->settings->getInventoryBatchLimit()
            || ($target !== null && !in_array($target, [1,2,3,4,5,'1','2','3','4','5'], true))
            || ($operation === 'feedback' && !in_array($feedback, DisclosureStageQueue::DRAFT_FEEDBACK, true))
            || ($operation === 'contact' && count($ids) !== 1)
            || (($operation === 'enqueue' || $contactAdvance) && $target === null)) {
            return $board ? $this->boardResult($request, $input, [$this->outcome('', 'failed', 'target_invalid')])
                : $this->error('target_invalid', 400);
        }
        if (!$this->stages->available()) return $this->error('unavailable', 503);
        if ($operation === 'gmail' && (!is_string($expectedAccount) || $expectedAccount !== $this->stages->gmailBatchAccount())) {
            return $board ? $this->boardResult($request, $input, [$this->outcome('', 'failed', 'gmail_account_changed')])
                : $this->error('gmail_account_changed', 409);
        }

        $amount = $input['budget'] ?? '';
        try {
            $budget = $amount === '' ? null : DisclosureBudget::parse($amount);
        } catch (\DomainException) {
            return $board ? $this->boardResult($request, $input, [$this->outcome('', 'failed', 'budget_invalid')])
                : $this->error('budget_invalid', 400);
        }
        $queueBudget = $operation === 'enqueue' ? $this->budgets->create($budget) : null;
        $results = [];
        foreach ($ids as $id) {
            if (!is_string($id) || !Uuid::isValid($id)) {
                $results[] = $this->outcome(is_string($id) ? substr($id, 0, 36) : '', 'failed', 'case_missing');
                continue;
            }
            try {
                if ($contactAdvance && (!is_string($revisions[$id] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $revisions[$id]))) {
                    throw new \DomainException('run_changed');
                }
                if ($operation === 'enqueue') {
                    $finding = $this->findings->find($id);
                    if (!$finding instanceof Finding) throw new \DomainException('case_missing');
                    $rule = $this->rules->stagedRule($finding, 'manual', false);
                    $run = $this->stages->enqueue($finding, (int)$target, $rule, $queueBudget);
                } elseif ($operation === 'feedback') {
                    $run = $this->stages->feedback($id, $feedback);
                } elseif ($operation === 'contact') {
                    $run = $this->stages->chooseContact($id, $revisions[$id], $input);
                } else {
                    $run = $this->stages->change($id, $operation, $target === null ? null : (int)$target,
                        budget: $operation === 'advance' ? $budget : null, revision: $revisions[$id] ?? null,
                        expectedAccount: $expectedAccount);
                }
                $reason = $operation === 'contact' ? 'contact_saved' : ($run['reason'] ?? $run['state']);
                $results[] = $this->outcome($id, 'applied', $reason) + [
                    'stage'=>$run['stage'],'target'=>$run['target'],'state'=>$run['state'],
                    'coverage'=>$run['details']['coverage'], 'link'=>DisclosureStageQueue::reasonLink($run['reason']),
                ];
            } catch (FindingFormException $error) {
                $results[] = ['id' => $id, 'status' => 'failed', 'message' => $this->i18n->trans($error->getMessage())];
            } catch (\DomainException|\InvalidArgumentException $error) {
                $results[] = $this->outcome($id, 'failed', $error instanceof \DomainException ? $error->getMessage() : 'case_ineligible');
            }
        }

        if ($queueBudget !== null) $this->budgets->discardUnused($queueBudget);
        return $board ? $this->boardResult($request, $input, $results) : $this->response(['results'=>$results]);
    }

    private function boardResult(Request $request, array $input, array $results): RedirectResponse
    {
        $back = DisclosureStageOverview::returnPath($input['_return'] ?? null) ?? DisclosureStageOverview::PATH;
        foreach ($results as &$result) {
            $result['host'] = Uuid::isValid($result['id']) ? $this->findings->find($result['id'])?->getDomain()->getHostname() : null;
        }
        unset($result);
        $request->getSession()->getFlashBag()->set('disclosure_workflow', $results);
        return new RedirectResponse($back.'#workflow-results', 303, ['Cache-Control' => 'no-store']);
    }

    private function outcome(string $id, string $status, string $reason): array
    {
        return ['id'=>$id,'status'=>$status,'reason'=>$reason,'message'=>$this->i18n->trans('stages.'.$reason)];
    }

    private function error(string $reason, int $status): JsonResponse
    {
        return $this->response(['error'=>$this->outcome('', 'failed', $reason)], $status);
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control'=>'no-store','X-Content-Type-Options'=>'nosniff']);
    }
}
