<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\{RuleListCommand, RulePauseCommand, RuleResumeCommand, StageDeferCommand, StageHoldCommand, StageListCommand, StageResumeCommand};
use App\Entity\{Finding, RetestRun};
use App\Service\{ContactWorkflowRules, CribrumClaimService, DisclosureStageQueue, FindingService, ReportProjectionService, UiTranslator, WorkerProofResolver};
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class StageCommandTest extends DatabaseTestCase
{
    private Connection $db;
    private DisclosureStageQueue $queue;
    private ContactWorkflowRules $rules;

    protected function usesGermanCopy(): bool
    {
        return false;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        $this->dropClaims();
        $this->db->executeStatement('DROP TABLE disclosure_stage_run');
        foreach (['20261022000000','20261124000000','20261124030000','20261124040000','20261124060000',
            '20261124070000','20261124080000','20261126020000','20261126030000','20261126160000','20261126160200'] as $version) {
            $this->migrate($version);
        }
        $this->queue = self::getContainer()->get(DisclosureStageQueue::class);
        $this->rules = self::getContainer()->get(ContactWorkflowRules::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) $this->dropClaims();
        parent::tearDown();
    }

    public function testListFiltersCountAndRenderJson(): void
    {
        [$de, $org, $pilot] = $this->runs();
        $json = $this->json(['--state'=>'running', '--no-pilot'=>true]);
        self::assertSame(2, $json['total']);
        self::assertEqualsCanonicalizing(['a.example.de', 'b.example.org'], array_column($json['runs'], 'host'));
        self::assertSame(['c.example.de'], array_column($this->json(['--pilot'=>true])['runs'], 'host'));
        self::assertSame(['a.example.de', 'c.example.de'], array_column($this->json(['--tld'=>'.DE'])['runs'], 'host'));
        self::assertSame(['c.example.de'], array_column($this->json(['--reason'=>'pilot_ready'])['runs'], 'host'));
        self::assertSame(2, $this->json(['--reason'=>'none'])['total']);
        self::assertSame(0, $this->json(['--stage'=>'2'])['total']);
        self::assertSame(3, $this->json(['--since'=>'-1 hour'])['total']);
        self::assertSame(0, $this->json(['--since'=>'+1 hour'])['total']);

        $tester = $this->tester(StageListCommand::class);
        self::assertSame(0, $tester->execute(['--tld'=>'de']));
        self::assertStringContainsString('2 runs (2 cases including group members).', $tester->getDisplay());
        self::assertStringContainsString('a.example.de', $tester->getDisplay());
        foreach ([['--stage'=>'9'], ['--state'=>'paused'], ['--since'=>'not a time'], ['--rule'=>'missing rule'], ['--format'=>'xml']] as $invalid) {
            self::assertSame(Command::INVALID, $tester->execute($invalid), json_encode($invalid));
        }
    }

    public function testRuleFilterResolvesNamesAndIds(): void
    {
        $finding = $this->finding('rule.example.de');
        $this->rules->afterReview($finding);
        $this->runs();
        $rule = $this->queue->current($finding->getId())['details']['rule'];
        $name = array_column($this->rules->rules(), 'name', 'id')[$rule];
        self::assertSame(['rule.example.de'], array_column($this->json(['--rule'=>mb_strtoupper($name)])['runs'], 'host'));
        self::assertSame(['rule.example.de'], array_column($this->json(['--rule'=>$rule])['runs'], 'host'));
        self::assertSame('stages.seed.de', $name);
        $json = $this->json(['--rule'=>'deutschland']);
        self::assertSame(['rule.example.de'], array_column($json['runs'], 'host'));
        self::assertSame('Germany', $json['runs'][0]['rule']);
    }

    public function testHoldNeedsPreviewOrConfirmationAndIsIdempotent(): void
    {
        [$de, $org, $pilot] = $this->runs();
        $before = $this->queue->current($de->getId());
        $hold = $this->tester(StageHoldCommand::class);
        $args = ['--no-pilot'=>true, '--stage'=>'1'];

        self::assertSame(0, $hold->execute($args + ['--dry-run'=>true], ['interactive'=>false]));
        self::assertStringContainsString('2 runs (2 cases) to hold; skipped: 0 already held, 0 not applicable.', $hold->getDisplay());
        self::assertStringContainsString('Dry run: nothing was changed.', $hold->getDisplay());
        self::assertSame(Command::INVALID, $hold->execute($args, ['interactive'=>false]));
        $hold->setInputs(['']);
        self::assertSame(0, $hold->execute($args));
        $hold->setInputs(['n']);
        self::assertSame(0, $hold->execute($args));
        self::assertSame($before, $this->queue->current($de->getId()));

        $hold->setInputs(['y']);
        self::assertSame(0, $hold->execute($args));
        self::assertStringContainsString('2 runs held.', $hold->getDisplay());
        $this->assertRun($de, 'waiting', 'held');
        $this->assertRun($org, 'waiting', 'held');
        $this->assertRun($pilot, 'waiting', 'pilot_ready');

        self::assertSame(0, $hold->execute($args + ['--yes'=>true], ['interactive'=>false]));
        self::assertStringContainsString('0 runs (0 cases) to hold; skipped: 2 already held, 0 not applicable.', $hold->getDisplay());
        self::assertSame(0, $hold->execute(['--pilot'=>true, '--yes'=>true], ['interactive'=>false]));
        self::assertStringContainsString('skipped: 0 already held, 1 not applicable.', $hold->getDisplay());
        $this->assertRun($pilot, 'waiting', 'pilot_ready');
    }

    public function testResumeAndDeferUseTheBoardActionsAndRestoreThePreviousState(): void
    {
        [$de, $org, $pilot] = $this->runs();
        $this->queue->change($de->getId(), 'hold');
        $resume = $this->tester(StageResumeCommand::class);
        self::assertSame(0, $resume->execute(['--yes'=>true], ['interactive'=>false]));
        self::assertStringContainsString('1 runs (1 cases) to resume; skipped: 1 already resumed, 1 not applicable.', $resume->getDisplay());
        $run = $this->assertRun($de, 'running', null);
        self::assertSame(1, $run['target']);

        $defer = $this->tester(StageDeferCommand::class);
        self::assertSame(0, $defer->execute(['--tld'=>'de', '--yes'=>true], ['interactive'=>false]));
        self::assertStringContainsString('2 runs deferred.', $defer->getDisplay());
        $this->assertRun($de, 'waiting', 'deferred');
        $this->assertRun($pilot, 'waiting', 'deferred');
        $this->assertRun($org, 'running', null);
        self::assertSame(0, $defer->execute(['--tld'=>'de', '--yes'=>true], ['interactive'=>false]));
        self::assertStringContainsString('skipped: 2 already deferred', $defer->getDisplay());

        self::assertSame(0, $resume->execute(['--reason'=>'deferred', '--yes'=>true], ['interactive'=>false]));
        self::assertStringContainsString('2 runs resumed.', $resume->getDisplay());
        $this->assertRun($de, 'running', null);
        $this->assertRun($pilot, 'waiting', 'pilot_ready');

        self::assertSame(Command::INVALID, $resume->execute(['--max'=>'0', '--yes'=>true], ['interactive'=>false]));
        self::assertSame(0, $resume->execute(['--reason'=>'pilot_ready', '--max'=>'1', '--yes'=>true], ['interactive'=>false]));
        self::assertStringContainsString('1 runs resumed.', $resume->getDisplay(), 'Naming pilot_ready starts the pilot.');
        $this->assertRun($pilot, 'running', null);
    }

    public function testResumeResearchBudgetRequiresAnExplicitReason(): void
    {
        $finding = $this->finding('budget.example.de');
        $run = $this->queue->enqueue($finding, 1, ['web_microusd'=>50000]);
        $this->db->update('disclosure_stage_run', ['state'=>'blocked', 'reason'=>'research_budget'], ['id'=>$run['id']]);

        $resume = $this->tester(StageResumeCommand::class);
        $args = ['--web-microusd'=>'125000', '--yes'=>true];
        self::assertSame(0, $resume->execute($args, ['interactive'=>false]));
        self::assertStringContainsString('1 not applicable.', $resume->getDisplay());
        self::assertSame(50000, $this->assertRun($finding, 'blocked', 'research_budget')['details']['web']);

        self::assertSame(0, $resume->execute($args + ['--reason'=>'research_budget'], ['interactive'=>false]));
        self::assertStringContainsString('1 runs resumed.', $resume->getDisplay());
        self::assertSame(125000, $this->assertRun($finding, 'running', null)['details']['web']);
    }

    public function testBulkContactResumeNeedsARouteChosenAfterTheRecordedBlock(): void
    {
        [$finding, $run] = $this->contactDecision('contact.example.de', ['issue'=>'contact_choice_foreign_own_page', 'lockedRouteRevision'=>'R1']);
        $resume = $this->tester(StageResumeCommand::class);
        $args = ['--reason'=>'contact_decision', '--yes'=>true];

        self::assertSame(0, $resume->execute($args, ['interactive'=>false]));
        self::assertStringContainsString('1 not applicable.', $resume->getDisplay(), 'No chosen route: nothing to continue.');
        $this->route($finding, 'R1');
        self::assertSame(0, $resume->execute($args, ['interactive'=>false]));
        self::assertStringContainsString('1 not applicable.', $resume->getDisplay(), 'The route the block was raised on does not release it.');

        $this->route($finding, 'R2');
        foreach (['recipient_mx_missing', 'recipient_mx_null', 'recipient_dns_unknown', 'contact_language_conflict'] as $issue) {
            $this->setChoice($run['id'], ['issue'=>$issue, 'lockedRouteRevision'=>'R1']);
            self::assertSame(0, $resume->execute($args, ['interactive'=>false]));
            self::assertStringContainsString('1 not applicable.', $resume->getDisplay(), $issue.' always blocks.');
            $this->assertRun($finding, 'waiting', 'contact_decision');
        }

        $this->setChoice($run['id'], ['issue'=>'contact_choice_foreign_own_page', 'lockedRouteRevision'=>'R1']);
        self::assertSame(0, $resume->execute(['--state'=>'running'] + $args, ['interactive'=>false]));
        self::assertStringContainsString('0 runs (0 cases) to resume', $resume->getDisplay(), 'Other filters still apply.');
        self::assertSame(0, $resume->execute($args + ['--web-microusd'=>'125000'], ['interactive'=>false]));
        self::assertStringContainsString('1 runs resumed.', $resume->getDisplay(), 'Like Advance on the board after choosing a contact.');
        $advanced = $this->assertRun($finding, 'running', null);
        self::assertSame(2, $advanced['stage']);
        self::assertSame($run['details']['web'] ?? null, $advanced['details']['web'] ?? null, 'The web budget does not replace the run revision.');

        [$none] = $this->contactDecision('none-case.de', ['issue'=>'contact_choice_no_evidence', 'lockedRouteRevision'=>'none']);
        $this->route($none, 'R-first');
        self::assertSame('R-first', $this->queue->chosenContactRevision($this->queue->current($none->getId())), 'Blocked without a route, then one chosen.');
    }

    public function testBulkContactResumeKeepsLegacyBlocksWithoutARecordedRoute(): void
    {
        $resume = $this->tester(StageResumeCommand::class);
        $args = ['--reason'=>'contact_decision', '--yes'=>true];
        // 1: a stale contactChoice.revision from an earlier choice differs from the current, already expired route.
        [$stale] = $this->contactDecision('stale-revision.de', ['issue'=>'contact_choice_changed', 'revision'=>'R1']);
        $this->route($stale, 'R2', '2026-11-28 08:00:00');
        // 2: a bundle step appended the current state with an old timestamp.
        [$bundled, $bundledRun] = $this->contactDecision('old-at.de', ['issue'=>'contact_choice_mailbox_evidence']);
        $this->route($bundled, 'R3', '2026-11-28 10:00:00');
        $this->blockedAt($bundledRun['id'], 1795820000);
        // 3: the latest block carries an invalid time, an older one a valid time.
        [$invalid, $invalidRun] = $this->contactDecision('invalid-at.de', ['issue'=>'contact_choice_foreign']);
        $this->route($invalid, 'R4', '2026-11-28 10:00:00');
        $this->blockedAt($invalidRun['id'], 1795770000);
        $this->db->executeStatement("UPDATE disclosure_stage_run SET history=json_insert(history,'$[#]',json(?)) WHERE id=?",
            [json_encode(['stage'=>2, 'state'=>'waiting', 'reason'=>'contact_decision', 'at'=>'2026-11-28 11:00:00']), $invalidRun['id']]);
        // A restored run lost its contactChoice entirely.
        [$restored, $restoredRun] = $this->contactDecision('restored.de', []);
        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_remove(details,'$.contactChoice') WHERE id=?", [$restoredRun['id']]);
        $this->route($restored, 'R5');

        self::assertSame(0, $resume->execute($args, ['interactive'=>false]));
        self::assertStringContainsString('0 runs (0 cases) to resume; skipped: 0 already resumed, 4 not applicable.', $resume->getDisplay());
        foreach ([$stale, $bundled, $invalid, $restored] as $finding) {
            $this->assertRun($finding, 'waiting', 'contact_decision');
            self::assertSame([null, 'locked_route_unknown'], $this->queue->contactAdvance($this->queue->current($finding->getId())));
        }
    }

    public function testNamedHostsWithConfirmationContinueLegacyRunsLikeABoardAdvance(): void
    {
        $resume = $this->tester(StageResumeCommand::class);
        [$legacy] = $this->contactDecision('legacy-ok.de', ['issue'=>'contact_choice_foreign_own_page']);
        $this->route($legacy, 'R1');
        [$mx] = $this->contactDecision('legacy-mx.de', ['issue'=>'recipient_mx_missing']);
        $this->route($mx, 'R2');
        [$lang] = $this->contactDecision('legacy-lang.de', ['issue'=>'contact_language_conflict']);
        $this->route($lang, 'R3');
        [$held, $heldRun] = $this->contactDecision('legacy-held.de', ['issue'=>'contact_choice_foreign']);
        $this->route($held, 'R6');
        $this->db->update('disclosure_stage_run', ['reason'=>'held'], ['id'=>$heldRun['id']]);
        [$noRoute] = $this->contactDecision('legacy-noroute.de', ['issue'=>'contact_choice_foreign']);
        [$untouched] = $this->contactDecision('not-named.de', ['issue'=>'contact_choice_foreign']);
        $this->route($untouched, 'R4');

        $hosts = ['legacy-ok.de', 'legacy-mx.de', 'legacy-lang.de', 'legacy-held.de', 'legacy-noroute.de', 'unknown-host.de'];
        $confirm = ['--reason'=>'contact_decision', '--confirm-route-chosen'=>true, '--yes'=>true];
        self::assertSame(Command::INVALID, $resume->execute(['--confirm-route-chosen'=>true, '--host'=>$hosts, '--yes'=>true], ['interactive'=>false]));
        self::assertSame(Command::INVALID, $resume->execute($confirm, ['interactive'=>false]), 'Hosts must be named.');
        $many = array_map(static fn (int $i): string => "h$i.example.de", range(1, 51));
        self::assertSame(Command::INVALID, $resume->execute($confirm + ['--host'=>$many], ['interactive'=>false]), 'At most 50 hosts.');

        self::assertSame(0, $resume->execute($confirm + ['--host'=>$hosts], ['interactive'=>false]));
        $display = $resume->getDisplay();
        self::assertStringContainsString('1 runs resumed.', $display);
        foreach (['legacy-ok.de · advance', 'legacy-mx.de · recipient_mx_missing', 'legacy-lang.de · contact_language_conflict',
            'legacy-held.de · held', 'legacy-noroute.de · no_route', 'unknown-host.de · no_current_run'] as $line) {
            self::assertStringContainsString($line, $display);
        }
        self::assertSame(2, $this->assertRun($legacy, 'running', null)['stage']);
        $this->assertRun($mx, 'waiting', 'contact_decision');
        $this->assertRun($lang, 'waiting', 'contact_decision');
        $this->assertRun($held, 'waiting', 'held');
        $this->assertRun($noRoute, 'waiting', 'contact_decision');
        $this->assertRun($untouched, 'waiting', 'contact_decision');
    }

    public function testConfirmedTargetsStartExactlyOneRunEach(): void
    {
        $resume = $this->tester(StageResumeCommand::class);
        $confirm = ['--reason'=>'contact_decision', '--confirm-route-chosen'=>true, '--yes'=>true];
        $first = $this->finding('multi.de');
        $second = $this->finding('multi.de', '/other');
        $run = $this->queue->enqueue($first, 4);
        $this->db->update('disclosure_stage_run', ['stage'=>2, 'state'=>'waiting', 'reason'=>'contact_decision'], ['id'=>$run['id']]);
        $this->setChoice($run['id'], ['issue'=>'contact_choice_foreign']);
        // A second standalone run on the same host (e.g. after unbundling), each with its own mailbox.
        $row = $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$run['id']]);
        $row['id'] = '01a2ffff-0000-7000-8000-000000000002';
        $row['finding_id'] = $second->getId();
        $this->db->insert('disclosure_stage_run', $row);
        $runs = [$run['id'], $row['id']];
        $this->route($first, 'R0');
        $this->route($second, 'R1');
        self::assertCount(2, $this->queue->select(['hosts'=>['multi.de']]), 'Fixture: two current runs on one host.');

        self::assertSame(0, $resume->execute($confirm + ['--host'=>['multi.de']], ['interactive'=>false]));
        self::assertStringContainsString('multi.de · case_required', $resume->getDisplay());
        self::assertStringContainsString('0 runs (0 cases) to resume', $resume->getDisplay());
        $this->assertRun($first, 'waiting', 'contact_decision');
        $this->assertRun($second, 'waiting', 'contact_decision');

        self::assertSame(Command::INVALID, $resume->execute(['--reason'=>'contact_decision', '--run-id'=>[$runs[1]], '--yes'=>true], ['interactive'=>false]),
            '--run-id only with the confirmation.');
        self::assertSame(Command::INVALID, $resume->execute($confirm + ['--run-id'=>['not-a-run']], ['interactive'=>false]));
        $many = array_map(static fn (int $i): string => "h$i.example.de", range(1, 50));
        self::assertSame(Command::INVALID, $resume->execute($confirm + ['--host'=>$many, '--run-id'=>[$runs[1]]], ['interactive'=>false]),
            'Run IDs count against the limit of 50.');

        self::assertSame(0, $resume->execute($confirm + ['--run-id'=>[$runs[1], $runs[1]], '--host'=>['multi.de']], ['interactive'=>false]));
        $display = $resume->getDisplay();
        self::assertStringContainsString('1 runs resumed.', $display);
        self::assertStringContainsString($runs[1].' · advance', $display);
        self::assertStringContainsString('multi.de · case_required', $display);
        $this->assertRun($first, 'waiting', 'contact_decision');
        $this->assertRun($second, 'running', null);
    }

    public function testOpenDispatchesBlockBothModes(): void
    {
        $resume = $this->tester(StageResumeCommand::class);
        foreach (['cribrumDispatch', 'gmailDispatch', 'contactDispatch', 'platformDispatch'] as $i => $key) {
            [$finding, $run] = $this->contactDecision("dispatch$i.de", ['issue'=>'contact_choice_foreign', 'lockedRouteRevision'=>'R-old']);
            $this->route($finding, 'R-new');
            $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.$key',json(?)) WHERE id=?",
                [json_encode(['id'=>'open-'.$i, 'expires'=>time() + 600]), $run['id']]);
            $run = $this->queue->current($finding->getId());
            self::assertSame([null, 'dispatch_open'], $this->queue->contactAdvance($run), $key.' blocks bulk.');
            self::assertSame([null, 'dispatch_open'], $this->queue->contactAdvance($run, true), $key.' blocks the named mode.');
        }
        self::assertSame(0, $resume->execute(['--reason'=>'contact_decision', '--yes'=>true], ['interactive'=>false]));
        self::assertStringContainsString('0 runs (0 cases) to resume', $resume->getDisplay());
        self::assertSame(0, $resume->execute(['--reason'=>'contact_decision', '--confirm-route-chosen'=>true, '--yes'=>true,
            '--host'=>['dispatch0.de', 'dispatch1.de']], ['interactive'=>false]));
        self::assertStringContainsString('dispatch0.de · dispatch_open', $resume->getDisplay());
        self::assertStringContainsString('dispatch1.de · dispatch_open', $resume->getDisplay());
        foreach (['dispatch0.de', 'dispatch1.de', 'dispatch2.de', 'dispatch3.de'] as $host) {
            self::assertSame('contact_decision', $this->queue->select(['hosts'=>[$host]])[0]['reason'], $host);
        }
    }

    public function testConfirmedBundleStartsOnlyThroughItsLeadHost(): void
    {
        $resume = $this->tester(StageResumeCommand::class);
        $confirm = ['--reason'=>'contact_decision', '--confirm-route-chosen'=>true, '--yes'=>true];
        [$lead, $leadRun] = $this->contactDecision('bundle-lead.de', ['issue'=>'contact_choice_foreign']);
        $this->route($lead, 'R-lead');
        $member = $this->finding('bundle-member.de');
        $this->route($member, 'R-member');
        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.members',json(?)) WHERE id=?",
            [json_encode([$member->getId()=>$leadRun['basis']]), $leadRun['id']]);
        [$other] = $this->contactDecision('standalone.de', ['issue'=>'contact_choice_foreign']);
        $this->route($other, 'R-other');

        self::assertSame(0, $resume->execute($confirm + ['--host'=>['bundle-member.de']], ['interactive'=>false]));
        self::assertStringContainsString('bundle-member.de · no_current_run', $resume->getDisplay(), 'A member host alone starts nothing.');
        $this->assertRun($lead, 'waiting', 'contact_decision');

        self::assertSame(0, $resume->execute($confirm + ['--host'=>['bundle-lead.de']], ['interactive'=>false]));
        self::assertStringContainsString('1 runs resumed.', $resume->getDisplay());
        $this->assertRun($lead, 'running', null);
        $this->assertRun($other, 'waiting', 'contact_decision');
    }

    public function testConfirmedModeAllowsOnlyReasonHostsAndRunIds(): void
    {
        $resume = $this->tester(StageResumeCommand::class);
        [$a] = $this->contactDecision('only-named.de', ['issue'=>'contact_choice_foreign']);
        $this->route($a, 'Ra');
        $this->contactDecision('mx-noroute.de', ['issue'=>'recipient_mx_missing']);
        $confirm = ['--reason'=>'contact_decision', '--confirm-route-chosen'=>true, '--yes'=>true, '--host'=>['only-named.de', 'mx-noroute.de']];
        foreach ([['--stage'=>'2'], ['--state'=>'waiting'], ['--tld'=>'de'], ['--pilot'=>true], ['--since'=>'-1 hour'],
            ['--rule'=>$this->rules->rules()[0]['id']], ['--max'=>'1'], ['--web-microusd'=>'125000'], ['--limit'=>'0'], ['--limit'=>'20']] as $extra) {
            self::assertSame(Command::INVALID, $resume->execute($confirm + $extra, ['interactive'=>false]), (string)array_key_first($extra));
            self::assertStringContainsString('--confirm-route-chosen allows only', $resume->getDisplay());
        }
        $this->assertRun($a, 'waiting', 'contact_decision');

        self::assertSame(0, $resume->execute($confirm, ['interactive'=>false]));
        $display = $resume->getDisplay();
        self::assertStringContainsString('1 runs resumed.', $display);
        self::assertStringContainsString('only-named.de · advance', $display);
        self::assertStringContainsString('mx-noroute.de · recipient_mx_missing', $display, 'The stored block is reported before the missing route.');
        $this->assertRun($a, 'running', null);
    }

    public function testHostTargetIsRecheckedForOneCurrentRunWhenWriting(): void
    {
        [$first, $run] = $this->contactDecision('recheck.de', ['issue'=>'contact_choice_foreign']);
        $this->route($first, 'R0');
        $run = $this->queue->current($first->getId());
        $contact = $this->queue->chosenContactRevision($run, true);
        $revision = DisclosureStageQueue::revision($run);
        // Between preview and write a second standalone run appears on the same host.
        $second = $this->finding('recheck.de', '/other');
        $row = $this->db->fetchAssociative('SELECT * FROM disclosure_stage_run WHERE id=?', [$run['id']]);
        $row['id'] = '01a2ffff-0000-7000-8000-000000000003';
        $row['finding_id'] = $second->getId();
        $this->db->insert('disclosure_stage_run', $row);

        try {
            $this->queue->advanceChosenContact($first->getId(), $revision, $contact, true, 'recheck.de');
            self::fail('A host with two current runs must not start.');
        } catch (\DomainException $error) {
            self::assertSame('case_required', $error->getMessage());
        }
        $this->assertRun($first, 'waiting', 'contact_decision');
        self::assertSame('running', $this->queue->advanceChosenContact($first->getId(), $revision, $contact, true)['state'],
            'Named by run ID, the same run may start.');
    }

    public function testChosenContactAdvanceIsBoundToThePreviewedRunAndRoute(): void
    {
        [$finding] = $this->contactDecision('bound.example.de', ['issue'=>'contact_choice_foreign', 'lockedRouteRevision'=>'route-before']);
        $this->route($finding, 'route-after');
        $run = $this->queue->current($finding->getId());
        $contact = $this->queue->chosenContactRevision($run);
        self::assertSame('route-after', $contact);
        $revision = DisclosureStageQueue::revision($run);

        foreach ([false, true] as $confirmed) {
            $this->route($finding, 'route-other');
            $this->assertRunChanged(fn () => $this->queue->advanceChosenContact($finding->getId(), $revision, $contact, $confirmed), 'Route changed after the preview.');
            $this->db->delete('finding_contact_route', ['finding_id'=>$finding->getId()]);
            $this->assertRunChanged(fn () => $this->queue->advanceChosenContact($finding->getId(), $revision, $contact, $confirmed), 'Route removed after the preview.');
            $this->route($finding, 'route-after');
            $this->db->update('disclosure_stage_run', ['reason'=>'held'], ['id'=>$run['id']]);
            $this->assertRunChanged(fn () => $this->queue->advanceChosenContact($finding->getId(), $revision, $contact, $confirmed), 'Held after the preview.');
            self::assertNull($this->queue->chosenContactRevision($this->queue->current($finding->getId()), $confirmed), 'Held runs are not taken along.');
            $this->db->update('disclosure_stage_run', ['reason'=>'contact_decision'], ['id'=>$run['id']]);
        }
        $run = $this->queue->current($finding->getId());
        self::assertSame('running', $this->queue->advanceChosenContact($finding->getId(), DisclosureStageQueue::revision($run), $contact)['state']);
    }

    public function testWaitForContactRecordsTheRouteActiveAtTheBlock(): void
    {
        [$finding, $run] = $this->contactDecision('wait.example.de', []);
        $wait = new \ReflectionMethod(DisclosureStageQueue::class, 'waitForContact');
        $this->db->update('disclosure_stage_run', ['state'=>'running', 'reason'=>null], ['id'=>$run['id']]);
        $run = $this->queue->current($finding->getId());
        $wait->invoke($this->queue, $run, $run['details'], 'contact_choice_changed');
        $run = $this->queue->current($finding->getId());
        self::assertSame('none', $run['details']['contactChoice']['lockedRouteRevision']);

        $this->route($finding, 'route-at-block');
        $this->db->update('disclosure_stage_run', ['state'=>'running', 'reason'=>null], ['id'=>$run['id']]);
        $run = $this->queue->current($finding->getId());
        $wait->invoke($this->queue, $run, $run['details'], 'contact_choice_mailbox_evidence', ['revision'=>'older-choice']);
        $run = $this->assertRun($finding, 'waiting', 'contact_decision');
        self::assertSame('route-at-block', $run['details']['contactChoice']['lockedRouteRevision']);
        self::assertSame('older-choice', $run['details']['contactChoice']['revision'], 'The existing revision field keeps its meaning.');
        self::assertNull($this->queue->chosenContactRevision($run), 'The route the block was raised on does not release it.');
        $this->route($finding, 'route-chosen-later');
        self::assertSame('route-chosen-later', $this->queue->chosenContactRevision($this->queue->current($finding->getId())));
    }

    private function blockedAt(string $runId, int $at, string $note = ''): void
    {
        $this->db->executeStatement("UPDATE disclosure_stage_run SET history=json_insert(history,'$[#]',json(?)) WHERE id=?",
            [json_encode(['stage'=>2, 'state'=>'waiting', 'target'=>4, 'reason'=>'contact_decision', 'at'=>$at, 'note'=>$note]), $runId]);
    }

    private function contactDecision(string $host, array $choice): array
    {
        $finding = $this->finding($host);
        $run = $this->queue->enqueue($finding, 4);
        $this->db->update('disclosure_stage_run', ['stage'=>2, 'state'=>'waiting', 'reason'=>'contact_decision'], ['id'=>$run['id']]);
        $this->setChoice($run['id'], $choice);
        return [$finding, $this->queue->current($finding->getId())];
    }

    private function setChoice(string $runId, array $choice): void
    {
        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.contactChoice',json(?)) WHERE id=?",
            [json_encode($choice, JSON_THROW_ON_ERROR), $runId]);
    }

    private function route(Finding $finding, string $revision, string $changedAt = '2099-01-01 00:00:00'): void
    {
        $this->db->executeStatement('INSERT OR REPLACE INTO finding_contact_route (finding_id,channel,destination,source,provenance,revision,changed_at)
            VALUES (?,?,?,?,?,?,?)', [$finding->getId(), 'email', 'info@'.$finding->getDomain()->getHostname(),
            'https://'.$finding->getDomain()->getHostname().'/impressum', json_encode(['origin'=>'manual']), $revision, $changedAt]);
    }

    private function assertRunChanged(callable $change, string $message): void
    {
        try {
            $change();
            self::fail($message);
        } catch (\DomainException $error) {
            self::assertSame('run_changed', $error->getMessage(), $message);
        }
    }

    public function testRulesPauseAndResumeByNameOrAll(): void
    {
        $list = $this->tester(RuleListCommand::class);
        self::assertSame(0, $list->execute(['--format'=>'json']));
        $listed = json_decode($list->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(4, $listed['active']);
        $first = $listed['rules'][0];

        $pause = $this->tester(RulePauseCommand::class);
        self::assertSame(Command::INVALID, $pause->execute([], ['interactive'=>false]));
        self::assertSame(Command::INVALID, $pause->execute(['rule'=>['no such rule']], ['interactive'=>false]));
        self::assertSame(Command::INVALID, $pause->execute(['--all'=>true], ['interactive'=>false]));
        self::assertSame(0, $pause->execute(['--all'=>true, '--dry-run'=>true], ['interactive'=>false]));
        self::assertTrue($this->rules->hasAutoRules());
        $pause->setInputs(['y']);
        self::assertSame(0, $pause->execute(['--all'=>true]));
        self::assertStringContainsString('4 rules paused.', $pause->getDisplay());
        self::assertSame([0, 0, 0, 0], array_map('intval', array_column($this->rules->rules(), 'enabled')));
        self::assertSame(0, $pause->execute(['--all'=>true], ['interactive'=>false]));
        self::assertStringContainsString('0 rules to pause; 4 already paused.', $pause->getDisplay());

        $resume = $this->tester(RuleResumeCommand::class);
        self::assertSame(0, $resume->execute(['rule'=>[$first['name']], '--yes'=>true], ['interactive'=>false]));
        self::assertStringContainsString('1 rules resumed.', $resume->getDisplay());
        self::assertSame(1, (int)array_column($this->rules->rules(), 'enabled', 'id')[$first['id']]);
        self::assertSame(0, $resume->execute(['rule'=>[$first['id']], '--yes'=>true], ['interactive'=>false]));
        self::assertStringContainsString('0 rules to resume; 1 already active.', $resume->getDisplay());
        self::assertSame(0, $list->execute([]));
        self::assertStringContainsString('4 rules, 1 active.', $list->getDisplay());
    }

    /** @return array{Finding, Finding, Finding} two running runs and one waiting pilot run */
    private function runs(): array
    {
        $de = $this->finding('a.example.de');
        $org = $this->finding('b.example.org');
        $pilot = $this->finding('c.example.de');
        $this->queue->enqueue($de, 1);
        $this->queue->enqueue($org, 1);
        $this->queue->enqueue($pilot, 1, pilotGroup: 'fixture-pilot');
        return [$de, $org, $pilot];
    }

    private function assertRun(Finding $finding, string $state, ?string $reason): array
    {
        $run = $this->queue->current($finding->getId());
        self::assertSame([$state, $reason], [$run['state'], $run['reason']], $finding->getDomain()->getHostname());
        return $run;
    }

    private function json(array $args): array
    {
        $tester = $this->tester(StageListCommand::class);
        self::assertSame(0, $tester->execute($args + ['--format'=>'json']));
        return json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function tester(string $class): CommandTester
    {
        $command = match ($class) {
            StageListCommand::class => new StageListCommand($this->queue, $this->rules),
            RuleListCommand::class => new RuleListCommand($this->rules),
            RulePauseCommand::class, RuleResumeCommand::class => new $class($this->rules),
            default => new $class($this->queue, $this->rules, new UiTranslator('en')),
        };
        (new Application())->add($command);
        return new CommandTester($command);
    }

    private function finding(string $host, string $path = '/fixture'): Finding
    {
        $service = self::getContainer()->get(FindingService::class);
        $finding = $service->createFinding('https://'.$host.$path.'?s=marker', type:'unclassified', expectedEvidence:'FIXTURE');
        $run = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult(['proofContext'=>WorkerProofResolver::captureContext($finding),
                'dialogEvents'=>[['message'=>'FIXTURE']]]);
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        $service->assess($finding, 'confirmed');
        self::assertSame('eligible', self::getContainer()->get(ReportProjectionService::class)->refresh($finding)['gate']);
        return $finding;
    }

    private function dropClaims(): void
    {
        $this->db->executeStatement('DROP VIEW IF EXISTS lbb_disclosure_guard_v1');
        $this->db->executeStatement('DROP TRIGGER IF EXISTS disclosure_stage_release_claim');
        foreach (['pipeline_claim','pipeline_member','pipeline_bundle','operator_host','disclosure_operator_revision','disclosure_operator','disclosure_evidence',
            'disclosure_protection','legacy_import_membership','legacy_import_entry','legacy_import_head','legacy_import_batch'] as $table) {
            $this->db->executeStatement('DROP TABLE IF EXISTS '.$table);
        }
    }

    private function migrate(string $version): void
    {
        require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
        $class = 'DoctrineMigrations\\Version'.$version;
        $migration = new $class($this->db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $sql) $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
    }
}
