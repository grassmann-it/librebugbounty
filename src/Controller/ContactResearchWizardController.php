<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Finding;
use App\Repository\FindingRepository;
use App\Service\{CaseEmailQueue, ContactDiscoveryService, ContactResearchCooldown, ContactResearchQueue, ContactRouteService, ContactSourceEvidence, ContactWorklist, FindingWorkPolicy, ReportWritingStyle, UiTranslator};
use App\Service\StudioView;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\{RedirectResponse, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};
use Symfony\Component\Uid\Uuid;

final class ContactResearchWizardController
{
    private const SOURCES = ['security_txt','ai_web','hunter'];

    public function __construct(private readonly FindingRepository $findings, private readonly ContactWorklist $list,
        private readonly ContactResearchQueue $jobs, private readonly ContactDiscoveryService $discovery,
        private readonly ContactRouteService $routes, private readonly FindingWorkPolicy $policy,
        private readonly CaseEmailQueue $emails, private readonly ReportWritingStyle $writingStyle,
        private readonly Connection $db, private readonly CsrfTokenManagerInterface $csrf, private readonly UiTranslator $i18n) {}

    #[Route('/findings/{id}/contact-research', name: 'contact_research_wizard', methods: ['GET','POST'])]
    public function page(string $id, Request $request): Response
    {
        $headers = ['Cache-Control'=>'no-store'];
        $finding = Uuid::isValid($id) ? $this->findings->find($id) : null;
        if (!$finding instanceof Finding) return new Response($this->i18n->trans('Fall nicht gefunden.'), 404, $headers);
        $locale = $this->i18n->locale();
        $tr = static fn(string $de, string $en): string => $locale === 'de' ? $de : $en;
        $t = fn(string $s, array $args = []) => $this->i18n->trans($s,$args);
        $formatRetry = fn ($at): string => $this->i18n->formatDateTime($at, true);
        $recoveryCsrf = fn (string $tokenId): string => $this->csrf->getToken($tokenId)->getValue();
        $escape = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');
        $findingPath = '/findings/'.rawurlencode($id);
        $path = $findingPath.'/contact-research';
        $languageReturnPath = $request->getRequestUri();
        $source = $request->query->getString('source','security_txt');
        if (!in_array($source,self::SOURCES,true)) return new Response($tr('Unbekannte Quelle.','Unknown source.'),400,$headers);
        $next = $source === 'security_txt' ? $request->query->getString('next','none') : 'none';
        if (!in_array($next,['none','ai_web','hunter'],true)) return new Response($tr('Unbekannte Folgequelle.','Unknown follow-up source.'),400,$headers);
        $sourceLabels = ['security_txt'=>'security.txt','ai_web'=>$this->i18n->trans('Websuche'),'hunter'=>'Hunter.io'];
        $scope = 'contact_research_wizard_'.$id;
        $options = $this->discovery->providerOptions($finding);
        $available = $this->list->available();
        $hostname = strtolower(rtrim($finding->getDomain()->getHostname(),'.'));
        $researchHostname = $hostname;
        $binding = '';
        $blocked = null;
        try {
            if (!$available || !ContactWorklist::openForFirstContact($this->db,$id)) throw new \DomainException('Dieser Fall ist für den Erstkontakt nicht mehr verfügbar.');
            $this->policy->assertDiscoveryAllowed($finding);
            $binding = ContactDiscoveryService::bindingFor($this->db,$finding)['fingerprint'];
        } catch (\LogicException $exception) { $blocked = $t($exception->getMessage()); }

        $httpStatus = 200;
        $error = null;
        $state = $this->routes->state($finding);
        if ($request->isMethod('POST')) {
            $fields = $request->request;
            if (!$this->csrf->isTokenValid(new CsrfToken($scope,$fields->getString('_token')))) return new Response($t('Ungültiges Formular. Bitte lade die Seite neu.'),403,$headers);
            $intent = $fields->getString('action');
            try {
                if ($blocked !== null) throw new \DomainException($blocked);
                if (!hash_equals($hostname,$fields->getString('hostname')) || !hash_equals($binding,$fields->getString('binding'))) {
                    throw new \DomainException('Fall oder Domain wurden geändert. Bitte lade die Seite neu.');
                }
                if (in_array($intent,['select','guided_draft'],true)) {
                    [$attempt,$index] = array_pad(explode('/', $fields->getString('candidate'), 2),2,'');
                    $input = ['binding'=>$binding,'revision'=>$fields->getString('revision'),'attempt_id'=>$attempt,'contact_index'=>$index,
                        'confirm_foreign_source'=>$fields->getString('confirm_foreign_source')];
                    if ($intent === 'guided_draft') {
                        foreach (['snapshot','language','profile','reviewer','live','catalog'] as $name) $input[$name] = $fields->getString($name);
                        $input['approvedWritingStyle'] = $this->writingStyle->grant($fields->getString('writingStyle'));
                        $redirect = $this->list->handoff($id,$input,$intent);
                        return new RedirectResponse($redirect,303,$headers);
                    }
                    $this->db->transactional(function () use ($finding,$id,$binding,$input): void {
                        $this->db->executeStatement('UPDATE finding SET id=id WHERE id=?',[$id]);
                        $this->policy->assertDiscoveryAllowed($finding);
                        if (!ContactWorklist::openForFirstContact($this->db,$id)
                            || !hash_equals($binding, ContactDiscoveryService::bindingFor($this->db,$finding)['fingerprint'])) {
                            throw new \DomainException('Fall oder Domain wurden geändert. Bitte lade die Seite neu.');
                        }
                        $this->routes->save($finding,['mode'=>'suggestion']+$input);
                    });
                    return new RedirectResponse($path.'?source='.$source.'&saved=1#chosen-route',303,$headers);
                }
                if ($intent !== 'lookup') return new Response($tr('Unbekannte Aktion.','Unknown action.'),400,$headers);
                $fallback = $fields->getString('fallback','none');
                if ($fallback !== $next) {
                    throw new \DomainException($tr('Bitte einen gültigen Rechercheweg wählen.','Choose a valid research path.'));
                }
                $paid = $source === 'security_txt' ? $fallback : $source;
                if ($paid !== 'none') {
                    if ($fields->getString('consent_'.$paid) !== '1') {
                        throw new \DomainException($tr('Bitte die ausgewählte Quelle und ihre Kosten für diese Domain freigeben.',
                            'Approve the selected provider and its cost for this domain.'));
                    }
                    $option = $options[$paid] ?? [];
                    if (!($option['configured'] ?? false) || !($option['available'] ?? false) || !empty($option['blocked'])
                        || (empty($option['cached']) && ($option['reserved'] ?? 0) >= ($option['limit'] ?? PHP_INT_MAX))) {
                        throw new \DomainException($tr('Diese Quelle ist zurzeit nicht verfügbar. Prüfe Verbindung und laufende Aufträge.',
                            'This source is currently unavailable. Check the connection and pending jobs.'));
                    }
                }
                $accepted = $this->db->transactional(function () use ($finding,$id,$source,$hostname,$binding,$fallback,$fields): bool {
                    if (!$this->list->add($id)) throw new \DomainException('Dieser Fall ist für die Kontaktrecherche nicht verfügbar.');
                    if (!hash_equals($binding, ContactDiscoveryService::bindingFor($this->db,$finding)['fingerprint'])) {
                        throw new \DomainException('Fall oder Domain wurden geändert. Bitte lade die Seite neu.');
                    }
                    if ($source === 'ai_web' || $fallback === 'ai_web') {
                        $job = $this->jobs->enqueueWorklistWeb($finding,$hostname,$binding,true,$fields->getString('web_revision'));
                    } elseif ($source === 'hunter') {
                        $job = $this->jobs->enqueueWorklistHunter($finding,$hostname,$binding,false);
                    } else {
                        $job = $this->jobs->enqueueWorklist($finding,$hostname,$fallback === 'hunter' ? $binding : null);
                    }
                    return $this->jobs->activeForRequest($job);
                });
                return new RedirectResponse($path.'?'.http_build_query(['source'=>$source,'next'=>$fallback] + ($accepted ? ['queued'=>1] : ['reused'=>1])).'#lookup-results',303,$headers);
            } catch (ContactResearchCooldown $exception) {
                $httpStatus = 409;
                $error = $exception->notice($this->i18n);
            } catch (\LogicException $exception) {
                $httpStatus = 409;
                $error = $t($exception->getMessage());
            }
        }
        $token = $this->csrf->getToken($scope)->getValue();
        $jobs = $this->jobs->history($finding);
        $pending = array_filter($jobs, static fn ($job) => in_array($job['state'],['queued','running'],true));
        $history = $this->discovery->history($finding);
        $filter = [];
        foreach (['query','from','kind','verification','origin'] as $key) $filter[$key] = mb_substr(trim($request->query->getString($key)),0,150);
        $filtering = (bool)array_filter($filter, static fn($v) => $v !== '');
        $candidates = [];
        $total = 0;
        $hasHunter = false;
        $seen = [];
        foreach ($history as $attempt) {
            $result = $attempt['result'];
            if (!ContactRouteService::suggestionCurrent($result)) continue;
            foreach (($result['contacts'] ?? []) as $index=>$contact) {
                $provider = $attempt['provider'];
                $key = $provider.'|'.$contact['channel'].'|'.($contact['channel'] === 'email' ? strtolower($contact['value']) : $contact['value']);
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                ++$total;
                $hasHunter = $hasHunter || $provider === 'hunter';
                $hunter = $contact['hunter'] ?? [];
                $web = $contact['ai_web'] ?? [];
                $identity = implode(' ', array_filter([$contact['value'],$hunter['person'] ?? '',$hunter['department'] ?? '',
                    $hunter['position'] ?? '',$web['operator'] ?? '',$web['person'] ?? '',$web['role'] ?? '']));
                if (($filter['query'] !== '' && mb_stripos($identity,$filter['query']) === false)
                    || ($filter['from'] !== '' && $filter['from'] !== $provider)
                    || ($filter['kind'] !== '' && $filter['kind'] !== ($hunter['type'] ?? ''))
                    || ($filter['verification'] !== '' && $filter['verification'] !== ($hunter['verification'] ?? ''))
                    || ($filter['origin'] !== '' && $filter['origin'] !== ($hunter['provenance'] ?? ''))) continue;
                $evidence = ['provider'=>$provider,'source'=>$result['source'] ?? ''] + $contact;
                $candidates[] = ['provider'=>$provider,'attempt_id'=>$attempt['id'],'index'=>(int)$index,
                    'fetched_at'=>$attempt['fetched_at'],'evidence'=>$evidence,'contact'=>$contact,
                    'foreign_source'=>ContactSourceEvidence::hasForeign($evidence, $hostname)];
            }
        }
        $partial = $request->isMethod('GET') && $request->query->getString('view') === 'results';
        $hasEmail = (!$partial && ($state['selected']['channel'] ?? '') === 'email')
            || (!$state['selected'] && in_array('email',array_column(array_column($candidates,'contact'),'channel'),true));
        $draftSnapshot = $hasEmail && $blocked === null ? $this->list->draftSnapshot($id) : null;
        $draftChoices = $draftSnapshot ? $this->emails->writerChoices() : [];
        $styleChoices = !empty($draftChoices['options']) ? $this->writingStyle->choices() : [];
        $refresh = $path.'?'.http_build_query(array_filter(['source'=>$source,'next'=>$next]+$filter,static fn ($v)=>$v!==''));
        $paid = $source === 'security_txt' ? $next : $source;
        $option = $options[$paid] ?? [];
        $ready = $paid === 'none' || (!empty($option['configured']) && !empty($option['available']) && empty($option['blocked'])
            && (!empty($option['cached']) || ($option['reserved'] ?? 0) < ($option['limit'] ?? PHP_INT_MAX)));
        $template = $partial ? 'contact-research-wizard-results' : 'contact-research-wizard';
        return StudioView::response($template, get_defined_vars(), $httpStatus, $headers + ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
