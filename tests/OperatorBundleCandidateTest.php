<?php

declare(strict_types=1);

namespace App\Tests;

use App\Controller\OperatorBundleController;
use App\Pipeline\Operator\{BundleCandidateFinder, OperatorDirectory, OperatorEvidence, OperatorTime};
use App\Service\{ContactWorklist, DisclosureStageOverview, FollowUpService, OperatorBundleDecision, ReportRoundCatalog, ReportRoundService, ReportRoundWorker};
use App\Tests\Support\OperatorBundleTestCase;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\{Request, Session\Session, Session\Storage\MockArraySessionStorage};
use Symfony\Component\Uid\Uuid;

final class OperatorBundleCandidateTest extends OperatorBundleTestCase
{
    public function testReviewWithoutProposalBlocksWritersForMembersAndTheirExactHosts(): void
    {
        $member = $this->addCase('example-shop.fr');
        $sameHost = $this->addCase('example-shop.fr', path: '/other');
        $lead = $this->addCase('example-shop.de');
        $run = $this->runFor($lead);
        $details = ['members'=>[$member->getId()=>$this->runFor($member)['basis']]] + $run['details'];
        $this->db->update('disclosure_stage_run', ['state'=>'waiting', 'reason'=>OperatorBundleDecision::REVIEW,
            'details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM disclosure_bundle_proposal'));

        $this->publishMailbox($member);
        $this->publishMailbox($sameHost);
        $this->assertWritersHeld([...$this->writerActions($member), ...$this->writerActions($sameHost)]);
    }

    public function testOpenNonEmailRoundCannotQueueAnAlternativeWhileMemberIsHeld(): void
    {
        $a = $this->addCase('example-shop.de');
        $b = $this->addCase('example-shop.fr');
        $rounds = self::getContainer()->get(ReportRoundService::class);
        $catalog = hash('sha256', ReportRoundCatalog::json(self::getContainer()->get(ReportRoundCatalog::class)->read()));
        $round = $rounds->start($b, Uuid::v4()->toRfc4122(), 'en', $rounds->basis($b, 'en')['hash'],
            ['dry-run'], null, false, false, $catalog);
        $this->db->update('ai_text_job', ['state'=>'config_changed'], ['round_id'=>$round]);
        $proposal = $this->refreshProposal($this->runFor($a)['id']);
        self::assertCount(2, $proposal['members']);

        $alternative = fn () => $rounds->act($b, $round, 'writer', 'dry-run', null, null, [], false, $catalog);
        foreach ([$alternative, fn () => $this->db->transactional($alternative)] as $write) {
            try {
                $write();
                self::fail('The held member queued an independent alternative.');
            } catch (\DomainException $error) {
                self::assertStringContainsString('Betreiberentscheidung', $error->getMessage());
            }
        }
        self::assertSame(['config_changed'], $this->db->fetchFirstColumn('SELECT state FROM ai_text_job WHERE round_id=?', [$round]));

        $this->queue->decideOperatorBundle($proposal['id'], $proposal['revision'], 'separate', []);
        $alternative();
        self::assertSame(['queued'], $this->db->fetchFirstColumn('SELECT state FROM ai_text_job WHERE round_id=?', [$round]));
    }

    #[DataProvider('queuedWriterHolds')]
    public function testQueuedNonEmailWriterWaitsForOperatorDecision(bool $sameHost): void
    {
        $a = $this->addCase('example-shop.de');
        $b = $this->addCase($sameHost ? 'example-shop.de' : 'example-shop.fr', path: '/other?view=fixture');
        $this->publishMailbox($a);
        $this->publishMailbox($b);
        $runA = $this->runFor($a);
        $container = self::getContainer();
        $rounds = $container->get(ReportRoundService::class);
        $catalog = hash('sha256', ReportRoundCatalog::json($container->get(ReportRoundCatalog::class)->read()));
        $round = $rounds->start($b, Uuid::v4()->toRfc4122(), 'en', $rounds->basis($b, 'en')['hash'],
            ['dry-run'], null, false, false, $catalog);
        $job = $this->db->fetchAssociative('SELECT id,state FROM ai_text_job WHERE round_id=?', [$round]);
        self::assertSame('queued', $job['state']);

        if ($sameHost) {
            $this->db->update('disclosure_stage_run', ['state'=>'waiting', 'reason'=>OperatorBundleDecision::REVIEW], ['id'=>$runA['id']]);
            self::assertArrayNotHasKey('operatorBundleProposal', $this->runFor($a)['details']);
            self::assertArrayNotHasKey($b->getId(), $this->runFor($a)['details']['members'] ?? []);
            self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM disclosure_bundle_proposal'));
        } else {
            $this->queue->once();
            $proposal = $this->proposalFor($b);
            self::assertCount(2, $proposal['members']);
            self::assertSame(OperatorBundleDecision::REVIEW, $this->runFor($b)['reason']);
        }
        self::assertArrayNotHasKey('writer', $this->runFor($b)['details']);
        $worker = $container->get(ReportRoundWorker::class);
        self::assertNull($worker->once());
        self::assertSame($job, $this->db->fetchAssociative('SELECT id,state FROM ai_text_job WHERE round_id=?', [$round]));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_attempt'));

        $actions = [...$this->writerActions($b), fn () => $rounds->act($b, $round, 'writer', 'dry-run', null, null, [], false, $catalog)];
        foreach ($actions as $write) {
            try {
                $write();
                self::fail('A held finding accepted a writer action.');
            } catch (\DomainException $error) {
                self::assertStringContainsString('Betreiberentscheidung', $error->getMessage());
            }
        }

        if ($sameHost) {
            $this->db->update('disclosure_stage_run', ['state'=>$runA['state'], 'reason'=>$runA['reason']], ['id'=>$runA['id']]);
        } else {
            $this->queue->decideOperatorBundle($proposal['id'], $proposal['revision'], 'separate', []);
        }
        self::assertNotNull($worker->once());
        self::assertSame('done', $this->db->fetchOne('SELECT state FROM ai_text_job WHERE id=?', [$job['id']]));
    }

    public static function queuedWriterHolds(): array
    {
        return ['queued proposal member'=>[false], 'same host as lead without proposal'=>[true]];
    }

    public function testWorklistAndBoardHideWriterActionsDuringBundleHold(): void
    {
        $lead = $this->addCase('example-shop.de');
        $member = $this->addCase('example-shop.fr');
        $this->publishMailbox($member);
        $page = '/ai/contact-queue?view=list';
        $row = '//*[@id="case-'.$member->getId().'"]';
        $action = $row.'//button[@name="action" and @value="draft"]';
        $board = '/ai/contact-queue';
        $selection = $row.'//input[@name="ids[]"]';
        self::assertSame(1, $this->getPage($page)->query($action)->length);
        self::assertSame(1, $this->getPage($board)->query($selection)->length);

        $proposal = $this->refreshProposal($this->runFor($lead)['id']);
        $held = $this->getPage($page);
        self::assertSame(0, $held->query($action)->length);
        self::assertStringContainsString('Für diesen Fall ist noch eine Betreiberentscheidung offen.', $held->evaluate('normalize-space('.$row.')'));
        $heldBoard = $this->getPage($board);
        self::assertSame(1, $heldBoard->query($row)->length);
        self::assertSame(0, $heldBoard->query($selection)->length);

        $this->queue->decideOperatorBundle($proposal['id'], $proposal['revision'], 'separate', []);
        self::assertSame(1, $this->getPage($page)->query($action)->length);
        self::assertSame(1, $this->getPage($board)->query($selection)->length);
    }

    #[DataProvider('removedOpenMember')]
    public function testRemovingOneOpenMemberReleasesTheSurvivingWriter(bool $deleteFinding): void
    {
        $a = $this->addCase('example-shop.de');
        $b = $this->addCase('example-shop.fr');
        $this->publishMailbox($a);
        $this->publishMailbox($b);
        $this->queue->once();
        $proposal = $this->proposalFor($b);
        self::assertSame(OperatorBundleDecision::REVIEW, $this->runFor($b)['reason']);
        if ($deleteFinding) {
            $this->db->delete('finding', ['id'=>$a->getId()]);
        } else {
            self::getContainer()->get(ContactWorklist::class)->remove($a->getId());
        }

        for ($i = 0; $i < 6 && !isset($this->runFor($b)['details']['writer']); ++$i) $this->queue->once();
        $closed = $this->decisions->get($proposal['id']);
        self::assertSame('superseded', $closed['status']);
        self::assertGreaterThan($proposal['revision'], $closed['revision']);
        self::assertFalse($this->finder->hasHold(['example-shop.fr']));
        self::assertArrayNotHasKey('operatorBundleProposal', $this->runFor($b)['details']);
        self::assertArrayHasKey('writer', $this->runFor($b)['details']);
    }

    public static function removedOpenMember(): array
    {
        return ['removed from worklist'=>[false], 'finding deleted'=>[true]];
    }

    #[DataProvider('contactedMemberHolds')]
    public function testContactedMemberReleasesOnlyAnOpenProposal(bool $defer): void
    {
        $a = $this->addCase('example-shop.de');
        $b = $this->addCase('example-shop.fr', target: 2);
        $this->publishMailbox($a);
        $this->publishMailbox($b, 'security@example-shop.fr');
        $runB = $this->runFor($b)['id'];
        $this->db->update('disclosure_stage_run', ['state'=>'done'], ['id'=>$runB]);
        $this->queue->once();
        $proposal = $this->proposalFor($b);
        self::assertCount(2, $proposal['members']);
        self::assertSame(OperatorBundleDecision::REVIEW, $this->runFor($b)['reason']);
        self::assertFalse($this->queue->pending());
        if ($defer) $this->queue->decideOperatorBundle($proposal['id'], $proposal['revision'], 'defer', []);

        $this->db->update('disclosure_stage_run', ['state'=>'blocked', 'reason'=>'operator_contacted'], ['id'=>$this->runFor($a)['id']]);
        self::assertTrue(self::getContainer()->get(ContactWorklist::class)->contains($a->getId()));
        self::assertSame(!$defer, $this->queue->pending());
        $result = $this->queue->once();
        self::assertFalse($this->queue->pending());

        if ($defer) {
            self::assertSame(OperatorBundleDecision::DEFERRED, $this->runFor($b)['reason']);
            self::assertSame('defer', $this->proposalFor($b)['decision']);
            $this->assertWritersHeld($this->writerActions($b));
        } else {
            self::assertSame($runB, $result['job'] ?? null);
            self::assertSame('superseded', $this->decisions->get($proposal['id'])['status']);
            self::assertFalse($this->finder->hasHold(['example-shop.fr']));
            $resumed = $this->runFor($b);
            self::assertSame('done', $resumed['state']);
            self::assertNull($resumed['reason']);
            self::assertArrayNotHasKey('operatorBundleProposal', $resumed['details']);
        }
    }

    public static function contactedMemberHolds(): array
    {
        return ['open proposal'=>[false], 'deferred proposal'=>[true]];
    }

    public function testDeferredMemberStaysHeldAndShowsResearchAndAssessmentStatus(): void
    {
        $a = $this->addCase('example-shop.de');
        $b = $this->addCase('example-shop.fr', researched: false);
        $this->publishMailbox($a);
        $runId = $this->runFor($a)['id'];
        $proposal = $this->refreshProposal($runId);
        self::assertFalse($proposal['ready']);
        $this->db->update('disclosure_bundle_proposal', ['assessment_issue'=>'changed'], ['id'=>$proposal['id']]);
        $this->queue->decideOperatorBundle($proposal['id'], $proposal['revision'], 'defer', []);

        $path = OperatorBundleController::PATH.$proposal['id'];
        $workflow = $this->getPage(DisclosureStageOverview::PATH.'?stage=decision');
        $open = $workflow->query('//*[@id="run-'.$runId.'"]//*[@data-workflow-open]');
        self::assertSame(1, $open->length);
        self::assertSame($path, $open->item(0)->getAttribute('href'));

        $input = $proposal['input'];
        unset($input['members'][1]['runId']);
        $this->db->update('disclosure_bundle_proposal', ['input'=>ReportRoundCatalog::json($input)], ['id'=>$proposal['id']]);
        $decision = $this->getPage($path);
        $status = $decision->evaluate('normalize-space(//main)');
        self::assertStringContainsString('Die Läufe warten vor dem ersten Writer auf eine Entscheidung.', $status);
        self::assertStringContainsString('Bei mindestens einem Host läuft die Recherche noch.', $status);
        self::assertStringContainsString('Die Bewertungsgrundlage hat sich geändert.', $status);
        self::assertSame(0, $decision->query('//main//a[@href="/findings/'.$b->getId().'"]')->length);

        self::getContainer()->get(ContactWorklist::class)->remove($b->getId());
        for ($i = 0; $i < 6; ++$i) $this->queue->once();
        self::assertSame(OperatorBundleDecision::DEFERRED, $this->runFor($a)['reason']);
        self::assertSame('defer', $this->proposalFor($a)['decision']);
        $this->assertWritersHeld($this->writerActions($a));
    }

    private function getPage(string $path): \DOMXPath
    {
        $request = Request::create($path);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);
        self::assertSame(200, $response->getStatusCode());
        $document = new \DOMDocument();
        @$document->loadHTML($response->getContent());
        return new \DOMXPath($document);
    }

    public function testBatchedSnapshotKeepsTheSameBundlesAndCurrentEvidence(): void
    {
        $de = $this->addCase('baseline-shop.de', 3);
        $fr = $this->addCase('baseline-shop.fr', 4, researched: false);
        $retired = $this->addCase('baseline-shop.at');
        $single = $this->addCase('unrelated.nl');
        $this->recordOperator(['baseline-shop.de','baseline-shop.fr']);
        $address = 'security@baseline-shop.de';
        $this->publishMailbox($de, $address, legal: true);
        $this->publishMailbox($fr, $address, legal: true);
        $this->db->update('finding', ['contacted_at'=>date('Y-m-d H:i:s')], ['id'=>$retired->getId()]);
        $this->db->insert('contact_discovery', [
            'id'=>(string) Uuid::v7(), 'finding_id'=>$fr->getId(), 'provider'=>'security_txt', 'fetched_at'=>date('Y-m-d H:i:s', time()+1),
            'result'=>ReportRoundCatalog::json(['status'=>'pending','queried_domain'=>'baseline-shop.fr']),
        ]);

        $a = $this->runFor($de)['id'];
        $b = $this->runFor($fr)['id'];
        $excluded = $this->runFor($retired)['id'];
        $unrelated = $this->runFor($single)['id'];
        $snapshot = $this->finder->forRun($a);
        self::assertSame($snapshot, $this->finder->forRun($b));
        self::assertNull($this->finder->forRun($excluded));
        self::assertNull($this->finder->forRun($unrelated));
        self::assertFalse($snapshot['ready']);
        self::assertSame($b, $snapshot['input']['lead']);
        self::assertTrue($snapshot['input']['autoEligible']);
        self::assertSame(['baseline-shop.de','baseline-shop.fr'], array_column($snapshot['input']['members'], 'host'));
        foreach ($snapshot['input']['members'] as $member) {
            self::assertSame([$address], array_keys($member['published']));
            self::assertSame($address, $member['selectedMailbox']);
            self::assertCount(1, $member['attempts']);
            self::assertCount(2, $member['directoryEvidence']);
            self::assertSame([], $member['counterEvidence']);
            self::assertCount(1, $member['autoEvidenceIds']);
        }

        $deferred = $this->finder->forRun($a, [$de->getId(), $single->getId()]);
        self::assertSame(['baseline-shop.de','unrelated.nl'], array_column($deferred['input']['members'], 'host'));
        self::assertFalse($deferred['input']['autoEligible']);

        $route = self::getContainer()->get(\App\Service\ContactRouteService::class);
        $route->save($fr, ['mode'=>'manual','revision'=>$route->state($fr)['revision'],'channel'=>'web','destination'=>'https://baseline-shop.fr/contact']);
        $updated = $this->finder->forRun($a);
        self::assertNotSame($snapshot['hash'], $updated['hash']);
        self::assertSame([], $updated['input']['members'][1]['published']);
        self::assertSame(['baseline-shop.de','baseline-shop.fr'], array_column($updated['input']['members'], 'host'));
    }

    public function testSnapshotSharesOneOperatorScopeAcross512CandidateHosts(): void
    {
        $fetchedAt = new \DateTimeImmutable('2020-01-01T00:00:00Z');
        $operator = '00000000-0000-4000-8000-000000000001';
        $lead = '00000000-0003-4000-8000-000000000000';
        $seatEvidence = hash('sha256', 'fixture seat');
        $directory = self::getContainer()->get(OperatorDirectory::class);
        $this->db->transactional(function () use ($fetchedAt, $operator, $seatEvidence, $directory): void {
            $dates = ['created_at'=>'2020-01-01 00:00:00', 'updated_at'=>'2020-01-01 00:00:00'];
            $this->db->insert('disclosure_evidence', [
                'id'=>$seatEvidence, 'kind'=>'seat', 'exact_host'=>'snapshot-shop.de', 'scope'=>'DE:HRB:512',
                'source_url_or_local_ref'=>'https://snapshot-shop.de/impressum', 'quote_or_span_ref'=>'registered seat',
                'source_hash'=>hash('sha256', 'fixture imprint'), 'fetched_at'=>OperatorTime::stamp($fetchedAt),
            ]);
            $this->db->insert('disclosure_operator', ['id'=>$operator, 'identity_key'=>'DE:HRB:512', 'revision'=>1]);
            $this->db->insert('disclosure_operator_revision', [
                'operator_id'=>$operator, 'revision'=>1, 'seat_evidence_id'=>$seatEvidence, 'legal_name'=>'Snapshot Shop GmbH',
                'registered_address'=>'Beispielweg 7, 12345 Musterstadt', 'country_or_territory'=>'DE',
            ]);

            for ($i = 0; $i < 512; ++$i) {
                $host = $i === 0 ? 'snapshot-shop.de' : sprintf('snapshot-shop-%03d.fr', $i);
                $domain = sprintf('00000000-0001-4000-8000-%012d', $i);
                $finding = sprintf('00000000-0002-4000-8000-%012d', $i);
                $run = sprintf('00000000-0003-4000-8000-%012d', $i);
                $this->db->insert('domain', ['id'=>$domain, 'hostname'=>$host, 'authorized'=>0] + $dates);
                $this->db->insert('finding', [
                    'id'=>$finding, 'domain_id'=>$domain, 'title'=>'Snapshot fixture', 'type'=>'unclassified',
                    'status'=>'verified', 'severity'=>'low', 'url'=>'https://'.$host.'/catalog', 'method'=>'GET',
                ] + $dates);
                $this->db->insert('disclosure_stage_run', [
                    'id'=>$run, 'finding_id'=>$finding, 'target'=>3, 'stage'=>2, 'state'=>'running',
                    'basis'=>hash('sha256', $host), 'details'=>'{"language":"de"}', 'history'=>'[]', 'updated_at'=>$fetchedAt->getTimestamp(),
                ]);
                $this->db->insert('contact_work_item', ['finding_id'=>$finding, 'added_at'=>$fetchedAt->getTimestamp()]);
                $directory->recordHost($operator, 'operator', new OperatorEvidence($host, 'https://'.$host.'/impressum',
                    'host operator', hash('sha256', $host), $fetchedAt));
            }
        });

        memory_reset_peak_usage();
        $snapshot = $this->decisions->prepareRefresh($lead)['snapshot'];
        self::assertLessThan(96 * 1024 * 1024, memory_get_peak_usage(true));
        // Snapshot hash produced by Live (6897c5c) with this fixture.
        self::assertSame('b78907ade13cb71e914b7fe361e3a303575591e48d9f7edc20b73742fe8c0298', $snapshot['hash']);
    }

    public function testSnapshotStaysWithinMemoryLimitWith500ResearchHistories(): void
    {
        $suffixes = explode(' ', 'de fr es it pt nl be at ch pl cz dk se no fi ie uk sk hu ro gr bg hr si lt');
        $fetchedAt = new \DateTimeImmutable('2026-11-28T12:00:00Z');
        $dates = ['created_at'=>'2026-11-28 12:00:00', 'updated_at'=>'2026-11-28 12:00:00'];
        $directory = self::getContainer()->get(OperatorDirectory::class);
        $this->db->transactional(function () use ($suffixes, $fetchedAt, $dates, $directory): void {
            for ($bundle = 0; $bundle < 20; ++$bundle) {
                $label = sprintf('org-%04d', $bundle);
                $operator = sprintf('00000000-0000-4000-8000-%012d', $bundle);
                $registration = 'DE:HRB:'.(20000 + $bundle);
                $seatEvidence = hash('sha256', $registration);
                $this->db->insert('disclosure_evidence', [
                    'id'=>$seatEvidence, 'kind'=>'seat', 'exact_host'=>$label.'.de', 'scope'=>$registration,
                    'source_url_or_local_ref'=>'https://'.$label.'.de/impressum', 'quote_or_span_ref'=>'registered seat',
                    'source_hash'=>hash('sha256', $label), 'fetched_at'=>OperatorTime::stamp($fetchedAt),
                ]);
                $this->db->insert('disclosure_operator', ['id'=>$operator, 'identity_key'=>$registration, 'revision'=>1]);
                $this->db->insert('disclosure_operator_revision', [
                    'operator_id'=>$operator, 'revision'=>1, 'seat_evidence_id'=>$seatEvidence, 'legal_name'=>'Company '.$bundle.' GmbH',
                    'registered_address'=>'Ring 1', 'country_or_territory'=>'DE',
                ]);
                foreach ($suffixes as $index => $suffix) {
                    $host = $label.'.'.$suffix;
                    $i = $bundle * count($suffixes) + $index;
                    $domain = sprintf('00000000-0001-4000-8000-%012d', $i);
                    $finding = sprintf('00000000-0002-4000-8000-%012d', $i);
                    $run = sprintf('00000000-0003-4000-8000-%012d', $i);
                    $this->db->insert('domain', ['id'=>$domain, 'hostname'=>$host, 'authorized'=>0] + $dates);
                    $this->db->insert('finding', [
                        'id'=>$finding, 'domain_id'=>$domain, 'title'=>'Snapshot fixture', 'type'=>'unclassified',
                        'status'=>'verified', 'severity'=>'low', 'url'=>'https://'.$host.'/catalog', 'method'=>'GET',
                    ] + $dates);
                    $this->db->insert('disclosure_stage_run', [
                        'id'=>$run, 'finding_id'=>$finding, 'target'=>3, 'stage'=>2, 'state'=>'running',
                        'basis'=>hash('sha256', $host), 'details'=>'{"language":"de"}', 'history'=>'[]', 'updated_at'=>$fetchedAt->getTimestamp(),
                    ]);
                    $this->db->insert('contact_work_item', ['finding_id'=>$finding, 'added_at'=>$fetchedAt->getTimestamp()]);
                    $directory->recordHost($operator, 'operator', new OperatorEvidence($host, 'https://'.$host.'/impressum',
                        'host operator', hash('sha256', $host), $fetchedAt));

                    $result = [
                        'status'=>'found', 'queried_domain'=>$host, 'source'=>'https://'.$host.'/impressum',
                        'metadata'=>['local_page'=>'imprint'],
                        'contacts'=>[['channel'=>'email', 'value'=>'contact@'.$host, 'quote'=>str_repeat('Company contact. ', 32)]],
                    ];
                    $history = ReportRoundCatalog::json($result + ['excerpt'=>str_repeat('Company contact. ', 340)]);
                    for ($attempt = 0; $attempt < 53; ++$attempt) {
                        $this->db->insert('contact_discovery', [
                            'id'=>sprintf('00000000-0004-4000-8000-%012d', $i * 53 + $attempt),
                            'finding_id'=>$finding, 'provider'=>'security_txt',
                            'fetched_at'=>$fetchedAt->modify('-'.(52 - $attempt).' weeks')->format('Y-m-d H:i:s'),
                            'result'=>$attempt === 52
                                ? ReportRoundCatalog::json($result + ['expires'=>'2099-01-01T00:00:00Z'])
                                : $history,
                        ]);
                    }
                }
            }
        });

        memory_reset_peak_usage();
        $snapshot = $this->decisions->prepareRefresh('00000000-0003-4000-8000-000000000000')['snapshot'];
        self::assertLessThan(96 * 1024 * 1024, memory_get_peak_usage(true));
        self::assertCount(25, $snapshot['input']['members']);
        // Snapshot hash produced by Live (6897c5c) with this fixture.
        self::assertSame('c7d515975001dfe303a3d7fc5d293c8e316ab79522f3c05e2a6884f0cab7b305', $snapshot['hash']);
    }

    public function testStageCountsAndDiscardsBundlePreparationAfterConcurrentWrite(): void
    {
        $a = $this->addCase('versioned-shop.de');
        $this->addCase('versioned-shop.fr');
        $run = $this->runFor($a);
        $peer = DriverManager::getConnection(['driver'=>'pdo_sqlite','path'=>APP_TEST_ROOT.'/database.sqlite']);
        $peer->executeStatement('PRAGMA busy_timeout=0');
        $changed = false;
        $lower = static function (?string $value) use ($peer, &$changed): ?string {
            if (!$changed && $value === 'versioned-shop.de') {
                foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                    if (($frame['class'] ?? null) !== BundleCandidateFinder::class || $frame['function'] !== 'forRun') continue;
                    $peer->insert('setting', ['id'=>'fixture_concurrent_write','value'=>'1','updated_at'=>date('Y-m-d H:i:s')]);
                    $changed = true;
                    break;
                }
            }
            return $value === null ? null : strtolower($value);
        };
        $native = $this->db->getNativeConnection();
        $native instanceof \PDO ? $native->sqliteCreateFunction('lower', $lower, 1) : $native->createFunction('lower', $lower, 1);
        try {
            self::assertNull($this->queue->once());
            self::assertTrue($changed);
            $metrics = $this->queue->phaseMetrics();
            self::assertSame(1, $metrics['bundle_finder_count']);
            self::assertSame(1, $metrics['bundle_prepare_count']);
            self::assertSame(1, $metrics['data_version_discards']);
            self::assertGreaterThan(0, $metrics['bundle_finder_us']);
            self::assertGreaterThanOrEqual($metrics['bundle_finder_us'], $metrics['bundle_prepare_us']);
            self::assertSame($run, $this->runFor($a));
            self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM disclosure_bundle_proposal'));

            $this->queue->once();
            self::assertArrayNotHasKey('data_version_discards', $this->queue->phaseMetrics());
            self::assertCount(2, $this->proposalFor($a)['members']);
        } finally {
            $peer->close();
        }
    }

    public function testPartialBundleLeavesTheTwoUnselectedHostsEligibleToCombine(): void
    {
        $de = $this->addCase('example-shop.de', 3);
        $fr = $this->addCase('example-shop.fr', 4);
        $com = $this->addCase('example-shop.com', 5);
        $net = $this->addCase('example-shop.net');
        $outside = $this->addCase('independent-store.net');
        $this->recordOperator(['example-shop.de','example-shop.fr']);
        $this->recordOperator(['example-shop.com'], 'DE:HRB:61428');

        $deRun = $this->runFor($de);
        $frRun = $this->runFor($fr);
        $comRun = $this->runFor($com);
        $netRun = $this->runFor($net);
        $outRun = $this->runFor($outside);
        $snapshot = $this->finder->forRun($deRun['id']);
        self::assertSame($snapshot['hash'], $this->finder->forRun($frRun['id'])['hash']);
        self::assertSame($snapshot['hash'], $this->finder->forRun($comRun['id'])['hash']);
        self::assertNull($this->finder->forRun($outRun['id']));
        self::assertSame(['example-shop.com','example-shop.de','example-shop.fr','example-shop.net'], array_column($snapshot['input']['members'], 'host'));
        self::assertSame([], $snapshot['input']['members'][1]['signals']['application']);
        self::assertNotEmpty($snapshot['input']['members'][1]['counterEvidence']);
        self::assertFalse($snapshot['input']['autoEligible']);

        $this->queue->once();
        $proposal = $this->proposalFor($de);
        self::assertSame($snapshot['hash'], $proposal['input_hash']);
        self::assertSame($frRun['id'], $this->queue->decideOperatorBundle($proposal['id'], $proposal['revision'], 'bundle', [$deRun['id'], $frRun['id']]));
        self::assertSame($frRun['id'], $this->runFor($de)['id']);
        self::assertSame($comRun['id'], $this->runFor($com)['id']);
        self::assertSame($outRun['id'], $this->runFor($outside)['id']);
        $decided = $this->decisions->get($proposal['id']);
        self::assertSame('decided', $decided['status']);
        self::assertSame('bundle', $decided['decision']);
        self::assertSame([$comRun['id']=>0,$deRun['id']=>1,$frRun['id']=>1,$netRun['id']=>0], array_map(static fn (array $member): int => (int) $member['selected'], $decided['members']));
        self::assertTrue($this->finder->separated(['example-shop.de'], ['example-shop.com']));
        self::assertFalse($this->finder->separated(['example-shop.com'], ['example-shop.net']));
        self::assertSame(['example-shop.com','example-shop.net'],
            array_column($this->finder->forRun($comRun['id'])['input']['members'], 'host'));
        self::assertSame(2, $this->runFor($fr)['stage']);
        self::assertSame('de', $this->runFor($fr)['details']['language']);
        self::assertCount(1, $this->runFor($fr)['details']['members']);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt'));
    }

    public function testNewRunIdsSupersedeTheOldOpenProposalAndCanBeApplied(): void
    {
        $a = $this->addCase('example-shop.de', 4);
        $b = $this->addCase('example-shop.fr', 4);
        $this->recordOperator(['example-shop.de','example-shop.fr']);
        $previous = $this->refreshProposal($this->runFor($a)['id']);
        $newIds = [];
        foreach ([$a, $b] as $case) {
            $oldRun = $this->runFor($case)['id'];
            self::getContainer()->get(FollowUpService::class)->save($case, ['checks_blocked'=>'1']);
            $run = $this->queue->enqueue($case, 4);
            self::assertNotSame($oldRun, $run['id']);
            $this->db->update('disclosure_stage_run', ['stage'=>2], ['id'=>$run['id']]);
            $newIds[] = $run['id'];
        }

        $this->queue->once();
        $proposal = $this->proposalFor($a);
        self::assertSame('superseded', $this->decisions->get($previous['id'])['status']);
        self::assertSame($newIds, array_keys($proposal['members']));
        self::assertSame($newIds[0], $this->queue->decideOperatorBundle($proposal['id'], $proposal['revision'], 'bundle', $newIds));
        self::assertSame($newIds[0], $this->runFor($b)['id']);
    }

    public function testReplacementFindingsSupersedeAnOpenProposalForTheSameHosts(): void
    {
        $hosts = ['example-shop.de', 'example-shop.fr'];
        [$a, $b] = array_map($this->addCase(...), $hosts);
        $previous = $this->refreshProposal($this->runFor($a)['id']);
        $worklist = self::getContainer()->get(ContactWorklist::class);
        $worklist->remove($a->getId());
        $worklist->remove($b->getId());
        [$newA, $newB] = array_map(fn (string $host) => $this->addCase($host, path: '/other'), $hosts);

        $proposal = $this->refreshProposal($this->runFor($newA)['id']);
        self::assertSame('superseded', $this->decisions->get($previous['id'])['status']);
        self::assertSame([$newA->getId(), $newB->getId()], array_column($proposal['members'], 'finding_id'));
        self::assertSame('pending', $proposal['status']);
    }

    public function testWorkerCandidateReadsLeaveTheSqliteWriterAvailable(): void
    {
        $a = $this->addCase('example-shop.de');
        $this->addCase('example-shop.fr');
        $peer = DriverManager::getConnection(['driver'=>'pdo_sqlite','path'=>APP_TEST_ROOT.'/database.sqlite']);
        $peer->executeStatement('PRAGMA busy_timeout=0');
        $reads = 0;
        $lower = static function (?string $value) use ($peer, &$reads): ?string {
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                if (($frame['class'] ?? null) !== BundleCandidateFinder::class || $frame['function'] !== 'forRun') continue;
                $peer->executeStatement('BEGIN IMMEDIATE');
                $peer->executeStatement('ROLLBACK');
                ++$reads;
                break;
            }
            return $value === null ? null : strtolower($value);
        };
        $native = $this->db->getNativeConnection();
        $native instanceof \PDO ? $native->sqliteCreateFunction('lower', $lower, 1) : $native->createFunction('lower', $lower, 1);
        try {
            $this->queue->once();
            $this->queue->once(); // Refresh a held run too.
            self::assertGreaterThan(0, $reads);
            self::assertCount(2, $this->proposalFor($a)['members']);
        } finally {
            $peer->close();
        }
    }

    #[DataProvider('missingSchemaObjects')]
    public function testIncompleteSchemaBlocksCrossTldAutomation(string $ddl): void
    {
        $this->db->executeStatement('DROP TRIGGER delete_case_operator_bundle');
        $this->db->executeStatement($ddl);
        self::assertFalse($this->finder->available());

        $a = $this->addCase('example-shop.de');
        $b = $this->addCase('example-shop.fr');
        $this->publishMailbox($a);
        $this->publishMailbox($b);
        self::assertSame([], $this->queue->bundleMailboxesPreview()['groups']);
        for ($i = 0; $i < 4; ++$i) $this->queue->once();
        self::assertSame('operator_bundle_review', $this->runFor($a)['reason']);
        self::assertSame('operator_bundle_review', $this->runFor($b)['reason']);
        self::assertNull($this->runFor($b)['details']['operatorBundleProposal']);
        $this->assertWritersHeld($this->writerActions($b));
    }

    public static function missingSchemaObjects(): array
    {
        return [
            'proposal table'=>['DROP TABLE disclosure_bundle_proposal'],
            'member table'=>['DROP TABLE disclosure_bundle_proposal_member'],
            'spend column'=>['ALTER TABLE disclosure_spend DROP COLUMN operator_bundle'],
        ];
    }

    public function testDeletingFindingsOnlyCleansTheirMembersAndEmptyProposalsWithForeignKeysDisabled(): void
    {
        $a = $this->addCase('example-shop.de');
        $b = $this->addCase('example-shop.fr');
        $c = $this->addCase('other-shop.de');
        $this->addCase('other-shop.fr');
        $deleted = $this->refreshProposal($this->runFor($a)['id']);
        $retained = $this->refreshProposal($this->runFor($c)['id']);

        $this->db->executeStatement('PRAGMA foreign_keys=OFF');
        try {
            $this->db->delete('finding', ['id'=>$b->getId()]);
            $surviving = $this->decisions->get($deleted['id']);
            self::assertSame([$a->getId()], array_column($surviving['members'] ?? [], 'finding_id'));
            $this->db->delete('finding', ['id'=>$a->getId()]);
            self::assertNull($this->decisions->get($deleted['id']));
            self::assertSame([$retained['id']], $this->db->fetchFirstColumn('SELECT DISTINCT proposal_id FROM disclosure_bundle_proposal_member'));
        } finally {
            $this->db->executeStatement('PRAGMA foreign_keys=ON');
        }
    }
}
