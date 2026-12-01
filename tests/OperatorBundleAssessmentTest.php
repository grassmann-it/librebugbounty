<?php

declare(strict_types=1);

namespace App\Tests;

use App\Pipeline\Operator\{BundleCandidateFinder, OperatorDirectory};
use App\Repository\FindingRepository;
use App\Service\{DisclosureBudget, DisclosureGrouping, DisclosureStageGuard, OperatorBundleAssessment, OperatorBundleDecision,
    ReportRoundAdapter, ReportRoundCatalog, SettingsService};
use App\Tests\Support\OperatorBundleTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\HttpClient\{MockHttpClient, Response\MockResponse};

final class OperatorBundleAssessmentTest extends OperatorBundleTestCase
{
    private ReportRoundCatalog $catalog;

    protected function setUp(): void
    {
        parent::setUp();
        $path = APP_TEST_ROOT.'/operator-assessment-catalog.json';
        file_put_contents($path, ReportRoundCatalog::json([
            'parallel'=>2,'budgetMicroUsd'=>1000000,
            'connections'=>['test'=>['protocol'=>'chat-completions','enabled'=>true,'endpoint'=>'https://models.example.org/v1/chat/completions',
                'billing'=>'metered','host'=>'Fixture','region'=>'Fixture','parallel'=>2]],
            'profiles'=>['operator-test'=>['connection'=>'test','model'=>'operator-test','origin'=>'Fixture','roles'=>['reviewer'],
                'context'=>16000,'output'=>3072,'price'=>['source'=>'Fixture','checked'=>'2026-11-28','currency'=>'USD',
                    'input'=>100,'cached'=>100,'output'=>300]]],
        ]));
        $this->catalog = new ReportRoundCatalog($path);
    }

    public function testSecondWorkerAndRetryOnlySeeOneBudgetReservationAndOneDispatch(): void
    {
        $proposal = $this->pendingProposal();
        $peerHttp = new MockHttpClient();
        $peerDb = DriverManager::getConnection(['driver'=>'pdo_sqlite','path'=>APP_TEST_ROOT.'/database.sqlite']);
        try {
            $peer = $this->assessment($peerDb, $peerHttp);
            $http = new MockHttpClient(function (string $method, string $url, array $options) use ($peer, $proposal): MockResponse {
                self::assertFalse($this->db->isTransactionActive());
                self::assertSame('running', $this->decisions->get($proposal['id'])['assessment_state']);
                self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM disclosure_spend'));
                $this->db->update('disclosure_bundle_proposal', ['assessment_started_at'=>time() - 200], ['id'=>$proposal['id']]);
                $peer->assess($proposal['id']);
                self::assertSame('running', $this->decisions->get($proposal['id'])['assessment_state']);
                return $this->modelResponse($options);
            });
            $service = $this->assessment($this->db, $http);
            $service->assess($proposal['id']);
            $service->assess($proposal['id']);
            $peer->assess($proposal['id']);
            self::assertSame(1, $http->getRequestsCount());
            self::assertSame(0, $peerHttp->getRequestsCount());
            self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM disclosure_spend'));
            self::assertSame(24, (int) $this->db->fetchOne('SELECT charged FROM disclosure_spend'));
            $finished = $this->decisions->get($proposal['id']);
            self::assertSame('assessed', $finished['status']);
            self::assertSame(['same','same'], array_column($finished['members'], 'verdict'));
        } finally {
            $peerDb->close();
        }
    }

    public function testUnknownEvidenceAndModelFailureRequireManualDecision(): void
    {
        foreach (['invalid_output','failed'] as $failure) {
            $proposal = $this->pendingProposal($failure === 'invalid_output' ? 'example-shop' : 'second-shop');
            $http = new MockHttpClient(fn (string $method, string $url, array $options): MockResponse => $failure === 'invalid_output'
                ? $this->modelResponse($options, unknown: true) : new MockResponse('', ['http_code'=>503]));
            $service = $this->assessment($this->db, $http);
            $service->assess($proposal['id']);
            $service->assess($proposal['id']);
            $result = $this->decisions->get($proposal['id']);
            self::assertSame('assessed', $result['status']);
            self::assertSame('manual', $result['assessment_state']);
            self::assertSame($failure, $result['assessment_issue']);
            self::assertSame([null,null], array_column($result['members'], 'verdict'));
            self::assertSame(1, $http->getRequestsCount());
        }
    }

    public function testValidMeteredAnswerWithoutUsageRequiresManualDecision(): void
    {
        $a = $this->addCase('example-shop.de');
        $b = $this->addCase('example-shop.fr');
        $this->recordOperator(['example-shop.de','example-shop.fr']);
        $this->publishMailbox($a);
        $this->publishMailbox($b);
        self::getContainer()->get(SettingsService::class)->save([OperatorBundleAssessment::ROUTE=>'operator-test']);
        $proposal = $this->refreshProposal($this->runFor($a)['id']);
        $http = new MockHttpClient(fn (string $method, string $url, array $options): MockResponse =>
            $this->modelResponse($options, proofKind: 'host_scope', usage: false));
        $this->assessment($this->db, $http)->assess($proposal['id']);

        $result = $this->decisions->get($proposal['id']);
        self::assertTrue($result['input']['autoEligible']);
        self::assertSame(['same','same'], array_column($result['members'], 'verdict'));
        self::assertSame('manual', $result['assessment_state']);
        self::assertSame('cost_unknown', $result['assessment_issue']);
        self::assertFalse($this->decisions->canAutoApply($result));
        self::assertSame(['charged'=>null], $this->db->fetchAssociative('SELECT charged FROM disclosure_spend'));
        $this->db->update('disclosure_bundle_proposal', ['assessment_state'=>'done', 'assessment_issue'=>null], ['id'=>$proposal['id']]);
        self::assertFalse($this->decisions->canAutoApply($this->decisions->get($proposal['id'])));
        for ($i = 0; $i < 4; ++$i) $this->queue->once();
        self::assertSame('assessed', $this->decisions->get($proposal['id'])['status']);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
    }

    public function testUnexpectedCatalogErrorIsHandledByTheWorker(): void
    {
        $proposal = $this->pendingProposal();
        $dir = APP_TEST_ROOT.'/ai-setup';
        if (!is_dir($dir)) mkdir($dir, 0700);
        $path = $dir.'/connections.json';
        file_put_contents($path, '{');
        chmod($path, 0600);
        try {
            $this->queue->once();
            $result = $this->decisions->get($proposal['id']);
            self::assertSame('assessed', $result['status']);
            self::assertSame('manual', $result['assessment_state']);
            self::assertSame('failed', $result['assessment_issue']);
            for ($i = 0; $i < 4; ++$i) $this->queue->once();
            self::assertSame($result['revision'], $this->decisions->get($proposal['id'])['revision']);
            self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM disclosure_spend'));
        } finally {
            unlink($path);
        }
    }

    public function testLateAnswerAfterEvidenceChangeIsDiscarded(): void
    {
        $proposal = $this->pendingProposal();
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->recordOperator(['example-shop.de','example-shop.fr']);
            return $this->modelResponse($options);
        });
        $service = $this->assessment($this->db, $http);
        $service->assess($proposal['id']);
        $result = $this->decisions->get($proposal['id']);
        self::assertSame('assessed', $result['status']);
        self::assertSame('changed', $result['assessment_issue']);
        self::assertSame([null,null], array_column($result['members'], 'verdict'));
        self::assertTrue($this->finder->hasHold(['example-shop.fr']));
        $new = $this->refreshProposal($proposal['lead_run_id']);
        self::assertNotSame($proposal['input_hash'], $new['input_hash']);
        self::assertSame('superseded', $this->decisions->get($proposal['id'])['status']);
        self::assertSame('pending', $new['status']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM disclosure_spend'));
    }

    public function testPositiveHostProofsAllowOneAutomaticBundleAndOneWriter(): void
    {
        $a = $this->addCase('example-shop.de', 3);
        $b = $this->addCase('example-shop.fr', 4);
        $this->recordOperator(['example-shop.de','example-shop.fr']);
        $this->publishMailbox($a);
        $this->publishMailbox($b);
        self::getContainer()->get(SettingsService::class)->save([OperatorBundleAssessment::ROUTE=>'operator-test']);
        $proposal = $this->refreshProposal($this->runFor($a)['id']);
        $http = new MockHttpClient(fn (string $method, string $url, array $options): MockResponse =>
            $this->modelResponse($options, proofKind: 'host_scope'));
        $this->assessment($this->db, $http)->assess($proposal['id']);
        self::assertTrue($this->decisions->canAutoApply($this->decisions->get($proposal['id'])));

        $this->queue->once();
        $decided = $this->decisions->get($proposal['id']);
        self::assertSame('bundle', $decided['decision']);
        self::assertSame('automatic', $decided['decided_by']);
        self::assertSame($this->runFor($b)['id'], $this->runFor($a)['id']);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt'));
        for ($i = 0; $i < 4 && !isset($this->runFor($b)['details']['writer']); ++$i) $this->queue->once();
        self::assertArrayHasKey('writer', $this->runFor($b)['details']);
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM ai_text_job WHERE kind='writer'"));
        self::assertSame(2, (int) $this->db->fetchOne("SELECT COUNT(*) FROM pipeline_claim
            WHERE item_id=? AND resource_key LIKE 'finding:%' AND released_at IS NULL", [$this->runFor($b)['id']]));
    }

    public function testSameIndependentlyPublishedMailboxAndLegalNameCanSupplyRecipient(): void
    {
        $a = $this->addCase('example-shop.de', 3);
        $b = $this->addCase('example-shop.fr', 3);
        $this->publishMailbox($a, select: false, legal: true);
        $this->publishMailbox($b, select: false, legal: true);
        self::getContainer()->get(SettingsService::class)->save([OperatorBundleAssessment::ROUTE=>'operator-test']);
        $proposal = $this->refreshProposal($this->runFor($a)['id']);
        $http = new MockHttpClient(fn (string $method, string $url, array $options): MockResponse =>
            $this->modelResponse($options, proofKind: 'published_mailbox'));
        $this->assessment($this->db, $http)->assess($proposal['id']);
        self::assertTrue($this->decisions->canAutoApply($this->decisions->get($proposal['id'])));
        $this->queue->once();
        self::assertSame('bundle', $this->decisions->get($proposal['id'])['decision']);
        self::assertSame(2, (int) $this->db->fetchOne("SELECT COUNT(*) FROM finding_contact_route WHERE destination='security@example-shop.de'"));
    }

    private function pendingProposal(string $label = 'example-shop'): array
    {
        $a = $this->addCase($label.'.de');
        $this->addCase($label.'.fr');
        self::getContainer()->get(SettingsService::class)->save([OperatorBundleAssessment::ROUTE=>'operator-test']);
        return $this->refreshProposal($this->runFor($a)['id']);
    }

    private function assessment(Connection $db, MockHttpClient $http): OperatorBundleAssessment
    {
        $container = self::getContainer();
        $finder = new BundleCandidateFinder($db, new DisclosureStageGuard($db, new OperatorDirectory($db)),
            $container->get(FindingRepository::class), $container->get(DisclosureGrouping::class));
        return new OperatorBundleAssessment($db, new OperatorBundleDecision($db, $finder), $this->catalog,
            new ReportRoundAdapter($http), new DisclosureBudget($db));
    }

    private function modelResponse(array $options, bool $unknown = false, ?string $proofKind = null, bool $usage = true): MockResponse
    {
        $request = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
        $input = json_decode($request['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
        $members = [];
        foreach ($input['members'] as $member) {
            $evidence = $proofKind !== null ? array_filter($member['evidence'], static fn (array $entry): bool => $entry['kind'] === $proofKind)
                : $member['evidence'];
            $members[] = ['id'=>$member['id'], 'verdict'=>'same',
                'evidenceIds'=>[$unknown ? 'unknown-id' : array_key_first($evidence)],
                'counterEvidenceIds'=>[], 'rationale'=>'Synthetic fixture evidence.'];
        }
        return new MockResponse(ReportRoundCatalog::json(['model'=>'operator-test',
            'choices'=>[['finish_reason'=>'stop','message'=>['role'=>'assistant','content'=>ReportRoundCatalog::json(compact('members'))]]],
        ] + ($usage ? ['usage'=>['prompt_tokens'=>120,'completion_tokens'=>40]] : [])));
    }
}
