<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\{CaseEmailQueue, ContactBoardBatch, ContactResearchCooldown, ContactWorkflowRules, ContactWorklist, DisclosureStageQueue, EmailPreparationException, HunterContactProvider, ReportRoundBillingIssue, ReportWritingStyle, UiTranslator};
use App\Service\StudioView;
use Symfony\Component\HttpFoundation\{JsonResponse, RedirectResponse, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};
use Symfony\Component\Uid\Uuid;

final class ContactWorklistController
{
    #[Route('/ai/contact-queue', name: 'contact_worklist', methods: ['GET','POST'])]
    public function page(Request $request, ContactWorklist $list, CaseEmailQueue $emails, HunterContactProvider $hunter,
        ContactBoardBatch $batch, ContactWorkflowRules $rules, CsrfTokenManagerInterface $csrf, UiTranslator $i18n,
        ?ReportWritingStyle $writingStyles = null, ?DisclosureStageQueue $stages = null): Response
    {
        $locale = $i18n->locale();
        $tr = static fn (string $de, string $en) => $locale === 'de' ? $de : $en;
        $available = $list->available();
        if ($request->isMethod('POST') && $request->getPreferredFormat() === 'json'
            && ($request->request->all()['action'] ?? null) === 'add') {
            $fields = $request->request;
            if (!$csrf->isTokenValid(new CsrfToken('contact_worklist', $fields->getString('_token')))) {
                return $this->addResponse($i18n, 'unavailable', 'Ungültiges Formular. Bitte neu laden.', 403);
            }
            if (!$available) {
                return $this->addResponse($i18n, 'unavailable', 'Kontaktboard ist nicht verfügbar.', 503);
            }
            $id = $fields->getString('finding');
            if (!Uuid::isValid($id)) {
                return $this->addResponse($i18n, 'unavailable', 'Fall nicht gefunden.', 422);
            }
            return match ($list->addResult($id)) {
                'added' => $this->addResponse($i18n, 'added', 'Ins Kontaktboard aufgenommen.'),
                'present' => $this->addResponse($i18n, 'present', 'Bereits im Kontaktboard.'),
                default => $this->addResponse($i18n, 'unavailable', 'Dieser Fall ist für den Erstkontakt nicht mehr verfügbar.', 409),
            };
        }
        $requestedView = $request->query->getString('view');
        $showBoard = !in_array($requestedView, ['list','items'], true);
        $page = max(1, min(100000, $request->query->getInt('page', 1)));
        $batchResults = [];
        $error = null;
        $billingError = null;
        $httpStatus = 200;
        if ($request->isMethod('POST')) {
            $fields = $request->request;
            if (!$csrf->isTokenValid(new CsrfToken('contact_worklist', $fields->getString('_token')))) {
                return new Response($tr('Ungültiges Formular.', 'Invalid form.'), 403, ['Cache-Control'=>'no-store']);
            }
            $id = trim($fields->getString('finding'));
            $action = $fields->getString('action');
            if (!$available) {
                $httpStatus = 503;
            } elseif (in_array($action, ['batch_research','batch_drafts','batch_prepare','batch_rules'], true)) {
                try {
                    $ids = $fields->all('ids');
                    $cases = $fields->all('cases');
                    $options = [];
                    foreach (['mode','language','profile','catalog','hunter_consent','web_consent','web_revision','live'] as $name) $options[$name] = $fields->getString($name);
                    if (in_array($action, ['batch_drafts','batch_prepare'], true)) {
                        $options['approvedWritingStyle'] = $writingStyles?->grant($fields->getString('writingStyle'));
                    }
                    $results = $action === 'batch_rules' ? $rules->applyManual($ids,$cases,$fields->getString('rules_revision'))
                        : $batch->run(substr($action, strlen('batch_')), $ids, $cases, $options);
                    foreach ($results as $key=>&$result) {
                        $result['hostname'] = is_string($cases[$key]['hostname'] ?? null) ? substr($cases[$key]['hostname'], 0, 253) : '';
                    }
                    unset($result);
                    $receipt = bin2hex(random_bytes(12));
                    $recent = $request->getSession()->get('contact.batch_results', []);
                    $recent[$receipt] = $results;
                    $request->getSession()->set('contact.batch_results', array_slice($recent,-5,null,true));
                    return new RedirectResponse('/ai/contact-queue?page='.$page.'&result='.$receipt, 303);
                } catch (\LogicException|EmailPreparationException $e) {
                    $httpStatus = 409;
                    $error = $i18n->trans($e->getMessage());
                }
            } elseif (!Uuid::isValid($id) || !in_array($action, ['add','remove','research','hunter','add_research','contact','draft','use_draft'], true)) {
                $httpStatus = 422;
                $error = $tr('Bitte eine gültige Fall-ID und Aktion wählen.', 'Choose a valid case ID and action.');
            } else {
                try {
                    switch ($action) {
                        case 'remove':
                            $list->remove($id);
                            return new RedirectResponse('/ai/contact-queue', 303);
                        case 'add':
                            if (!$list->add($id)) throw new \DomainException('Dieser Fall ist für den Erstkontakt nicht mehr verfügbar.');
                            break;
                        case 'hunter':
                            $list->queueHunter($id, $fields->getString('hostname'), $fields->getString('binding'));
                            break;
                        case 'research':
                        case 'add_research':
                            $binding = $fields->getString('allow_hunter') === '1' ? $fields->getString('binding') : null;
                            $list->queueResearch($id, $fields->getString('hostname'), $binding, $action === 'add_research');
                            break;
                        default:
                            $input = [];
                            foreach (['binding','revision','attempt_id','contact_index','confirm_foreign_source','catalog','language','profile','live','snapshot','round','job'] as $name) {
                                $input[$name] = $fields->getString($name);
                            }
                            if (in_array($action, ['draft','guided_draft'], true)) {
                                $input['approvedWritingStyle'] = $writingStyles?->grant($fields->getString('writingStyle'));
                            }
                            $draftPath = $list->handoff($id, $input, $action);
                            if ($draftPath !== null) return new RedirectResponse($draftPath,303);
                    }
                    return new RedirectResponse('/ai/contact-queue?view=list&page='.$list->pageOf($id).'#case-'.$id, 303);
                } catch (ReportRoundBillingIssue $e) {
                    $httpStatus = 409;
                    $billingError = $e->notice();
                } catch (\LogicException|EmailPreparationException $e) {
                    $httpStatus = 409;
                    $error = match ($e->getMessage()) {
                        'Explicit external processing approval is required.' => $tr('Gib die Übermittlung und die angezeigten Kosten für dieses Modell frei.', $e->getMessage()),
                        'Model or cost configuration changed. Refresh the estimate.' => $tr('Modell oder Kosten wurden geändert. Prüfe die aktuelle Auswahl.', $e->getMessage()),
                        'Profile unavailable for this role.' => $tr('Dieses Modell ist für die Rolle nicht verfügbar.', $e->getMessage()),
                        default => $e instanceof ContactResearchCooldown ? $e->notice($i18n) : $i18n->trans($e->getMessage()),
                    };
                }
            }
        }
        if ($request->isMethod('GET') && $request->query->has('result')) {
            $recent = $request->getSession()->get('contact.batch_results', []);
            $batchResults = $recent[$request->query->getString('result')] ?? [];
        }
        $styleChoices = $available ? ($writingStyles?->choices() ?? []) : [];
        $rulesEnabled = (bool)array_filter($rules->rules(), static fn($r) => $r['enabled'] && $r['trigger']==='manual');
        $rulesRevision = $rulesEnabled ? $rules->revision() : '';
        $view = $available ? $list->page($page) : ['rows'=>[], 'next'=>false];
        $writers = $available ? $emails->writerChoices() : [];
        $hunterConfigured = $available && $hunter->configured();
        $webSettings = $available && $showBoard ? $batch->webSettings() : null;
        $activeJobs = $available ? $list->activeJobs() : [];
        $token = $csrf->getToken('contact_worklist')->getValue();
        $stageToken = $stages?->available() ? $csrf->getToken(FindingBatchController::CSRF_TOKEN_ID)->getValue() : null;
        $stageStatuses = $stages?->summaries(array_column($view['rows'], 'finding_id')) ?? [];
        $t = fn (string $key, array $params = []) => $i18n->trans($key, $params);
        $languageReturnPath = '/ai/contact-queue?page='.$page.($showBoard ? '' : '&view=list');
        $escape = static fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $partial = $request->isMethod('GET') && in_array($requestedView, ['board-items','items'],true);
        $templates = match (true) {
            $partial && $showBoard => ['contact-board', 'contact-worker-activity'],
            $partial => 'contact-work-items',
            default => 'contact-worklist',
        };
        return StudioView::response($templates, get_defined_vars(), $httpStatus);
    }

    private function addResponse(UiTranslator $i18n, string $result, string $message, int $status = 200): JsonResponse
    {
        return new JsonResponse(['result' => $result, 'message' => $i18n->trans($message)], $status, ['Cache-Control' => 'no-store']);
    }
}
