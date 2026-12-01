<?php
declare(strict_types=1);

namespace App\Tests;

use App\Controller\ContactResearchWizardController;
use App\Entity\{Domain,Finding};
use App\Repository\FindingRepository;
use App\Service\{CaseEmailQueue,ContactDiscoveryService,ContactResearchQueue,ContactRouteService,ContactWorklist,FindingWorkPolicy,HunterContactProvider,ReportWritingStyle,SecurityTxtProvider,UiTranslator};
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\{Request,Response};
use Symfony\Component\Security\Csrf\{CsrfToken,CsrfTokenManagerInterface};
use Symfony\Component\Uid\Uuid;

final class ContactResearchWizardTest extends DatabaseTestCase
{
    private Connection $db;
    private Finding $finding;
    private ContactResearchWizardController $wizard;
    private string $path;
    private MockHttpClient $http;
    private ContactRouteService $routes;
    private ContactResearchQueue $queue;
    private MockHttpClient $securityHttp;
    private int $securityStatus = 503;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        foreach (['20261022000000','20261124000000','20261124020000','20261124030000','20261124040000','20261124060000','20261124070000','20261124100000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement());
        }
        $domain = (new Domain())->setHostname('wizard.example');
        $this->finding = (new Finding())->setDomain($domain)->setType('fixture')->setTitle('Wizard')->setUrl('https://wizard.example/report');
        $this->entityManager->persist($domain);
        $this->entityManager->persist($this->finding);
        $this->entityManager->flush();
        $this->path = '/findings/'.$this->finding->getId().'/contact-research';
        $this->http = new MockHttpClient(static function () { throw new \LogicException('Unexpected network request'); });
        $this->securityHttp = new MockHttpClient(fn () => new MockResponse(
            "Contact: mailto:security@wizard.example\nExpires: ".(new \DateTimeImmutable('+7 days'))->format(DATE_ATOM),
            ['http_code' => $this->securityStatus, 'response_headers' => ['Content-Type: text/plain']],
        ));
        $policy = new FindingWorkPolicy($this->db);
        $repository = self::getContainer()->get(FindingRepository::class);
        $discovery = new ContactDiscoveryService($this->db,$policy,[new HunterContactProvider($this->http,'local-test-secret'), new SecurityTxtProvider($this->securityHttp)]);
        $this->queue = $queue = new ContactResearchQueue($this->db,$repository,$discovery);
        $this->routes = new ContactRouteService($this->db);
        $emails = self::getContainer()->get(CaseEmailQueue::class);
        $worklist = new ContactWorklist($this->db,$repository,$queue,$this->routes,$emails);
        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf->method('getToken')->willReturnCallback(static fn (string $id) => new CsrfToken($id,'test-token'));
        $csrf->method('isTokenValid')->willReturnCallback(static fn (CsrfToken $token) => $token->getValue() === 'test-token');
        $this->wizard = new ContactResearchWizardController($repository,$worklist,$queue,$discovery,$this->routes,$policy,$emails,
            self::getContainer()->get(ReportWritingStyle::class),$this->db,$csrf,new UiTranslator('en'));
    }

    public function testImmediateRetryAfter503ShowsTheCooldownAndDoesNotClaimAcceptance(): void
    {
        $fields = $this->lookupFields($this->request(''));
        self::assertSame(303, $this->request('', $fields)->getStatusCode());
        $job = $this->db->fetchOne('SELECT id FROM contact_research_job');
        self::assertSame(['job' => $job, 'state' => 'failed'], $this->queue->once());
        self::assertSame('HTTP 503', $this->db->fetchOne('SELECT error FROM contact_research_job'));
        $expectedTime = (new UiTranslator('en'))->formatDateTime(
            (new \DateTimeImmutable($this->db->fetchOne('SELECT created_at FROM contact_research_job')))->modify('+1 minute'), true,
        );
        foreach ([$this->request(''), $retry = $this->request('', $fields)] as $response) {
            self::assertStringContainsString('Research can be retried from '.$expectedTime, $response->getContent());
            self::assertStringNotContainsString('The research job was accepted.', $response->getContent());
        }
        self::assertSame(409, $retry->getStatusCode());
        self::assertSame([$job], $this->db->fetchFirstColumn('SELECT id FROM contact_research_job'));
        self::assertSame(1, $this->securityHttp->getRequestsCount());
    }

    public function testRetryWithAnExpiredLeaseQueuesASeparateAttemptBeforeWorkerCleanup(): void
    {
        $fields = $this->lookupFields($this->request(''));
        self::assertSame(303, $this->request('', $fields)->getStatusCode());
        $old = $this->db->fetchOne('SELECT id FROM contact_research_job');
        $this->db->update('contact_research_job', ['state' => 'running', 'lease_until' => time() - 1, 'created_at' => '2020-01-01'], ['id' => $old]);
        self::assertStringContainsString('Retry research', $this->request('')->getContent());

        $retry = $this->request('', $fields);
        self::assertSame(303, $retry->getStatusCode());
        self::assertStringContainsString('queued=1', $retry->headers->get('Location'));
        $new = $this->db->fetchOne("SELECT id FROM contact_research_job WHERE state='queued'");
        self::assertNotFalse($new);
        self::assertNotSame($old, $new);
        self::assertSame('running', $this->db->fetchOne('SELECT state FROM contact_research_job WHERE id=?', [$old]));
        self::assertSame(['job' => $old, 'state' => 'failed'], $this->queue->once());
        self::assertSame(0, $this->securityHttp->getRequestsCount());
        self::assertSame(['job' => $new, 'state' => 'failed'], $this->queue->once());
        self::assertSame(1, $this->securityHttp->getRequestsCount());
    }

    public function testCompletedSecurityLookupIsShownAsExistingResultWhenNoFallbackIsNeeded(): void
    {
        $this->securityStatus = 200;
        $fields = $this->lookupFields($this->request(''));
        self::assertSame(303, $this->request('', $fields)->getStatusCode());
        self::assertSame('completed', $this->queue->once()['state']);
        self::assertSame(409, $this->request('', $fields)->getStatusCode());

        $query = '?source=security_txt&next=hunter';
        $fallback = $this->request($query, ['consent_hunter' => '1'] + $this->lookupFields($this->request($query)));
        self::assertSame(303, $fallback->getStatusCode());
        self::assertStringContainsString('reused=1', $fallback->headers->get('Location'));
        self::assertStringNotContainsString('queued=1', $fallback->headers->get('Location'));
        $view = $this->request($query.'&reused=1');
        self::assertStringContainsString('A contact lookup already exists for this case version.', $view->getContent());
        self::assertStringNotContainsString('The research job was accepted.', $view->getContent());
        self::assertSame(['security_txt'], $this->db->fetchFirstColumn('SELECT provider FROM contact_research_job'));
        self::assertSame(0, $this->http->getRequestsCount());
    }

    public function testDirectHunterRequiresCurrentDomainAndConsentAndOnlyQueuesTheJob(): void
    {
        $query = '?source=hunter';
        $page = $this->request($query);
        self::assertSame(200,$page->getStatusCode());
        self::assertStringContainsString('domain=wizard.example&amp;limit=10&amp;offset=0',$page->getContent());
        $fields = $this->lookupFields($page);
        self::assertSame(403,$this->request($query,['_token'=>'other'] + $fields)->getStatusCode());
        self::assertSame(409,$this->request($query,$fields)->getStatusCode());
        self::assertSame(409,$this->request($query,['hostname'=>'another.example','consent_hunter'=>'1']+$fields)->getStatusCode());
        self::assertSame(409,$this->request('?source=security_txt&next=none',['fallback'=>'hunter','consent_hunter'=>'1']+$fields)->getStatusCode());
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM contact_work_item'));
        $accepted = $this->request($query,['consent_hunter'=>'1']+$fields);
        self::assertSame(303,$accepted->getStatusCode(),(string)$accepted->getContent());
        self::assertSame(303,$this->request($query,['consent_hunter'=>'1']+$fields)->getStatusCode());
        self::assertSame(['hunter'],$this->db->fetchFirstColumn('SELECT provider FROM contact_research_job'));
        self::assertStringContainsString('Queued',$this->request('?view=results')->getContent());
        self::assertSame(0,$this->http->getRequestsCount());
        self::assertNull($this->routes->state($this->finding)['selected']);
    }

    public function testMissingWebProviderLinksToAnAccessibleConnectionWizard(): void
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML($this->request('?source=ai_web')->getContent(),LIBXML_NONET);
        $href = (new \DOMXPath($doc))->evaluate('string(//form[@data-lookup-form]//a/@href)');
        self::assertSame('/ai/connections/openai?step=connect',$href);
        $request = Request::create($href);
        $request->setSession(new \Symfony\Component\HttpFoundation\Session\Session(
            new \Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage()));
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request,$response);
        self::assertSame(200,$response->getStatusCode());
        self::assertStringContainsString('OpenAI',$response->getContent());
    }

    public function testFiltersRetainOriginalCandidateIndexAndOnlyASelectionWritesTheRoute(): void
    {
        $id = Uuid::v7()->toRfc4122();
        $binding = ContactDiscoveryService::bindingFor($this->db,$this->finding);
        $result = ['status'=>'found','source'=>'https://hunter.io/','expires'=>(new \DateTimeImmutable('+1 day'))->format(DATE_ATOM),
            'case_binding'=>$binding['fingerprint'],'queried_domain'=>$binding['domain'],'contacts'=>[
                ['channel'=>'email','value'=>'business@wizard.example','hunter'=>['type'=>'generic','verification'=>'unknown','provenance'=>'inferred']],
                ['channel'=>'email','value'=>'office@wizard.example','hunter'=>['department'=>'Owner','position'=>'Manager','type'=>'personal','verification'=>'valid',
                    'provenance'=>'found','person'=>'A <b>Contact</b>','sources'=>[['url'=>'https://wizard.example/imprint']]]],
            ]];
        $this->db->insert('contact_discovery',['id'=>$id,'finding_id'=>$this->finding->getId(),'provider'=>'hunter','result'=>json_encode($result,JSON_THROW_ON_ERROR),'fetched_at'=>date('Y-m-d H:i:s')]);
        $generic = $this->request('?view=results&kind=generic')->getContent();
        self::assertStringContainsString('Responsibility not specified.',$generic);
        self::assertStringContainsString('Hunter.io inferred this address.',$generic);
        $page = $this->request('?view=results&from=hunter&query=owner&kind=personal&verification=valid&origin=found');
        self::assertSame(200,$page->getStatusCode());
        self::assertStringContainsString('office@wizard.example',$page->getContent());
        self::assertStringNotContainsString('business@wizard.example',$page->getContent());
        self::assertStringContainsString($id.'/1',$page->getContent());
        self::assertStringContainsString('A &lt;b&gt;Contact&lt;/b&gt;',$page->getContent());
        self::assertStringContainsString('href="https://wizard.example/imprint"',$page->getContent());
        self::assertStringNotContainsString('Third-party source',$page->getContent());
        self::assertStringContainsString('Hunter.io lists this contact as published.',$page->getContent());
        self::assertStringContainsString('<dt>Job title</dt><dd>Manager</dd>', $page->getContent());
        self::assertStringContainsString('<dt>Department</dt><dd>Owner</dd>', $page->getContent());
        self::assertNull($this->routes->state($this->finding)['selected']);
        $fields = ['action'=>'select','revision'=>'none','candidate'=>$id.'/1','_token'=>'test-token','binding'=>$binding['fingerprint'],'hostname'=>$binding['domain']];
        self::assertSame(409,$this->request('',['revision'=>'outdated']+$fields)->getStatusCode());
        self::assertSame(303,$this->request('',$fields)->getStatusCode());
        self::assertSame('office@wizard.example',$this->routes->state($this->finding)['selected']['destination']);
        $selected = strstr($this->request('')->getContent(), 'id="chosen-route"');
        self::assertStringContainsString('Hunter.io lists this contact as published.',$selected);
        self::assertStringContainsString('<dt>Department</dt><dd>Owner</dd>',$selected);
        self::assertStringContainsString('href="https://wizard.example/imprint"',$selected);
        self::assertSame(0,$this->http->getRequestsCount());
    }

    public function testOfficialImprintEvidenceIsVisibleBeforeAndAfterSelectionWithoutInferringAJobTitle(): void
    {
        $id = Uuid::v7()->toRfc4122();
        $binding = ContactDiscoveryService::bindingFor($this->db,$this->finding);
        $url = 'https://wizard.example/imprint';
        $result = ['status'=>'found','source'=>$url,'case_binding'=>$binding['fingerprint'],'queried_domain'=>$binding['domain'],
            'contacts'=>[['channel'=>'email','value'=>'office@wizard.example','ai_web'=>[
                'operator'=>'Example Operator','source'=>$url,'source_type'=>'imprint']]],
            'metadata'=>['operators'=>[['name'=>'Example Operator','source'=>$url]],'sources'=>[['url'=>$url,'title'=>'Imprint']]]];
        $this->db->insert('contact_discovery',['id'=>$id,'finding_id'=>$this->finding->getId(),'provider'=>'ai_web',
            'result'=>json_encode($result,JSON_THROW_ON_ERROR),'fetched_at'=>date('Y-m-d H:i:s')]);
        $before = $this->request('?view=results')->getContent();
        self::assertStringContainsString('Listed in the official legal notice.',$before);
        self::assertStringContainsString('Example Operator',$before);
        self::assertStringContainsString('href="https://wizard.example/imprint"',$before);
        self::assertStringNotContainsString('<dt>Job title</dt>',$before);
        self::assertStringContainsString('Responsibility not specified.',$before);
        $selection = ['action'=>'select','revision'=>'none','candidate'=>$id.'/0','_token'=>'test-token','binding'=>$binding['fingerprint'],'hostname'=>$binding['domain']];
        self::assertSame(303,$this->request('',$selection)->getStatusCode());
        $chosen = strstr($this->request('')->getContent(), 'id="chosen-route"');
        self::assertStringContainsString('Listed in the official legal notice.',$chosen);
        self::assertStringContainsString('Example Operator',$chosen);
        self::assertStringNotContainsString('<dt>Job title</dt>',$chosen);
        self::assertStringContainsString('Responsibility not specified.',$chosen);
    }

    public function testForeignEvidenceIsLabelledPerSourceAndRequiresConfirmationToSelect(): void
    {
        $id = Uuid::v7()->toRfc4122();
        $binding = ContactDiscoveryService::bindingFor($this->db,$this->finding);
        $result = ['status'=>'found','source'=>'https://hunter.io/','case_binding'=>$binding['fingerprint'],'queried_domain'=>$binding['domain'],
            'contacts'=>[['channel'=>'email','value'=>'office@wizard.example','hunter'=>['provenance'=>'found','sources'=>[
                ['url'=>'https://www.wizard.example/imprint'],
                ['url'=>'https://wizard.example.retailer.example/dealers'],
            ]]]]];
        $this->db->insert('contact_discovery',['id'=>$id,'finding_id'=>$this->finding->getId(),'provider'=>'hunter',
            'result'=>json_encode($result,JSON_THROW_ON_ERROR),'fetched_at'=>date('Y-m-d H:i:s')]);
        $html = $this->request('?view=results')->getContent();
        self::assertSame(1, substr_count($html, 'Third-party source'));
        self::assertStringContainsString('wizard.example.retailer.example/dealers', $html);
        self::assertStringContainsString('name="confirm_foreign_source"', $html);
        $fields = ['action'=>'select','revision'=>'none','candidate'=>$id.'/0','_token'=>'test-token','binding'=>$binding['fingerprint'],'hostname'=>$binding['domain']];
        $rejected = $this->request('', $fields);
        self::assertSame(409, $rejected->getStatusCode());
        self::assertStringContainsString('Review the third-party source and confirm', $rejected->getContent());
        self::assertNull($this->routes->state($this->finding)['selected']);
        self::assertSame(303, $this->request('', $fields + ['confirm_foreign_source'=>'1'])->getStatusCode());
        self::assertStringContainsString('Third-party source', strstr($this->request('')->getContent(), 'id="chosen-route"'));
        self::assertSame(0, $this->http->getRequestsCount());
    }

    private function request(string $query, ?array $fields = null): Response
    {
        $request = Request::create($this->path.$query, $fields === null ? 'GET' : 'POST', $fields ?? []);
        return $this->wizard->page($this->finding->getId(), $request);
    }

    private function lookupFields(Response $page): array
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML($page->getContent());
        $fields = [];
        foreach ((new \DOMXPath($doc))->query('//form[@data-lookup-form]//input[@type="hidden"]') as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        return $fields;
    }
}
