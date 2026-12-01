<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\StageOperatorBundleDecideCommand;
use App\Controller\OperatorBundleController;
use App\Service\{AiConnectionStore, ContactWorklist, ModelRouteOverview, OperatorBundleAssessment, OperatorBundleDecision};
use App\Tests\Support\{OperatorBundleTestCase, RecipientDnsFixture};
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\{Request, Response, Session\Session, Session\Storage\MockArraySessionStorage};

final class StageBundleDecisionTest extends OperatorBundleTestCase
{
    #[TestWith(['accept', 'bundle'])]
    #[TestWith(['reject', 'separate'])]
    public function testCrossTldProposalDecisionCliRequiresThePreviewRevision(string $decision, string $stored): void
    {
        $a = $this->addCase('example-shop.de', 4);
        $b = $this->addCase('example-shop.fr', 4);
        $this->recordOperator(['example-shop.de', 'example-shop.fr']);
        $this->queue->once();
        $proposal = $this->proposalFor($a);
        $lead = $this->runFor($b)['id'];
        $command = new CommandTester(new StageOperatorBundleDecideCommand($this->queue, $this->decisions));
        $args = ['--proposal'=>$proposal['id'], '--decision'=>$decision];
        if ($decision === 'accept') $args['--lead'] = 'example-shop.fr';
        self::assertSame(0, $command->execute($args + ['--dry-run'=>true]), $command->getDisplay());
        $preview = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('preview', $preview['status']);
        self::assertSame($proposal, $this->decisions->get($proposal['id']));
        self::assertSame(2, $command->execute($args + ['--yes'=>true]));
        self::assertSame(1, $command->execute($args + ['--yes'=>true, '--revision'=>str_repeat('0', 64)]));
        self::assertSame($proposal, $this->decisions->get($proposal['id']));
        self::assertSame(0, $command->execute($args + ['--yes'=>true, '--revision'=>$preview['revision']]), $command->getDisplay());
        $saved = $this->decisions->get($proposal['id']);
        self::assertSame($stored, $saved['decision']);
        self::assertSame($decision === 'accept' ? $lead : null, $saved['applied_run_id']);
        $run = $this->runFor($b);
        self::assertSame('operator_bundle_decide', end($run['history'])['operation']);
        self::assertSame(1, $command->execute($args + ['--yes'=>true, '--revision'=>$preview['revision']]));
    }

    #[TestWith(['accept', 'bundle'])]
    #[TestWith(['reject', 'separate'])]
    public function testCliRebuildsStaleProposalAndReturnsFreshDecisionRevision(string $decision, string $stored): void
    {
        $a = $this->addCase('example-shop.de', 4);
        $b = $this->addCase('example-shop.fr', 4);
        $this->recordOperator(['example-shop.de', 'example-shop.fr']);
        $this->queue->once();
        $old = $this->proposalFor($a);
        $command = new CommandTester(new StageOperatorBundleDecideCommand($this->queue, $this->decisions));
        $args = ['--proposal'=>$old['id'], '--decision'=>$decision];
        self::assertSame(0, $command->execute($args), $command->getDisplay());
        $original = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);

        $lead = $this->runFor($b)['id'];
        $this->db->update('disclosure_stage_run', ['target'=>5], ['id'=>$lead]);
        $version = $this->decisions->dataVersion();
        self::assertSame(1, $command->execute($args));
        self::assertSame(['status'=>'rejected', 'code'=>'changed'], json_decode($command->getDisplay(), true));
        self::assertSame(1, $command->execute($args + ['--yes'=>true, '--revision'=>$original['revision']]));

        $rebuild = ['--proposal'=>$old['id'], '--rebuild'=>true];
        self::assertSame(0, $command->execute($rebuild), $command->getDisplay());
        $plan = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('preview', $plan['status']);
        self::assertSame($old['id'], $plan['previous_proposal']);
        self::assertNotSame($old['id'], $plan['proposal']);
        self::assertNull($this->decisions->get($plan['proposal']));
        self::assertSame($old, $this->decisions->get($old['id']));
        self::assertSame($version, $this->decisions->dataVersion());

        $this->db->update('disclosure_stage_run', ['target'=>3], ['id'=>$this->runFor($a)['id']]);
        self::assertSame(1, $command->execute($rebuild + ['--yes'=>true, '--revision'=>$plan['revision']]));
        self::assertSame(['status'=>'rejected', 'code'=>'changed'], json_decode($command->getDisplay(), true));
        self::assertNull($this->decisions->get($plan['proposal']));
        self::assertSame($old, $this->decisions->get($old['id']));
        self::assertSame(0, $command->execute($rebuild), $command->getDisplay());
        $plan = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $command->execute($rebuild + ['--yes'=>true, '--revision'=>$plan['revision']]), $command->getDisplay());
        $fresh = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('rebuilt', $fresh['status']);
        self::assertSame('reject', $fresh['decision']);
        self::assertSame($plan['proposal'], $fresh['proposal']);
        self::assertSame('superseded', $this->decisions->get($old['id'])['status']);
        $proposal = $this->proposalFor($b);
        self::assertSame($fresh['proposal'], $proposal['input_hash']);
        self::assertSame($lead, $proposal['lead_run_id']);
        self::assertSame($proposal['input_hash'], $this->decisions->current($proposal)['hash']);
        self::assertSame($proposal['id'], $this->proposalFor($a)['id']);

        $args['--proposal'] = $fresh['proposal'];
        if ($decision === 'accept') {
            self::assertSame(0, $command->execute($args), $command->getDisplay());
            $fresh = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('example-shop.fr', $fresh['lead']);
        }
        self::assertNotSame($original['revision'], $fresh['revision']);
        self::assertSame(0, $command->execute($args + ['--yes'=>true, '--revision'=>$fresh['revision']]), $command->getDisplay());
        $saved = $this->decisions->get($proposal['id']);
        self::assertSame($stored, $saved['decision']);
        self::assertSame($decision === 'accept' ? $lead : null, $saved['applied_run_id']);
    }

    public function testCliRebuildCanUseSurvivingRunsAfterLosingTheLead(): void
    {
        $a = $this->addCase('example-shop.de', 5);
        $b = $this->addCase('example-shop.fr');
        $c = $this->addCase('example-shop.net');
        $this->queue->once();
        $old = $this->proposalFor($b);
        self::assertSame($this->runFor($a)['id'], $old['lead_run_id']);
        self::getContainer()->get(ContactWorklist::class)->remove($a->getId());

        $command = new CommandTester(new StageOperatorBundleDecideCommand($this->queue, $this->decisions));
        $rebuild = ['--proposal'=>$old['id'], '--rebuild'=>true];
        self::assertSame(0, $command->execute($rebuild), $command->getDisplay());
        $preview = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['example-shop.fr', 'example-shop.net'], $preview['hosts']);
        self::assertSame(0, $command->execute($rebuild + ['--yes'=>true, '--revision'=>$preview['revision']]), $command->getDisplay());
        self::assertSame('superseded', $this->decisions->get($old['id'])['status']);
        self::assertSame($preview['proposal'], $this->proposalFor($b)['id']);
        self::assertSame($preview['proposal'], $this->proposalFor($c)['id']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCliAcceptsRebuiltProposalOnlyIfTheReviewedInputsSurviveAConcurrentWrite(bool $changesProposal): void
    {
        $a = $this->addCase('example-shop.be', 4);
        $b = $this->addCase('example-shop.nl', 4);
        $this->recordOperator(['example-shop.be', 'example-shop.nl']);
        $this->publishMailbox($a, 'security@example-shop.be');
        $this->queue->once();
        $old = $this->proposalFor($a);
        $lead = $this->runFor($a)['id'];
        $this->db->update('disclosure_stage_run', ['target'=>5], ['id'=>$lead]);

        $command = new CommandTester(new StageOperatorBundleDecideCommand($this->queue, $this->decisions));
        $rebuild = ['--proposal'=>$old['id'], '--rebuild'=>true];
        self::assertSame(0, $command->execute($rebuild), $command->getDisplay());
        $plan = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertNotSame($old['id'], $plan['proposal']);
        self::assertSame(0, $command->execute($rebuild + ['--yes'=>true, '--revision'=>$plan['revision']]), $command->getDisplay());
        $rebuilt = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);

        $args = ['--proposal'=>$rebuilt['proposal'], '--decision'=>'accept'];
        self::assertSame(0, $command->execute($args), $command->getDisplay());
        $preview = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $command->execute($args), $command->getDisplay());
        self::assertSame($preview, json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR));

        $peer = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'path'=>APP_TEST_ROOT.'/database.sqlite']);
        $dns = self::getContainer()->get(RecipientDnsFixture::class);
        $wrote = false;
        $dns->beforeLookup = static function () use ($peer, $lead, $changesProposal, &$wrote): void {
            if ($wrote) return;
            if ($changesProposal) {
                $peer->update('disclosure_stage_run', ['target'=>4], ['id'=>$lead]);
            } else {
                $peer->insert('setting', ['id'=>'fixture_unrelated_write', 'value'=>'1', 'updated_at'=>date('Y-m-d H:i:s')]);
            }
            $wrote = true;
        };
        try {
            self::assertSame($changesProposal ? 1 : 0,
                $command->execute($args + ['--yes'=>true, '--revision'=>$preview['revision']]), $command->getDisplay());
            self::assertTrue($wrote);
        } finally {
            $dns->beforeLookup = null;
            $peer->close();
        }
        $saved = $this->decisions->get($rebuilt['proposal']);
        if ($changesProposal) {
            self::assertSame(['status'=>'rejected', 'code'=>'changed'], json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
            self::assertNull($saved['decision']);
            self::assertNotSame($lead, $this->runFor($b)['id']);
            return;
        }
        self::assertSame('bundle', $saved['decision']);
        self::assertSame($lead, $saved['applied_run_id']);
        self::assertSame($lead, $this->runFor($b)['id']);
    }

    public function testCliAcceptSelectionNamesTheMissingSecondMember(): void
    {
        $a = $this->addCase('example-shop.de');
        $b = $this->addCase('example-shop.fr');
        $this->queue->once();
        $proposal = $this->proposalFor($a);
        $this->queue->decideOperatorBundle($proposal['id'], $proposal['revision'], 'defer', []);
        self::getContainer()->get(ContactWorklist::class)->remove($b->getId());
        $survivor = $this->refreshProposal($this->runFor($a)['id']);
        self::assertCount(1, $survivor['members']);

        $command = new CommandTester(new StageOperatorBundleDecideCommand($this->queue, $this->decisions));
        $args = ['--proposal'=>$survivor['id'], '--decision'=>'accept'];
        self::assertSame(1, $command->execute($args));
        self::assertSame(['status'=>'rejected', 'code'=>'selection',
            'message'=>'A second current proposal member is required to accept this bundle.'],
            json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testCliAcceptSelectionNamesAnIneligibleLeadAndAcceptsAnEligibleLead(): void
    {
        $this->addCase('example-shop.be', 4);
        $lead = $this->addCase('example-shop.nl', 4);
        $this->addCase('example-shop.fr', 3);
        $this->recordOperator(['example-shop.be', 'example-shop.fr', 'example-shop.nl']);
        $this->queue->once();
        $proposal = $this->proposalFor($lead);
        $command = new CommandTester(new StageOperatorBundleDecideCommand($this->queue, $this->decisions));
        $args = ['--proposal'=>$proposal['id'], '--decision'=>'accept'];

        self::assertSame(1, $command->execute($args + ['--lead'=>'example-shop.fr']));
        self::assertSame(['status'=>'rejected', 'code'=>'selection',
            'message'=>'example-shop.fr is ineligible as lead. Choose --lead=<host> from the proposal members with the highest target.'],
            json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR));

        $args['--lead'] = 'Example-Shop.NL.';
        self::assertSame(0, $command->execute($args), $command->getDisplay());
        $preview = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('example-shop.nl', $preview['lead']);
        self::assertSame(0, $command->execute($args + ['--yes'=>true, '--revision'=>$preview['revision']]), $command->getDisplay());
        self::assertSame($this->runFor($lead)['id'], $this->decisions->get($proposal['id'])['applied_run_id']);
    }

    public function testCliRejectReleasesBothRunsWhenAcceptPreviewReportsBundleProof(): void
    {
        $a = $this->addCase('example-shop.de');
        $b = $this->addCase('example-shop.fr');
        $this->queue->once();
        $proposal = $this->proposalFor($a);
        $command = new CommandTester(new StageOperatorBundleDecideCommand($this->queue, $this->decisions));
        $args = ['--proposal'=>$proposal['id']];
        $version = $this->decisions->dataVersion();
        self::assertSame(1, $command->execute($args + ['--decision'=>'accept']));
        self::assertSame(['status'=>'rejected', 'code'=>'bundle_proof'], json_decode($command->getDisplay(), true));

        $args['--decision'] = 'reject';
        self::assertSame(0, $command->execute($args), $command->getDisplay());
        $preview = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('preview', $preview['status']);
        self::assertSame(['example-shop.de', 'example-shop.fr'], $preview['hosts']);
        self::assertSame($version, $this->decisions->dataVersion());
        self::assertSame(0, $command->execute($args + ['--yes'=>true, '--revision'=>$preview['revision']]), $command->getDisplay());

        $saved = $this->decisions->get($proposal['id']);
        self::assertSame('decided', $saved['status']);
        self::assertSame('separate', $saved['decision']);
        self::assertTrue($this->finder->separated(['example-shop.de'], ['example-shop.fr']));
        self::assertFalse($this->finder->hasHold($preview['hosts']));
        foreach ([$a, $b] as $case) {
            $run = $this->runFor($case);
            self::assertArrayHasKey($run['id'], $proposal['members']);
            self::assertSame('running', $run['state']);
            self::assertNull($run['reason']);
            $audit = end($run['history']);
            self::assertSame('operator_bundle_decide', $audit['operation']);
            self::assertSame('reject', $audit['decision']);
            self::assertSame($proposal['id'], $audit['proposal']);
            self::assertSame($proposal['revision'], $audit['previousRevision']);
        }
    }

    public function testSeparateSurvivesMailboxAutomationAndRetry(): void
    {
        $a = $this->addCase('example-shop.de', 2);
        $b = $this->addCase('example-shop.fr', 2);
        $this->publishMailbox($a);
        $this->publishMailbox($b);
        $this->queue->once();
        $proposal = $this->proposalFor($a);
        self::assertSame([], $this->queue->bundleMailboxesPreview()['groups']);
        $this->queue->decideOperatorBundle($proposal['id'], $proposal['revision'], 'separate', []);

        $aId = $this->runFor($a)['id'];
        $bId = $this->runFor($b)['id'];
        $this->db->update('disclosure_stage_run', ['state'=>'waiting','reason'=>'contact_decision'], ['id'=>$aId]);
        $retry = $this->queue->pilotRetryPreview('contact_decision', ['example-shop.de']);
        self::assertCount(1, $retry);
        self::assertSame(1, $this->queue->retryPilot('contact_decision', $retry, ['example-shop.de']));
        for ($i = 0; $i < 6; ++$i) $this->queue->once();
        self::assertSame([], $this->queue->bundleMailboxesPreview()['groups']);
        self::assertSame($aId, $this->runFor($a)['id']);
        self::assertSame($bId, $this->runFor($b)['id']);
        self::assertSame('done', $this->runFor($a)['state']);
        self::assertSame('done', $this->runFor($b)['state']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM disclosure_bundle_proposal'));
    }

    public function testDeferHoldsBothWritersAndStalePostIsRejected(): void
    {
        $a = $this->addCase('example-shop.de', 4);
        $b = $this->addCase('example-shop.fr', 5);
        $this->publishMailbox($a);
        $this->publishMailbox($b);
        $this->queue->once();
        $proposal = $this->proposalFor($a);
        $path = OperatorBundleController::PATH.$proposal['id'];
        $session = new Session(new MockArraySessionStorage());
        $page = $this->request($path, $session);
        self::assertSame(200, $page->getStatusCode());
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">'.$page->getContent());
        $labels = (new \DOMXPath($document))->query('//label[input[@name="members[]"]]');
        self::assertCount(2, $labels);
        self::assertStringContainsString('example-shop.de', $labels->item(0)->textContent);
        self::assertStringContainsString('example-shop.fr', $labels->item(1)->textContent);
        self::assertSame('Bei Auswahl aller Fälle · Leitfall · example-shop.fr · Sprache des Leitfalls · Englisch',
            (new \DOMXPath($document))->evaluate('normalize-space(//*[@data-operator-bundle-lead])'));
        preg_match('/name="_token" value="([^"]+)"/', $page->getContent(), $match);
        $form = ['_token'=>html_entity_decode($match[1]),'revision'=>(string) $proposal['revision']];
        self::assertSame(403, $this->request($path, $session, ['decision'=>'defer'] + array_replace($form, ['_token'=>'bad']))->getStatusCode());
        $invalid = $this->request($path, $session, $form + [
            'decision'=>'bundle','members'=>[$this->runFor($a)['id'], 'foreign'],
        ]);
        self::assertSame(400, $invalid->getStatusCode());
        @$document->loadHTML('<?xml encoding="UTF-8">'.$invalid->getContent());
        $retry = new \DOMXPath($document);
        self::assertSame($this->runFor($a)['id'], $retry->evaluate('string(//input[@name="members[]" and @checked]/@value)'));
        self::assertSame('Leitfall · example-shop.de · Sprache des Leitfalls · Deutsch',
            $retry->evaluate('normalize-space(//*[@data-operator-bundle-lead])'));
        self::assertSame(303, $this->request($path, $session, $form + ['decision'=>'defer'])->getStatusCode());
        self::assertSame(409, $this->request($path, $session, $form + ['decision'=>'separate'])->getStatusCode());
        for ($i = 0; $i < 6; ++$i) $this->queue->once();
        foreach ([$a, $b] as $case) {
            $run = $this->runFor($case);
            self::assertSame(2, $run['stage']);
            self::assertSame(OperatorBundleDecision::DEFERRED, $run['reason']);
            self::assertArrayNotHasKey('writer', $run['details']);
        }
        self::assertSame([], $this->queue->bundleMailboxesPreview()['groups']);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
    }

    public function testAcceptedPairWithOpenRecipientStaysInStageTwoWithoutGmailMutations(): void
    {
        $a = $this->addCase('example-shop.de', 4);
        $b = $this->addCase('example-shop.fr', 4);
        $this->recordOperator(['example-shop.de','example-shop.fr']);
        $this->queue->once();
        $proposal = $this->proposalFor($a);
        $aId = $this->runFor($a)['id'];
        self::assertSame($aId, $this->queue->decideOperatorBundle($proposal['id'], $proposal['revision'], 'bundle', array_keys($proposal['members'])));
        self::assertSame($aId, $this->runFor($b)['id']);
        $this->queue->once();
        self::assertSame('contact_decision', $this->runFor($a)['reason']);
        self::assertSame(2, $this->runFor($a)['stage']);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM gmail_draft_attempt'));
    }

    public function testDeferredProposalRemainsHeldWhenEvidenceChanges(): void
    {
        $a = $this->addCase('example-shop.de');
        $b = $this->addCase('example-shop.fr');
        $this->queue->once();
        $proposal = $this->proposalFor($a);
        $this->queue->decideOperatorBundle($proposal['id'], $proposal['revision'], 'defer', []);
        $deferred = $this->decisions->get($proposal['id']);

        $this->recordOperator(['example-shop.de','example-shop.fr']);
        try {
            $this->queue->decideOperatorBundle($deferred['id'], $deferred['revision'], 'separate', []);
            self::fail('A stale proposal accepted a decision.');
        } catch (\DomainException $error) {
            self::assertSame('changed', $error->getMessage());
        }
        for ($i = 0; $i < 4; ++$i) $this->queue->once();
        $current = $this->proposalFor($b);
        self::assertNotSame($deferred['id'], $current['id']);
        self::assertSame('defer', $current['decision']);
        self::assertSame($current['id'], $this->proposalFor($a)['id']);
        self::assertSame(OperatorBundleDecision::DEFERRED, $this->runFor($a)['reason']);
        self::assertSame(OperatorBundleDecision::DEFERRED, $this->runFor($b)['reason']);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
    }

    public function testRemovingOneDeferredFindingKeepsTheOtherHeldUntilExplicitDecision(): void
    {
        $a = $this->addCase('example-shop.de');
        $b = $this->addCase('example-shop.fr');
        $this->publishMailbox($a);
        $this->publishMailbox($b);
        $this->queue->once();
        $proposal = $this->proposalFor($a);
        $this->queue->decideOperatorBundle($proposal['id'], $proposal['revision'], 'defer', []);
        self::getContainer()->get(ContactWorklist::class)->remove($a->getId());

        self::assertNull($this->refreshProposal($this->runFor($a)['id']));
        self::assertSame('decided', $this->decisions->get($proposal['id'])['status']);
        self::assertTrue($this->finder->hasHold(['example-shop.fr']));

        for ($i = 0; $i < 6; ++$i) $this->queue->once();
        $surviving = $this->proposalFor($b);
        self::assertNotSame($proposal['id'], $surviving['id']);
        self::assertSame('superseded', $this->decisions->get($proposal['id'])['status']);
        self::assertSame('defer', $surviving['decision']);
        self::assertSame([$b->getId()], array_column($surviving['members'], 'finding_id'));
        self::assertSame(OperatorBundleDecision::DEFERRED, $this->runFor($b)['reason']);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
        $this->queue->decideOperatorBundle($surviving['id'], $surviving['revision'], 'separate', []);
        self::assertFalse($this->finder->hasHold(['example-shop.fr']));
        for ($i = 0; $i < 6 && !isset($this->runFor($b)['details']['writer']); ++$i) $this->queue->once();
        self::assertArrayHasKey('writer', $this->runFor($b)['details']);
    }

    public function testRefreshingRemovedMemberKeepsBothSurvivingWritersHeld(): void
    {
        $a = $this->addCase('example-shop.de');
        $b = $this->addCase('example-shop.fr');
        $c = $this->addCase('example-shop.net');
        $this->publishMailbox($b);
        $this->publishMailbox($c);
        $proposal = $this->refreshProposal($this->runFor($a)['id']);
        self::assertCount(3, $proposal['members']);

        self::getContainer()->get(ContactWorklist::class)->remove($a->getId());
        self::assertNull($this->refreshProposal($this->runFor($a)['id']));
        $bActions = $this->writerActions($b);
        $cActions = $this->writerActions($c);
        $this->assertWritersHeld([...$bActions, ...$cActions]);
        self::assertSame('pending', $this->decisions->get($proposal['id'])['status']);

        $replacement = $this->refreshProposal($this->runFor($b)['id']);
        self::assertSame([$b->getId(), $c->getId()], array_column($replacement['members'], 'finding_id'));
        self::assertSame('superseded', $this->decisions->get($proposal['id'])['status']);
        $this->assertWritersHeld([...$bActions, ...$cActions]);
        $this->queue->decideOperatorBundle($replacement['id'], $replacement['revision'], 'separate', []);
        $bActions[0]();
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM ai_text_job WHERE kind='writer'"));
    }

    public function testDeletingOneDeferredFindingKeepsTheOtherHeldUntilExplicitDecision(): void
    {
        $a = $this->addCase('example-shop.de');
        $b = $this->addCase('example-shop.fr');
        $this->publishMailbox($a);
        $this->publishMailbox($b);
        $this->queue->once();
        $proposal = $this->proposalFor($a);
        $this->queue->decideOperatorBundle($proposal['id'], $proposal['revision'], 'defer', []);

        $this->db->delete('finding', ['id'=>$a->getId()]);
        $retained = $this->decisions->get($proposal['id']);
        self::assertSame([$b->getId()], array_column($retained['members'] ?? [], 'finding_id'));
        self::assertSame('defer', $retained['decision']);
        $page = $this->request(OperatorBundleController::PATH.$proposal['id'], new Session(new MockArraySessionStorage()));
        self::assertSame(200, $page->getStatusCode());
        self::assertStringNotContainsString('/findings/'.$a->getId(), $page->getContent());
        self::assertStringContainsString('/findings/'.$b->getId(), $page->getContent());
        for ($i = 0; $i < 6; ++$i) $this->queue->once();
        $surviving = $this->proposalFor($b);
        self::assertNotSame($proposal['id'], $surviving['id']);
        self::assertSame('defer', $surviving['decision']);
        self::assertSame(OperatorBundleDecision::DEFERRED, $this->runFor($b)['reason']);
        $this->assertWritersHeld($this->writerActions($b));

        $this->queue->decideOperatorBundle($surviving['id'], $surviving['revision'], 'separate', []);
        for ($i = 0; $i < 6 && !isset($this->runFor($b)['details']['writer']); ++$i) $this->queue->once();
        self::assertArrayHasKey('writer', $this->runFor($b)['details']);
    }

    #[DataProvider('writerHolds')]
    public function testWorkerKeepsPersistedHoldWhenTheProposalIsMissing(bool $defer): void
    {
        $a = $this->addCase('example-shop.de');
        $b = $this->addCase('example-shop.fr');
        $this->publishMailbox($a);
        $this->publishMailbox($b);
        $this->queue->once();
        $proposal = $this->proposalFor($b);
        if ($defer) $this->queue->decideOperatorBundle($proposal['id'], $proposal['revision'], 'defer', []);
        $reason = $defer ? OperatorBundleDecision::DEFERRED : OperatorBundleDecision::REVIEW;
        self::assertSame($reason, $this->runFor($b)['reason']);

        $this->db->delete('disclosure_bundle_proposal', ['id'=>$proposal['id']]);
        $this->db->delete('finding', ['id'=>$a->getId()]);
        for ($i = 0; $i < 6; ++$i) $this->queue->once();
        self::assertSame($reason, $this->runFor($b)['reason']);
        $this->assertWritersHeld($this->writerActions($b));
        if ($defer) {
            $recovered = $this->proposalFor($b);
            self::assertSame('defer', $recovered['decision']);
            $this->queue->decideOperatorBundle($recovered['id'], $recovered['revision'], 'separate', []);
            self::assertNotContains($this->runFor($b)['reason'], OperatorBundleDecision::HOLDS);
        }
    }

    #[DataProvider('writerHolds')]
    public function testOpenOrDeferredProposalBlocksWorklistHandoffAndRoundStart(bool $defer): void
    {
        $a = $this->addCase('example-shop.de');
        $b = $this->addCase('example-shop.fr');
        $this->publishMailbox($a);
        $this->publishMailbox($b);
        $proposal = $this->refreshProposal($this->runFor($a)['id']);
        if ($defer) {
            $this->queue->decideOperatorBundle($proposal['id'], $proposal['revision'], 'defer', []);
            $proposal = $this->decisions->get($proposal['id']);
        }

        $actions = $this->writerActions($b);
        $this->assertWritersHeld($actions);
        $this->queue->decideOperatorBundle($proposal['id'], $proposal['revision'], 'separate', []);
        $actions[0]();
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM ai_text_job WHERE kind='writer'"));
    }

    public static function writerHolds(): array
    {
        return ['pending'=>[false], 'deferred'=>[true]];
    }

    public function testSentMailboxProtectsAnotherTldWithoutOperatorDirectoryEvidence(): void
    {
        $a = $this->addCase('example-shop.de');
        $b = $this->addCase('example-shop.fr');
        $this->publishMailbox($a);
        $this->publishMailbox($b);
        $sentId = $this->runFor($a)['id'];
        $this->db->update('disclosure_stage_run', ['stage'=>5, 'state'=>'done', 'reason'=>'draft_sent'], ['id'=>$sentId]);

        $preview = $this->queue->bundleMailboxesPreview();
        self::assertSame([], $preview['groups']);
        self::assertCount(1, $preview['sent']);
        $this->queue->once();
        self::assertSame('follow_up_contact', $this->runFor($b)['reason']);
        self::assertSame($sentId, $this->runFor($b)['details']['followUpOf']);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
    }

    public function testAssessmentRouteIsConfigurableInStudio(): void
    {
        $store = self::getContainer()->get(AiConnectionStore::class);
        $store->connect('openai', 'operator-fixture-key', models:['fixture-operator'], role:'reviewer');
        $store->assign('openai', 'fixture-operator', ['reviewer'], null, [
            'source'=>'Fixture','checked'=>'2026-11-28','currency'=>'USD','input'=>100,'cached'=>100,'output'=>300,
        ], 1000000, $store->connections()['openai']['generation']);
        $profile = AiConnectionStore::profileId('openai', 'fixture-operator');
        $session = new Session(new MockArraySessionStorage());
        $page = $this->request(ModelRouteOverview::PATH, $session);
        self::assertSame(200, $page->getStatusCode());
        $document = new \DOMDocument();
        @$document->loadHTML($page->getContent());
        $xpath = new \DOMXPath($document);
        $scope = '//*[@id="role-operator_bundle"]//form';
        $form = ['action'=>'operator-bundle-route','profile'=>$profile,'cost'=>'0.012','confirmGlobalDefault'=>'1'];
        foreach (['_token','revision'] as $name) {
            $form[$name] = $xpath->evaluate('string('.$scope.'//input[@name="'.$name.'"]/@value)');
        }
        self::assertSame(303, $this->request(ModelRouteOverview::PATH, $session, $form)->getStatusCode());
        self::assertSame(['profile'=>$profile,'cost'=>12000], self::getContainer()->get(OperatorBundleAssessment::class)->settings());
    }

    private function request(string $path, Session $session, array $form = []): Response
    {
        $request = Request::create($path, $form ? 'POST' : 'GET', $form);
        $request->setSession($session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);
        return $response;
    }
}
