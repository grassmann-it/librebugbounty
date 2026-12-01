<?php

declare(strict_types=1);
namespace App\Tests;

use App\Entity\{Finding, RetestRun};
use App\Service\{AiConnectionStore, CaseEmailQueue, ContactDiscoveryService, ContactWorkflowRules, ContactWorklist, FindingService, ReportProjectionService, WorkerProofResolver};
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class ContactWorkflowRulesTest extends DatabaseTestCase
{
    private Connection $db;
    private ContactWorkflowRules $rules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        foreach (['20261022000000','20261124000000','20261124030000','20261124040000','20261124060000','20261124070000','20261124080000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db,new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement());
        }
        $this->rules = self::getContainer()->get(ContactWorkflowRules::class);
    }

    private function finding(string $hostname, bool $manual = true): Finding
    {
        $service = self::getContainer()->get(FindingService::class);
        $finding = $service->createFinding('https://'.$hostname.'/fixture', type:'unclassified',expectedEvidence:'FIXTURE');
        $run = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult(['proofContext'=>WorkerProofResolver::captureContext($finding),
                'dialogEvents'=>[['message'=>'FIXTURE']]]);
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        if ($manual) $service->assess($finding,'confirmed');
        else { $finding->setStatus('verified'); $this->entityManager->flush(); }
        self::assertSame('eligible', self::getContainer()->get(ReportProjectionService::class)->refresh($finding)['gate']);
        return $finding;
    }

    private function config(array $overrides = []): array
    {
        return $overrides + ['name'=>'Reviewed German XSS', 'tld'=>'.DE','component'=>'xss_confirmed','trigger'=>'auto',
            'action'=>'stage','enabled'=>'1','priority'=>'20','profile'=>'dry-run','language'=>'en',
            'catalog'=>self::getContainer()->get(CaseEmailQueue::class)->writerChoices()['catalog']];
    }

    private function shown(Finding $finding): array
    {
        $binding = ContactDiscoveryService::bindingFor($this->db,$finding);
        return ['hostname'=>$binding['domain'],'binding'=>$binding['fingerprint'],'revision'=>'none',
            'snapshot'=>$this->db->fetchOne('SELECT snapshot_sha256 FROM finding_report_current WHERE finding_id=?',[$finding->getId()])];
    }

    public function testAutomaticRuleUsesConfirmedCurrentProjectionAndHighestPriorityOnlyOnce(): void
    {
        $de = $this->finding('example.de');
        $de2 = $this->finding('example-2.de', false);
        $foreign = $this->finding('example.de.invalid');
        $this->rules->afterReview($de);
        self::assertEmpty($this->rules->recent());
        $this->rules->save($this->config());
        $this->rules->save($this->config(['priority'=>'1','name'=>'Editorial','action'=>'draft','profile'=>'dry-run-alternative']));
        $this->rules->save($this->config(['priority'=>'1','component'=>'sql_error_observation','name'=>'SQL observation','action'=>'security']));
        foreach ([$de,$de,$de2,$foreign] as $finding) $this->rules->afterReview($finding);
        self::assertSame(['Editorial'], array_column($this->rules->recent(),'rule_name'));
        self::assertSame(1,(int)$this->db->fetchOne('SELECT count(*) FROM contact_work_item'));
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM contact_research_job'));
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM ai_text_job'));
        self::assertSame('done',$this->rules->once()['state']);
        self::assertNull($this->rules->once());
        self::assertSame('dry-run-alternative',$this->db->fetchOne("SELECT json_extract(config,'$.profile.id') FROM ai_text_job"));
        self::assertNotEmpty($this->rules->recent()[0]['round_id']);
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM gmail_draft_attempt'));
        $this->rules->afterReview($de);
        self::assertCount(1,$this->rules->recent());
    }

    public function testManualRuleHonoursSubmittedCaseAndConfigBoundariesAndSupportsPreverifiedWorklist(): void
    {
        $case = $this->finding('manual.de',false);
        $id = $case->getId();
        $list = self::getContainer()->get(ContactWorklist::class);
        $list->add($id);
        $ruleId = $this->rules->save($this->config(['trigger'=>'manual','action'=>'security']));
        $preview = $this->rules->preview(['component'=>'xss_confirmed','tld'=>'de','trigger'=>'manual']);
        self::assertSame(['total'=>1,'hosts'=>['manual.de']],$preview);
        self::assertSame(0,$this->rules->preview(['trigger'=>'auto'])['total']);
        self::assertSame(0,$this->rules->preview(['component'=>'sql_error_observation'])['total']);
        self::assertSame(0,$this->rules->preview(['tld'=>'dk'])['total']);
        self::assertEmpty($this->rules->recent());
        $shown = $this->shown($case);
        $revision = $this->rules->revision();
        self::assertFalse($this->rules->applyManual([$id],[$id=>['binding'=>'other']+$shown],$revision)[$id]['ok']);
        self::assertTrue($this->rules->applyManual([$id],[$id=>$shown],$revision)[$id]['ok']);
        self::assertTrue($this->rules->applyManual([$id],[$id=>$shown],$revision)[$id]['ok']);
        self::assertCount(1,$this->rules->recent());
        $list->remove($id);
        $list->add($id);
        self::assertFalse($this->rules->pending());
        self::assertTrue($this->rules->applyManual([$id],[$id=>$shown],$revision)[$id]['ok']);
        self::assertTrue($this->rules->pending());
        $saved = $this->rules->rules()[0];
        $this->rules->disable($ruleId,$saved['revision']);
        self::assertNull($this->rules->once());
        self::assertSame('skipped',$this->rules->recent()[0]['state']);
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM contact_research_job'));
        try {
            $this->rules->applyManual([$id],[$id=>$shown],$revision);
            self::fail('Expected a stale rule conflict.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('geändert',$error->getMessage());
        }
        $saved = $this->rules->rules()[0];
        $this->rules->save($this->config(['trigger'=>'manual','action'=>'security','id'=>$ruleId,'revision'=>$saved['revision']]));
        self::assertTrue($this->rules->applyManual([$id],[$id=>$shown],$this->rules->revision())[$id]['ok']);
        self::assertSame('done',$this->rules->once()['state']);
        self::assertSame(['security_txt'],$this->db->fetchFirstColumn('SELECT provider FROM contact_research_job'));
    }

    public function testCombinedRuleQueuesBothLocalJobsAndRetriedCreationReusesTheRule(): void
    {
        $input = $this->config(['action'=>'prepare','create_id'=>(string)\Symfony\Component\Uid\Uuid::v7()]);
        $id = $this->rules->save($input);
        self::assertSame($id,$this->rules->save($input));
        self::assertCount(1,$this->rules->rules());
        $finding = $this->finding('combined.de', false);
        $session = new Session(new MockArraySessionStorage());
        $page = Request::create('/findings/'.$finding->getId());
        $page->setSession($session);
        $response = self::$kernel->handle($page);
        self::$kernel->terminate($page,$response);
        self::assertSame(200,$response->getStatusCode());
        $doc = new \DOMDocument();
        @$doc->loadHTML($response->getContent(),LIBXML_NONET);
        $xpath = new \DOMXPath($doc);
        $form = $xpath->query('//form[@id="assessment-form"]')->item(0);
        self::assertInstanceOf(\DOMElement::class,$form);
        $fields = ['assessment'=>'confirmed', 'contact_board'=>'0'];
        foreach ($xpath->query('.//input[@type="hidden"]',$form) as $field) {
            $fields[$field->getAttribute('name')] ??= $field->getAttribute('value');
        }
        $submit = Request::create($form->getAttribute('action'),'POST',$fields);
        $submit->setSession($session);
        $response = self::$kernel->handle($submit);
        self::$kernel->terminate($submit,$response);
        self::assertContains($response->getStatusCode(),[302,303]);
        self::assertCount(1,$this->rules->recent());
        self::assertSame(['workflow_rule'],array_column(self::getContainer()->get(ContactWorklist::class)->activeJobs(),'task'));
        self::assertSame('done',$this->rules->once()['state']);
        self::assertSame(['security_txt'],$this->db->fetchFirstColumn('SELECT provider FROM contact_research_job'));
        self::assertSame(['writer'],$this->db->fetchFirstColumn('SELECT kind FROM ai_text_job'));
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM gmail_draft_attempt'));
    }

    public function testWithdrawalAndChangedCaseCancelDispatch(): void
    {
        $first = $this->finding('first.de');
        $second = $this->finding('second.de');
        $this->rules->save($this->config(['action'=>'draft']));
        $this->rules->afterReview($first);
        $this->rules->afterReview($second);
        self::getContainer()->get(ContactWorklist::class)->remove($first->getId());
        self::getContainer()->get(ContactWorklist::class)->add($first->getId());
        $this->db->update('finding',['contacted_at'=>'2026-11-25 10:00:00'],['id'=>$second->getId()]);
        self::assertSame('skipped',$this->rules->once()['state']);
        self::assertNull($this->rules->once());
        self::assertSame(['skipped','skipped'],array_column($this->rules->recent(),'state'));
        self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM ai_text_job'));
    }

    public function testLiveWriterNeedsAnExplicitCurrentQuoteAndApproval(): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $provider = 'synthetic';
        $model = 'fixture/editor';
        $store->connect($provider,'workflow-fixture-credential');
        $generation = $store->connections()[$provider]['generation'];
        try {
            $store->import($provider,[$model],$generation);
            $rates = ['source'=>'local fixture','checked'=>'2026-11-24','currency'=>'USD','input'=>100,'cached'=>100,'output'=>100];
            $store->assign($provider,$model,['writer'],null,$rates,100000,$generation);
            $config = $this->config(['action'=>'draft','profile'=>AiConnectionStore::profileId($provider,$model)]);
            foreach ([['catalog'=>'stale','live'=>'1'],['live'=>'0'],['component'=>'any SQL'],['tld'=>'evil%.de'],['profile'=>'unknown']] as $invalid) {
                try { $this->rules->save($invalid+$config); self::fail('Expected a rejected rule.'); }
                catch (\DomainException $error) { self::assertContains($error->getMessage(),['stale_catalog','live_consent','invalid_component','invalid_tld','invalid_writer']); }
            }
            $this->rules->save(['live'=>'1']+$config);
            $this->rules->afterReview($this->finding('quoted.de'));
            $rates['output'] = 400;
            $store->assign($provider,$model,['writer'],null,$rates,100000,$generation);
            self::assertSame('skipped',$this->rules->once()['state']);
            self::assertSame(0,(int)$this->db->fetchOne('SELECT count(*) FROM ai_text_job'));
        } finally {
            $store->disconnect($provider,$generation);
        }
    }
}
