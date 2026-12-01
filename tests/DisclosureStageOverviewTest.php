<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\{Domain, Finding};
use App\Service\{DisclosureBudget, DisclosureStageOverview, SettingsService, WorkflowCosts};
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\{Request, Session\Session, Session\Storage\MockArraySessionStorage};
use Symfony\Component\Uid\Uuid;

final class DisclosureStageOverviewTest extends DatabaseTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        $this->db->executeStatement('DROP VIEW IF EXISTS lbb_disclosure_guard_v1');
        $this->db->executeStatement('DROP TABLE disclosure_stage_run');
        foreach (['20261022000000', '20261124030000', '20261124040000', '20261124060000', '20261124070000',
            '20261124080000', '20261124100000', '20261126160200'] as $version) {
            $this->migrate($version);
        }
    }

    public function testLedgerTotalsUseChargesAndKeepOpenReservationsSeparate(): void
    {
        $finding = $this->finding('fixture.de');
        $budgets = self::getContainer()->get(DisclosureBudget::class);
        $budget = $budgets->create();
        $round = $this->reportRound($finding);
        $run = $this->insertRun($finding, ['budgetId'=>$budget, 'round'=>$round]);
        foreach ([180_000, 120_000, 100_000, 20_000, 0] as $index => $charge) {
            $this->textSpend($round, 'writer', $budget, $charge, 'writer-'.$index, reserved: $charge + 25_000);
        }
        $this->textSpend($round, 'writer', $budget, null, 'pending', reserved: 100_000);
        $this->spend($budgets->create(), 900_000, 900_000);
        $this->spend(null, 700_000, 700_000);

        $page = self::getContainer()->get(DisclosureStageOverview::class)->page('filed', '', '', '', 1);
        self::assertSame([$run], array_column($page['rows'], 'id'));
        self::assertSame(420_000, $page['rows'][0]['charged_cost']);
        self::assertSame(100_000, $page['rows'][0]['reserved_cost']);
        $html = $this->workflow(['stage'=>'filed']);
        self::assertSame('0,42 USD + 0,10 USD reserviert', $html->evaluate('normalize-space(//tbody//td[@class="workflow-cost"])'));
    }

    #[TestWith(['commandcode_spend'])]
    #[TestWith(['contact_discovery'])]
    #[TestWith(['ai_web_domain_lookup'])]
    public function testWorkflowCostsKeepTextReceiptsWithoutOptionalSources(string $table): void
    {
        $finding = $this->finding('partial.de');
        $round = $this->reportRound($finding);
        $writer = $this->textSpend($round, 'writer', null, 50_000);
        $details = ['round'=>$round, 'writer'=>$writer, 'output'=>'email'];
        if ($table === 'contact_discovery') {
            $details['research'] = ['hunter'=>(string) Uuid::v7()];
        }
        $this->insertRun($finding, $details);
        $this->db->executeStatement('DROP TABLE '.$this->db->quoteIdentifier($table));

        $html = $this->workflow(['stage'=>'filed']);
        self::assertSame('0,05 USD', $html->evaluate('normalize-space(//tbody//td[@class="workflow-cost"])'));
        $report = self::getContainer()->get(WorkflowCosts::class)->report();
        self::assertSame(50_000, $report['periods']['all']['totals']['charged']);
        if ($table === 'commandcode_spend') {
            self::assertNull($report['commandcode']);
        }
        self::assertSame(1, $this->html('/ai/costs')->query('//section[@aria-labelledby="costs-summary"]')->length);
    }

    public function testWorkflowCostColumnShowsUnavailableWithoutRequiredLedger(): void
    {
        $this->insertRun($this->finding('unavailable.de'), []);
        $this->db->executeStatement('CREATE TEMP TABLE ai_text_attempt (id TEXT)');
        try {
            $html = $this->workflow(['stage'=>'filed']);
            self::assertSame('Nicht verfügbar', $html->evaluate('normalize-space(//tbody//td[@class="workflow-cost"])'));
        } finally {
            $this->db->executeStatement('DROP TABLE temp.ai_text_attempt');
        }
    }

    #[TestWith(['finding'])]
    #[TestWith(['domain'])]
    public function testWorkflowCostReportShowsUnavailableWithoutRequiredCaseColumns(string $table): void
    {
        $table = $this->db->quoteIdentifier($table);
        $this->db->executeStatement('CREATE TEMP TABLE '.$table.' (id TEXT)');
        try {
            $report = self::getContainer()->get(WorkflowCosts::class)->report();
            self::assertNull($report);
            $html = $this->html('/ai/costs');
            self::assertSame('Die Kostendatenbank ist noch nicht verfügbar.',
                $html->evaluate('normalize-space(//main[@id="main"]//p[@class="lbb-note"])'));
        } finally {
            $this->db->executeStatement('DROP TABLE temp.'.$table);
        }
    }

    public function testSharedBudgetCountsEachRunAndMarksUnattributedSpend(): void
    {
        $lead = $this->finding('lead.de');
        $other = $this->finding('other.de');
        $budget = self::getContainer()->get(DisclosureBudget::class)->create();
        $round = $this->reportRound($lead);
        $lookupJob = (string) Uuid::v7();
        $openChoice = $this->spend($budget, 70_000, null, contactChoice: true);
        $run = $this->insertRun($lead, ['budgetId'=>$budget, 'round'=>$round, 'research'=>['ai_web'=>$lookupJob],
            'contactChoiceSpend'=>[['cost'=>20_000]], 'contactDispatch'=>['id'=>$openChoice]]);
        $otherRun = $this->insertRun($other, ['budgetId'=>$budget, 'research'=>['ai_web'=>$lookupJob],
            'contactChoiceSpend'=>[['cost'=>20_000]]]);
        $this->textSpend($round, 'writer', $budget, 100_000);
        $this->textSpend($round, 'review', $budget, 50_000);
        $lookup = $this->spend($budget, 40_000, 30_000);
        $this->db->insert('contact_discovery', ['id'=>$lookupJob, 'finding_id'=>$lead->getId(), 'provider'=>'ai_web',
            'result'=>json_encode(['metadata'=>['lookup_id'=>$lookup]], JSON_THROW_ON_ERROR), 'fetched_at'=>'2026-11-27 12:00:00']);
        $this->db->insert('ai_web_domain_lookup', ['id'=>$lookup, 'domain'=>'lead.de', 'state'=>'completed',
            'result'=>'{"metadata":{"model":"claude-sonnet"}}', 'reserved_credits'=>1, 'fetched_at'=>'2026-11-27 12:00:00']);
        $choiceA = $this->spend($budget, 25_000, 20_000, contactChoice: true);
        $choiceB = $this->spend($budget, 25_000, 20_000, contactChoice: true);
        $unknown = $this->spend($budget, 500_000, 500_000);

        $overview = self::getContainer()->get(DisclosureStageOverview::class);
        $rows = $overview->page('filed', '', '', '', 1, 'cost', 'desc')['rows'];
        self::assertSame([$run, $otherRun], array_column($rows, 'id'));
        self::assertSame([180_000, 0], array_column($rows, 'charged_cost'));
        self::assertSame([null, null], array_column($rows, 'reserved_cost'));
        self::assertSame(70_000, $rows[0]['cost_breakdown']['unassigned']['reserved']);
        self::assertSame(30_000, $rows[0]['cost_breakdown']['groups']['metered']['providers']['anthropic']
            ['models']['claude-sonnet']['purposes']['web']['charged']);
        self::assertSame([1, 1], array_map('intval', array_column($rows, 'incomplete_cost')));
        foreach ([$unknown, $openChoice, $choiceA, $choiceB] as $id) {
            $this->db->delete('disclosure_spend', ['id'=>$id]);
        }
        $rows = $overview->page('filed', '', '', '', 1, 'cost', 'desc')['rows'];
        self::assertSame([0, 0], array_map('intval', array_column($rows, 'incomplete_cost')));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testFiledCostSortIncludesHistoricalSecondReviewWithoutBudget(bool $sharedBudget): void
    {
        $budgets = self::getContainer()->get(DisclosureBudget::class);
        $budgetA = $budgets->create();
        $budgetB = $sharedBudget ? $budgetA : $budgets->create();
        $findingA = $this->finding('a.de');
        $findingB = $this->finding('b.de');
        $roundA = $this->reportRound($findingA);
        $roundB = $this->reportRound($findingB);
        $this->textSpend($roundA, 'writer', $budgetA, 54_252);
        $secondReview = $this->textSpend($roundA, 'review', null, 46_882);
        $this->textSpend($roundB, 'writer', $budgetB, 63_072);
        $this->spend(null, 700_000, 700_000);
        $this->textSpend($roundA, 'writer', null, 700_000, 'writer-independent'); // independent writer of the same round
        $runA = $this->insertRun($findingA, ['budgetId'=>$budgetA, 'round'=>$roundA, 'secondReview'=>['job'=>$secondReview]]);
        $runB = $this->insertRun($findingB, ['budgetId'=>$budgetB, 'round'=>$roundB]);

        $overview = self::getContainer()->get(DisclosureStageOverview::class);
        $desc = $overview->page('filed', '', '', '', 1, 'cost', 'desc')['rows'];
        self::assertSame([$runA, $runB], array_column($desc, 'id'));
        self::assertSame([101_134, 63_072], array_column($desc, 'charged_cost'));
        self::assertSame([0, 0], array_map('intval', array_column($desc, 'incomplete_cost')));
        $asc = $overview->page('filed', '', '', '', 1, 'cost', 'asc')['rows'];
        self::assertSame([$runB, $runA], array_column($asc, 'id'));
        self::assertSame([63_072, 101_134], array_column($asc, 'charged_cost'));
    }

    public function testFiledCostExcludesDeletedRunsSpendFromTheRemainingRun(): void
    {
        $this->db->executeStatement('PRAGMA foreign_keys = ON');
        self::assertSame(1, (int) $this->db->fetchOne('PRAGMA foreign_keys'));
        $budgets = self::getContainer()->get(DisclosureBudget::class);
        $sharedBudget = $budgets->create();
        $ownBudget = $budgets->create();
        $findingA = $this->finding('a.de');
        $findingB = $this->finding('b.de');
        $findingC = $this->finding('c.de');
        $roundA = $this->reportRound($findingA);
        $roundB = $this->reportRound($findingB);
        $roundC = $this->reportRound($findingC);
        $this->textSpend($roundA, 'writer', $sharedBudget, 100_000);
        $jobB = $this->textSpend($roundB, 'writer', $sharedBudget, 900_000);
        $this->textSpend($roundC, 'writer', $ownBudget, 500_000);
        $runA = $this->insertRun($findingA, ['budgetId'=>$sharedBudget, 'round'=>$roundA]);
        $runB = $this->insertRun($findingB, ['budgetId'=>$sharedBudget, 'round'=>$roundB]);
        $runC = $this->insertRun($findingC, ['budgetId'=>$ownBudget, 'round'=>$roundC]);

        // The stage's deletion trigger releases claims in the migrated table.
        $this->migrate('20261126030000');
        try {
            $this->db->delete('finding', ['id'=>$findingB->getId()]);
        } finally {
            $this->migrate('20261126030000', down: true);
        }
        self::assertFalse($this->db->fetchOne('SELECT id FROM disclosure_stage_run WHERE id=?', [$runB]));
        self::assertFalse($this->db->fetchOne('SELECT id FROM ai_text_job WHERE id=?', [$jobB]));
        self::assertSame(900_000, (int) $this->db->fetchOne('SELECT s.charged FROM disclosure_spend s
            JOIN ai_text_attempt a ON a.id=s.id WHERE a.job_id=?', [$jobB]));

        $overview = self::getContainer()->get(DisclosureStageOverview::class);
        $rows = $overview->page('filed', '', '', '', 1, 'cost', 'desc')['rows'];
        self::assertSame([$runC, $runA], array_column($rows, 'id'));
        self::assertSame([500_000, 100_000], array_column($rows, 'charged_cost'));
        self::assertSame([0, 1], array_map('intval', array_column($rows, 'incomplete_cost')));

        $html = $this->workflow(['stage'=>'filed', 'sort'=>'cost', 'dir'=>'desc']);
        self::assertSame([$runC, $runA], $this->runIds($html));
        self::assertSame(0, $html->query('(//td[@class="workflow-cost"])[1]//span[@aria-hidden="true"]')->length);
        self::assertSame('*', $html->evaluate('string((//td[@class="workflow-cost"])[2]//span[@aria-hidden="true"])'));
    }

    #[TestWith(['ai_web'])]
    #[TestWith(['contactDispatch'])]
    public function testDeletedContactRunSpendStaysUnlinkedInSharedBudget(string $source): void
    {
        $this->db->executeStatement('PRAGMA foreign_keys = ON');
        $budgets = self::getContainer()->get(DisclosureBudget::class);
        $sharedBudget = $budgets->create();
        $ownBudget = $budgets->create();
        $findingA = $this->finding('a.de');
        $findingB = $this->finding('b.de');
        $findingC = $this->finding('c.de');
        $roundC = $this->reportRound($findingC);
        $this->textSpend($roundC, 'writer', $ownBudget, 500_000);
        $runA = $this->insertRun($findingA, ['budgetId'=>$sharedBudget]);
        $spend = $this->spend($sharedBudget, 900_000, 900_000, contactChoice: $source === 'contactDispatch');
        $details = ['budgetId'=>$sharedBudget];
        if ($source === 'ai_web') {
            $lookupJob = (string) Uuid::v7();
            $this->db->insert('ai_web_domain_lookup', ['id'=>$spend, 'domain'=>'b.de', 'state'=>'done', 'result'=>'{}',
                'reserved_credits'=>1, 'fetched_at'=>'2026-11-27 12:00:00']);
            $this->db->insert('contact_discovery', ['id'=>$lookupJob, 'finding_id'=>$findingB->getId(), 'provider'=>'ai_web',
                'result'=>json_encode(['metadata'=>['lookup_id'=>$spend]], JSON_THROW_ON_ERROR), 'fetched_at'=>'2026-11-27 12:00:00']);
            $details['research'] = ['ai_web'=>$lookupJob];
        } else {
            $details['contactDispatch'] = ['id'=>$spend];
        }
        $runB = $this->insertRun($findingB, $details);
        $runC = $this->insertRun($findingC, ['budgetId'=>$ownBudget, 'round'=>$roundC]);

        $this->migrate('20261126030000');
        try {
            $this->db->delete('finding', ['id'=>$findingB->getId()]);
        } finally {
            $this->migrate('20261126030000', down: true);
        }
        self::assertFalse($this->db->fetchOne('SELECT id FROM disclosure_stage_run WHERE id=?', [$runB]));
        self::assertSame(900_000, (int) $this->db->fetchOne('SELECT charged FROM disclosure_spend WHERE id=?', [$spend]));

        $overview = self::getContainer()->get(DisclosureStageOverview::class);
        $rows = $overview->page('filed', '', '', '', 1, 'cost', 'desc')['rows'];
        self::assertSame([$runC, $runA], array_column($rows, 'id'));
        self::assertSame([500_000, 0], array_column($rows, 'charged_cost'));
        self::assertSame([0, 1], array_map('intval', array_column($rows, 'incomplete_cost')));
        $html = $this->workflow(['stage'=>'filed', 'sort'=>'cost', 'dir'=>'desc']);
        self::assertSame([$runC, $runA], $this->runIds($html));
        self::assertSame('*', $html->evaluate('string((//td[@class="workflow-cost"])[2]//span[@aria-hidden="true"])'));
    }

    #[TestWith([900_000, 900_000])]
    #[TestWith([0, null])]
    public function testUnlinkedFindingAnalysisSpendStaysUnattributedWithStar(int $reserved, ?int $charged): void
    {
        $this->db->executeStatement('PRAGMA foreign_keys = ON');
        $budgets = self::getContainer()->get(DisclosureBudget::class);
        $sharedBudget = $budgets->create();
        $otherBudget = $budgets->create();
        $findingA = $this->finding('a.de');
        $findingB = $this->finding('b.de');
        $findingC = $this->finding('c.de');
        $roundA = $this->reportRound($findingA);
        $roundC = $this->reportRound($findingC);
        $this->textSpend($roundA, 'writer', $sharedBudget, 100_000);
        $this->spend($sharedBudget, $reserved, $charged, findingAnalysis: true);
        $this->textSpend($roundC, 'writer', $otherBudget, 500_000);
        $runA = $this->insertRun($findingA, ['budgetId'=>$sharedBudget, 'round'=>$roundA]);
        $this->insertRun($findingB, ['budgetId'=>$sharedBudget]);
        $runC = $this->insertRun($findingC, ['budgetId'=>$otherBudget, 'round'=>$roundC]);

        $this->migrate('20261126030000');
        try {
            $this->db->delete('finding', ['id'=>$findingB->getId()]);
        } finally {
            $this->migrate('20261126030000', down: true);
        }

        $overview = self::getContainer()->get(DisclosureStageOverview::class);
        $rows = $overview->page('filed', '', '', '', 1, 'cost', 'desc')['rows'];
        self::assertSame([$runC, $runA], array_column($rows, 'id'));
        self::assertSame([500_000, 100_000], array_column($rows, 'charged_cost'));
        self::assertSame([0, 1], array_map('intval', array_column($rows, 'incomplete_cost')));
    }

    public function testManualReviewOfWorkflowWriterWithoutBudgetIsExcluded(): void
    {
        $budgets = self::getContainer()->get(DisclosureBudget::class);
        $ownBudget = $budgets->create();
        $otherBudget = $budgets->create();
        $findingA = $this->finding('a.de');
        $findingB = $this->finding('b.de');
        $roundA = $this->reportRound($findingA);
        $roundB = $this->reportRound($findingB);
        $writer = $this->textSpend($roundA, 'writer', $ownBudget, 100_000);
        $secondReview = $this->textSpend($roundA, 'review', null, 40_000);
        $this->textSpend($roundA, 'review', null, 700_000, 'review-manual', $writer);
        $this->textSpend($roundB, 'writer', $otherBudget, 500_000);
        $runA = $this->insertRun($findingA, ['budgetId'=>$ownBudget, 'round'=>$roundA,
            'writer'=>$writer, 'secondReview'=>['job'=>$secondReview]]);
        $runB = $this->insertRun($findingB, ['budgetId'=>$otherBudget, 'round'=>$roundB]);

        $overview = self::getContainer()->get(DisclosureStageOverview::class);
        $rows = $overview->page('filed', '', '', '', 1, 'cost', 'desc')['rows'];
        self::assertSame([$runB, $runA], array_column($rows, 'id'));
        self::assertSame([500_000, 140_000], array_column($rows, 'charged_cost'));
        self::assertSame([0, 0], array_map('intval', array_column($rows, 'incomplete_cost')));
    }

    public function testFiledSortCyclesAndResetsPageWhileKeepingFiltersAndStableTies(): void
    {
        self::getContainer()->get(SettingsService::class)->save(['inventory.page_size'=>'10']);
        $budgets = self::getContainer()->get(DisclosureBudget::class);
        $runs = [];
        for ($i = 1; $i <= 12; ++$i) {
            $budget = $budgets->create();
            $finding = $this->finding('case.de');
            $round = $this->reportRound($finding);
            $runs[] = $this->insertRun($finding, ['budgetId'=>$budget, 'round'=>$round], updated: 100 - $i);
            $this->textSpend($round, 'writer', $budget, $i === 12 ? null : max($i, 2) * 10_000, reserved: 800_000);
        }
        $this->insertRun($this->finding('excluded.net'), []);
        $this->insertRun($this->finding('case.de', 'other'), []);
        $this->insertRun($this->finding('case.de'), [], stage: 4);
        $this->insertRun($this->finding('case.de'), [], state: 'waiting', reason: 'draft_removed');

        $query = ['stage'=>'filed', 'tld'=>'dach', 'type'=>'fixture', 'state'=>'done', 'page'=>'2'];
        $filters = array_diff_key($query, ['page'=>true]);
        $default = $this->workflow($query + ['tag'=>['example']]);
        self::assertSame(array_slice($runs, 10), $this->runIds($default));
        self::assertSame('none', $default->evaluate('string(//th[@aria-sort]/@aria-sort)'));

        $descendingQuery = $this->linkQuery($default, '//th[@aria-sort]/a');
        self::assertSame($filters + ['tag'=>['example'], 'sort'=>'cost', 'dir'=>'desc'], $descendingQuery);
        $descending = $this->workflow($descendingQuery);
        self::assertSame('descending', $descending->evaluate('string(//th[@aria-sort]/@aria-sort)'));
        self::assertSame(array_reverse(array_slice($runs, 2)), $this->runIds($descending));
        $roundQuery = $this->linkQuery($descending, '(//article[@data-workflow-row])[1]//a[contains(@href, "/report-rounds?")]');
        self::assertSame('/ai/workflow?stage=filed&tld=dach&type=fixture&state=done&sort=cost&dir=desc', $roundQuery['return']);
        self::assertSame('label-'.$runs[11].' status-'.$runs[11], $descending->evaluate('string((//article[@data-workflow-row])[1]/@aria-labelledby)'));
        self::assertSame('label-'.$runs[11].' cost-'.$runs[11], $descending->evaluate('string((//td[@class="workflow-cost"])[1]/@aria-labelledby)'));
        $descendingNext = $this->linkQuery($descending, '//a[@rel="next"]');
        self::assertSame([$runs[1], $runs[0]], $this->runIds($this->workflow($descendingNext)));

        $ascendingQuery = $this->linkQuery($descending, '//th[@aria-sort]/a');
        self::assertSame(array_replace($descendingQuery, ['dir'=>'asc']), $ascendingQuery);
        $ascending = $this->workflow($ascendingQuery);
        self::assertSame('ascending', $ascending->evaluate('string(//th[@aria-sort]/@aria-sort)'));
        self::assertSame([$runs[1], $runs[0], ...array_slice($runs, 2, 8)], $this->runIds($ascending));
        self::assertSame($query + ['sort'=>'cost', 'dir'=>'asc'], $this->linkQuery($ascending, '//a[@rel="next"]'));
        self::assertSame($filters + ['tag'=>['example']], $this->linkQuery($ascending, '//th[@aria-sort]/a'));
        self::assertSame(array_slice($runs, 10), $this->runIds($this->workflow($query + ['sort'=>['cost'], 'dir'=>'desc'])));
    }

    public function testWorkflowCostBreakdownShowsBillingProviderModelAndPurpose(): void
    {
        $finding = $this->finding('costs.de');
        $round = $this->reportRound($finding);
        $budget = self::getContainer()->get(DisclosureBudget::class)->create();
        $writer = $this->textSpend($round, 'writer', $budget, 20_000,
            attempt: ['provider_model'=>'kimi-k3', 'pool'=>'http:ui-commandcode']);
        $review = $this->textSpend($round, 'review', $budget, 0,
            attempt: ['tariff'=>'{"billing":"subscription"}','comparison_cost'=>35_000,'quota_used'=>1],
            profile: ['model'=>'gpt-6.2-sol','connection'=>['endpoint'=>'https://api.openai.com/v1/chat/completions']]);
        $second = $this->textSpend($round, 'review', null, 10_000, 'second',
            attempt: ['provider_model'=>'claude-opus']);
        $this->textSpend($round, 'review', $budget, 0, 'quota-only',
            attempt: ['pool'=>'http:ui-nanogpt-plan', 'provider_model'=>'glm', 'quota_used'=>1]);
        $this->textSpend($round, 'writer', $budget, 100_000, 'simulated', attempt: ['simulated'=>1]);
        $this->insertRun($finding, ['budgetId'=>$budget,'round'=>$round,'writer'=>$writer,
            'review'=>$review,'secondReview'=>['job'=>$second]]);

        $page = self::getContainer()->get(DisclosureStageOverview::class)->page('filed', '', '', '', 1);
        $run = $page['rows'][0];
        $groups = $run['cost_breakdown']['groups'];
        self::assertSame(30_000, $run['charged_cost']);
        self::assertSame(0, $groups['subscription']['charged']);
        self::assertSame(35_000, $groups['subscription']['providers']['openai']['models']['gpt-6.2-sol']['purposes']['review']['comparison']);
        self::assertNull($groups['subscription']['providers']['nanogpt']['models']['glm']['comparison']);
        self::assertSame(20_000, $groups['metered']['providers']['commandcode']['models']['kimi-k3']['purposes']['writer']['charged']);
        self::assertSame(10_000, $groups['metered']['providers']['anthropic']['models']['claude-opus']['purposes']['second_review']['charged']);

        $html = $this->workflow(['stage'=>'filed']);
        self::assertStringContainsString('Vergleichswert: 0,035 USD', $html->evaluate('normalize-space(//div[@class="cost-groups"])'));
        self::assertSame('/ai/costs', $html->evaluate('string(//header[contains(@class,"lbb-pagehead")]//a[@href="/ai/costs"]/@href)'));
        self::assertSame('page', $this->html('/ai/costs')->evaluate('string(//a[@href="/ai/costs" and @aria-current]/@aria-current)'));
    }

    public function testWorkflowCostWindowsAndUnassignedBookings(): void
    {
        $now = 1_800_000_000;
        $budget = self::getContainer()->get(DisclosureBudget::class)->create();
        $a = $this->finding('alpha.de');
        $b = $this->finding('beta.de');
        $roundA = $this->reportRound($a);
        $roundB = $this->reportRound($b);
        $this->insertRun($a, ['budgetId'=>$budget,'round'=>$roundA,'contactChoiceSpend'=>[['cost'=>40_000]]]);
        $this->insertRun($b, ['budgetId'=>$budget,'round'=>$roundB]);
        $this->textSpend($roundA, 'writer', $budget, 10_000, 'day', attempt: ['finished'=>$now - 86_400]);
        $this->textSpend($roundA, 'writer', $budget, 20_000, 'week', attempt: ['finished'=>$now - 604_800]);
        $this->textSpend($roundA, 'writer', $budget, 50_000, 'old', attempt: ['finished'=>$now - 604_801]);
        $this->textSpend($roundA, 'writer', $budget, 90_000, 'future', attempt: ['finished'=>$now + 1]);
        $this->textSpend($roundA, 'writer', $budget, 30_000, 'undated', attempt: ['finished'=>null]);
        $this->textSpend($roundA, 'writer', null, 60_000, 'unlinked', attempt: ['finished'=>$now]);
        $this->textSpend($roundB, 'writer', $budget, null, 'reservation', reserved: 5_000, attempt: ['started'=>$now]);
        $this->spend($budget, 40_000, 40_000, contactChoice: true);
        $this->spend($budget, 70_000, 70_000, findingAnalysis: true);
        $this->db->insert('commandcode_spend', ['id'=>(string) Uuid::v7(),'reserved'=>80_000,'charged'=>80_000]);

        $report = self::getContainer()->get(WorkflowCosts::class)->report($now);
        $periods = $report['periods'];
        self::assertSame([70_000, 90_000, 280_000], array_values(array_map(static fn ($p) => $p['totals']['charged'], $periods)));
        self::assertSame(5_000, $periods['day']['totals']['reserved']);
        self::assertSame(60_000, $periods['day']['unassigned']['charged']);
        self::assertSame(200_000, $periods['all']['unassigned']['charged']);
        self::assertSame(140_000, $periods['all']['undated']['charged']);
        self::assertSame(40_000, $periods['all']['groups']['metered']['providers']['anthropic']['models']['']['purposes']['contact']['charged']);
        self::assertSame(70_000, $periods['all']['groups']['metered']['providers']['anthropic']['models']['']['purposes']['cribrum']['charged']);
        self::assertSame(80_000, $report['top'][0]['charged']);
        self::assertEquals(['charged'=>80_000, 'reserved'=>null], $report['commandcode']);
    }

    public function testWorkflowCostMigrationPreservesBookingMetadataAndTotalsAcrossRollback(): void
    {
        $historical = $this->spend(null, 12_345, 12_345);
        $this->migrate('20261129150000');

        $budget = self::getContainer()->get(DisclosureBudget::class);
        $id = (string) Uuid::v7();
        self::assertNull($budget->reserve($id, null, 'anthropic', 67_890));
        $budget->settle($id, 67_890);
        $metadata = 'SELECT created_at,purpose FROM disclosure_spend WHERE id=?';
        self::assertSame(['created_at'=>null, 'purpose'=>null], $this->db->fetchAssociative($metadata, [$historical]));
        $booking = $this->db->fetchAssociative($metadata, [$id]);
        $now = $booking['created_at'];
        self::assertIsInt($now);
        self::assertSame('provider_request', $booking['purpose']);

        $costs = self::getContainer()->get(WorkflowCosts::class);
        $report = $costs->report($now);
        self::assertSame(67_890, $report['periods']['day']['totals']['charged']);
        self::assertSame(67_890, $report['periods']['week']['totals']['charged']);
        self::assertSame(80_235, $report['periods']['all']['totals']['charged']);

        $this->migrate('20261129150000', down: true);
        self::assertSame($report, $costs->report($now));
        $this->migrate('20261129150000');
        self::assertSame($booking, $this->db->fetchAssociative($metadata, [$id]));
        self::assertSame($report, $costs->report($now));
    }

    public function testWorkflowCostPreservesSupportedReviewRolesAcrossRevisions(): void
    {
        $finding = $this->finding('reviews.de');
        $round = $this->reportRound($finding);
        $writer = $this->textSpend($round, 'writer', null, 5_000);
        $revision = $this->textSpend($round, 'revision', null, 5_000, 'revision', $writer);
        $latest = $this->textSpend($round, 'revision', null, 5_000, 'latest', $revision);
        $first = $this->textSpend($round, 'review', null, 10_000, 'first', $writer);
        $second = $this->textSpend($round, 'review', null, 20_000, 'second', $revision);
        $unknown = $this->textSpend($round, 'review', null, 30_000, 'historical', $revision);
        $run = $this->insertRun($finding, ['round'=>$round, 'writer'=>$latest, 'reviewJobs'=>[$first, $second, $unknown],
            'autoRevisions'=>[['writer'=>$writer, 'review'=>$first, 'revision'=>$revision],
                ['writer'=>$revision, 'review'=>$second, 'revision'=>$latest, 'second'=>true]]]);

        $costs = self::getContainer()->get(WorkflowCosts::class);
        $purposes = $costs->forRuns([$run])[$run]['groups']['metered']['providers']['anthropic']['models']['']['purposes'];
        self::assertSame(10_000, $purposes['review']['charged']);
        self::assertSame(20_000, $purposes['second_review']['charged']);
        self::assertSame(30_000, $purposes['review_unknown']['charged']);
        $html = $this->workflow(['stage'=>'filed']);
        self::assertStringContainsString('Review (Rolle unklar)', $html->evaluate('normalize-space(//div[@class="cost-groups"])'));
    }

    public function testWorkflowCostDoesNotAssignContestedReceipts(): void
    {
        $finding = $this->finding('contested.de');
        $round = $this->reportRound($finding);
        $writer = $this->textSpend($round, 'writer', null, 40_000);
        $runs = [
            $this->insertRun($finding, ['round'=>$round,'writer'=>$writer]),
            $this->insertRun($finding, ['round'=>$round,'writer'=>$writer], basis: 'second'),
        ];

        $costs = self::getContainer()->get(WorkflowCosts::class);
        self::assertSame([], $costs->forRuns($runs));
        self::assertSame(40_000, $costs->report(10)['periods']['all']['unassigned']['charged']);
    }

    public function testWorkflowCostMarksContestedWebReceiptWithoutDisclosureSpend(): void
    {
        $finding = $this->finding('contested-web.de');
        $lookup = (string) Uuid::v7();
        $discovery = (string) Uuid::v7();
        $this->db->insert('ai_web_domain_lookup', ['id'=>$lookup, 'domain'=>'contested-web.de', 'state'=>'completed',
            'result'=>'{"metadata":{"cost_microusd":70000}}', 'reserved_credits'=>1, 'fetched_at'=>'2026-11-27 12:00:00']);
        $this->db->insert('contact_discovery', ['id'=>$discovery, 'finding_id'=>$finding->getId(), 'provider'=>'ai_web',
            'result'=>json_encode(['metadata'=>['lookup_id'=>$lookup]], JSON_THROW_ON_ERROR), 'fetched_at'=>'2026-11-27 12:00:00']);
        $details = ['research'=>['ai_web'=>$discovery]];
        $runs = [$this->insertRun($finding, $details), $this->insertRun($finding, $details, basis: 'replacement')];

        $overview = self::getContainer()->get(DisclosureStageOverview::class);
        foreach ($runs as $id) {
            $row = $overview->page('filed', '', '', '', 1, runId: $id)['rows'][0];
            self::assertSame(0, $row['charged_cost']);
            self::assertSame(1, (int) $row['incomplete_cost']);
        }
        $period = self::getContainer()->get(WorkflowCosts::class)->report(1_800_000_000)['periods']['all'];
        self::assertSame(70_000, $period['totals']['charged']);
        self::assertSame(70_000, $period['unassigned']['charged']);
    }

    public function testWorkflowCostPerCompletedMailUsesRunCohort(): void
    {
        $now = 1_800_000_000;
        $budget = self::getContainer()->get(DisclosureBudget::class)->create();
        $finding = $this->finding('draft.de');
        $round = $this->reportRound($finding);
        $writer = $this->textSpend($round, 'writer', $budget, 30_000, attempt: ['finished'=>$now - 30]);
        $this->textSpend($round, 'review', $budget, 10_000, attempt: ['finished'=>$now - 900_000]);
        $this->insertRun($finding, ['budgetId'=>$budget,'round'=>$round,'writer'=>$writer,'output'=>'email'], stage: 4);

        $filed = $this->insertRun($this->finding('filed.de'), ['output'=>'email']);
        $this->db->update('disclosure_stage_run', ['history'=>json_encode([
            ['stage'=>5,'state'=>'done','at'=>$now - 90_000],
            ['stage'=>5,'reason'=>'draft_removed','at'=>$now],
        ])], ['id'=>$filed]);
        $this->insertRun($this->finding('undated.de'), []);
        foreach (['form_text', 'email'] as $output) {
            $finding = $this->finding($output.'.de');
            $round = $this->reportRound($finding);
            $writer = $this->textSpend($round, 'writer', $budget, 100_000, attempt: ['finished'=>$now - 20]);
            if ($output === 'email') {
                $this->db->update('ai_text_job', ['state'=>'failed'], ['id'=>$writer]);
            }
            $this->insertRun($finding, ['budgetId'=>$budget,'round'=>$round,'writer'=>$writer,'output'=>$output], stage: 4);
        }

        $periods = self::getContainer()->get(WorkflowCosts::class)->report($now)['periods'];
        self::assertSame([1,2,3], array_column($periods, 'drafts'));
        self::assertSame([40_000,20_000,13_333], array_column($periods, 'cost_per_draft'));
        self::assertSame([40_000,40_000,40_000], array_column($periods, 'draft_charged'));
    }

    public function testWorkflowCostCountsFirstFilingWhileReplacementWriterIsOpen(): void
    {
        $now = 1_800_000_000;
        $finding = $this->finding('replacement.de');
        $round = $this->reportRound($finding);
        $original = $this->textSpend($round, 'writer', null, 50_000, 'original', attempt: ['finished'=>$now - 100_000]);
        $replacement = $this->textSpend($round, 'writer', null, null, 'replacement', reserved: 10_000);
        $run = $this->insertRun($finding, ['output'=>'email', 'round'=>$round, 'writer'=>$replacement,
            'writerJobs'=>[$original, $replacement], 'pilotRetries'=>['replace_draft'=>['writer'=>$original]]],
            stage: 3, state: 'running');
        $events = [
            ['stage'=>5,'state'=>'done','at'=>$now - 90_000],
            ['stage'=>3,'state'=>'running','at'=>$now - 20_000],
        ];
        $this->db->update('disclosure_stage_run', ['history'=>json_encode($events)], ['id'=>$run]);

        $costs = self::getContainer()->get(WorkflowCosts::class);
        $periods = $costs->report($now)['periods'];
        self::assertSame([0,1,1], array_column($periods, 'drafts'));
        self::assertSame([null,50_000,50_000], array_column($periods, 'cost_per_draft'));

        $this->db->update('ai_text_job', ['state'=>'done'], ['id'=>$replacement]);
        $this->db->update('ai_text_attempt', ['state'=>'done', 'finished'=>$now - 10_000], ['job_id'=>$replacement]);
        $events[] = ['stage'=>5,'state'=>'done','at'=>$now - 5_000];
        $this->db->update('disclosure_stage_run', ['stage'=>5, 'state'=>'done', 'history'=>json_encode($events)], ['id'=>$run]);
        self::assertSame([0,1,1], array_column($costs->report($now)['periods'], 'drafts'));
    }

    public function testWorkflowCostTopTwentyLinksToHistoricalRuns(): void
    {
        $budget = self::getContainer()->get(DisclosureBudget::class)->create();
        $runs = [];
        for ($i = 1; $i <= 23; ++$i) {
            $finding = $this->finding('rank-'.$i.'.de');
            $round = $this->reportRound($finding);
            $writer = $this->textSpend($round, 'writer', $budget, $i * 1000);
            $runs[] = $this->insertRun($finding, ['budgetId'=>$budget,'round'=>$round,'writer'=>$writer], stage: 4);
        }
        $this->insertRun($finding, [], stage: 2, basis: 'newer');
        $expected = array_slice(array_reverse($runs), 0, 20);
        self::assertSame($expected, array_column(self::getContainer()->get(WorkflowCosts::class)->report()['top'], 'id'));
        $html = $this->html('/ai/costs');
        self::assertSame(20, $html->query('//section[@aria-labelledby="costs-top"]//tbody/tr')->length);
        $path = $html->evaluate('string((//section[@aria-labelledby="costs-top"]//tbody//a)[1]/@href)');
        self::assertSame('/ai/workflow?run='.$expected[0].'#run-'.$expected[0], $path);
        self::assertSame([$expected[0]], $this->runIds($this->html($path)));
    }

    private function migrate(string $version, bool $down = false): void
    {
        require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
        $class = 'DoctrineMigrations\\Version'.$version;
        $migration = new $class($this->db, new NullLogger());
        if ($down) {
            $migration->down(new Schema());
        } else {
            $migration->up(new Schema());
        }
        foreach ($migration->getSql() as $sql) {
            $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
        }
    }

    private function finding(string $host, string $type = 'fixture'): Finding
    {
        $domain = $this->entityManager->getRepository(Domain::class)->findOneBy(['hostname'=>$host]);
        if ($domain === null) {
            $domain = (new Domain())->setHostname($host)->setScheme('https');
            $this->entityManager->persist($domain);
        }
        $finding = (new Finding())->setDomain($domain)->setTitle($host)->setType($type)
            ->setUrl('https://'.$host.'/'.Uuid::v7())->setMethod('GET')->setStatus('new');
        $this->entityManager->persist($finding);
        $this->entityManager->flush();
        return $finding;
    }

    private function insertRun(Finding $finding, array $details, int $updated = 1, int $stage = 5, string $state = 'done', ?string $reason = null, string $basis = 'fixture'): string
    {
        $id = (string) Uuid::v7();
        $this->db->insert('disclosure_stage_run', ['id'=>$id, 'finding_id'=>$finding->getId(), 'basis'=>$basis,
            'stage'=>$stage, 'target'=>5, 'state'=>$state, 'reason'=>$reason, 'details'=>json_encode((object) $details, JSON_THROW_ON_ERROR),
            'history'=>'[]', 'updated_at'=>$updated]);
        return $id;
    }

    private function spend(?string $budget, int $reserved, ?int $charged, bool $contactChoice = false, bool $findingAnalysis = false): string
    {
        $id = (string) Uuid::v7();
        $this->db->insert('disclosure_spend', ['id'=>$id, 'budget_id'=>$budget, 'provider'=>'anthropic',
            'reserved'=>$reserved, 'charged'=>$charged, 'contact_choice'=>(int) $contactChoice,
            'finding_analysis'=>(int) $findingAnalysis]);
        return $id;
    }

    private function reportRound(Finding $finding): string
    {
        $round = (string) Uuid::v7();
        $this->db->insert('ai_text_round', ['id'=>$round, 'finding_id'=>$finding->getId(),
            'basis'=>'{}', 'basis_hash'=>'fixture', 'state'=>'open', 'created_at'=>1]);
        return $round;
    }

    private function textSpend(string $round, string $kind, ?string $budget, ?int $charge, ?string $identity = null,
        ?string $parentId = null, ?int $reserved = null, array $attempt = [], array $profile = []): string
    {
        $job = (string) Uuid::v7();
        $reserved ??= $charge ?? 0;
        $this->db->insert('ai_text_job', ['id'=>$job, 'round_id'=>$round, 'kind'=>$kind, 'parent_id'=>$parentId,
            'identity'=>$identity ?? $kind, 'config'=>json_encode($profile ? ['profile'=>$profile] : (object) []),
            'state'=>$charge === null ? 'running' : 'done', 'created_at'=>1]);
        $this->db->insert('ai_text_attempt', $attempt + ['id'=>$this->spend($budget, $reserved, $charge), 'job_id'=>$job,
            'attempt_no'=>1, 'pool'=>'fixture', 'state'=>$charge === null ? 'running' : 'done',
            'started'=>1, 'finished'=>$charge === null ? null : 2, 'expires'=>3, 'reserved'=>$reserved, 'simulated'=>0]);
        return $job;
    }

    private function workflow(array $query): \DOMXPath
    {
        return $this->html('/ai/workflow?'.http_build_query($query));
    }

    private function html(string $path): \DOMXPath
    {
        $request = Request::create($path);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $response = self::$kernel->handle($request);
        self::assertSame(200, $response->getStatusCode());
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        return new \DOMXPath($dom);
    }

    private function linkQuery(\DOMXPath $html, string $xpath): array
    {
        $url = $html->evaluate('string('.$xpath.'/@href)');
        self::assertNotSame('', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        return $query;
    }

    private function runIds(\DOMXPath $html): array
    {
        return array_map(static fn (\DOMElement $row): string => substr($row->getAttribute('id'), 4),
            iterator_to_array($html->query('//article[@data-workflow-row]')));
    }
}
