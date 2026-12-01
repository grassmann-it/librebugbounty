<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\BudgetTopUpCommand;
use App\Service\{AiConnectionStore, OpenAiWebContactProvider, PublishedContactPage};
use App\Tests\Support\BudgetCommandFixture;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Uid\Uuid;

final class BudgetTopUpCommandTest extends BudgetCommandFixture
{
    private CommandTester $tester;

    protected function setUp(): void
    {
        parent::setUp();
        $http = new MockHttpClient(static function (): never {
            throw new \LogicException('The budget command must never contact a provider.');
        });
        $web = new OpenAiWebContactProvider($http, new PublishedContactPage($http),
            new AiConnectionStore(APP_TEST_ROOT.'/budget-test-ai-setup'), 'synthetic-test-value', db: $this->db);
        $this->db->insert('setting', ['id'=>OpenAiWebContactProvider::SETTING, 'value'=>'openai:'.OpenAiWebContactProvider::MODEL]);
        $this->tester = new CommandTester(new BudgetTopUpCommand($this->db, $this->budgets, $web));
    }

    public function testBudgetTopUpResumesExactlyOneRunAndKeepsTheApprovedCeilings(): void
    {
        $budget = $this->budgets->create(60000);
        [$sibling] = $this->runRow('sibling.example.org', ['budgetId'=>$budget, 'web'=>50000], 'budget_pending');
        [$run, $finding] = $this->runRow('case.example.org', ['budgetId'=>$budget, 'web'=>75000], 'budget_pending');
        $booking = (string)Uuid::v7();
        self::assertNull($this->budgets->reserve($booking, $budget, 'openai', 50000));
        $this->db->insert('contact_discovery', ['id'=>(string)Uuid::v7(), 'finding_id'=>$finding, 'provider'=>'ai_web',
            'fetched_at'=>'2026-01-01 00:00:00', 'result'=>json_encode(['metadata'=>['lookup_id'=>$booking]], JSON_THROW_ON_ERROR)]);

        $args = ['--run-id'=>$run, '--usd-per-budget'=>'0.0681', '--max-total-usd'=>'0.0681'];
        self::assertSame(Command::SUCCESS, $this->tester->execute($args));
        $preview = $this->commandResult($this->tester);
        self::assertSame('preview', $preview['status']);
        self::assertSame(68100, $preview['total_increase_microusd']);
        self::assertSame(101550, $preview['items'][0]['queue_after_microusd']);
        self::assertSame($run, $preview['items'][0]['runs'][0]['run_id']);
        self::assertSame(0, $this->auditCount());
        self::assertSame('blocked', $this->db->fetchOne('SELECT state FROM disclosure_stage_run WHERE id=?', [$run]));

        self::assertSame(Command::INVALID, $this->tester->execute($args + ['--yes'=>true]));
        self::assertSame(Command::SUCCESS, $this->tester->execute($args + ['--yes'=>true, '--revision'=>$preview['revision']]));
        $row = $this->db->fetchAssociative('SELECT state,reason,details,history FROM disclosure_stage_run WHERE id=?', [$run]);
        self::assertSame(['running', null], [$row['state'], $row['reason']]);
        self::assertSame(101550, json_decode($row['details'], true, flags: JSON_THROW_ON_ERROR)['web']);
        self::assertSame('top_up', json_decode($row['history'], true, flags: JSON_THROW_ON_ERROR)[0]['budgetAction']);
        self::assertSame('blocked', $this->db->fetchOne('SELECT state FROM disclosure_stage_run WHERE id=?', [$sibling]));
        self::assertSame(1, $this->auditCount());
        self::assertSame($preview['revision'], $this->db->fetchOne('SELECT revision FROM disclosure_budget_audit'));
        self::assertNull($this->budgets->reserve((string)Uuid::v7(), $budget, 'openai', 51550));
        self::assertSame('budget_reached', $this->budgets->reserve((string)Uuid::v7(), $budget, 'openai', 50000));
    }

    #[TestWith(['per_budget_cap'])]
    #[TestWith(['total_cap'])]
    #[TestWith(['provider_cap'])]
    #[TestWith(['queue_cap'])]
    public function testBudgetTopUpRejectsTheEntireBatchAtAnyCap(string $code): void
    {
        $first = $this->budgets->create(30000);
        $second = $this->budgets->create(20000);
        $this->runRow('first.example.org', ['budgetId'=>$first, 'web'=>60000], 'budget_pending');
        $this->runRow('second.example.org', ['budgetId'=>$second, 'web'=>60000], 'budget_pending');
        if ($code === 'provider_cap') {
            $this->db->insert('setting', ['id'=>'ai.budget.openai', 'value'=>'103099']);
        }
        if ($code === 'queue_cap') {
            $this->db->insert('setting', ['id'=>'stages.budget', 'value'=>'51549']);
        }
        $args = ['--budget-id'=>[$second, $first, $second], '--usd-per-budget'=>$code === 'per_budget_cap' ? '0.025' : '0.03155',
            '--max-total-usd'=>$code === 'total_cap' ? '0.053099' : '0.0531'];
        self::assertSame(Command::FAILURE, $this->tester->execute($args));
        self::assertSame($code, $this->commandResult($this->tester)['code']);
        self::assertSame([20000, 30000], $this->db->fetchFirstColumn('SELECT limit_microusd FROM disclosure_budget ORDER BY limit_microusd'));
        self::assertSame(0, $this->auditCount());
    }

    public function testBudgetTopUpRejectsAChangedReservationAcrossTheBatch(): void
    {
        $first = $this->budgets->create(30000);
        $second = $this->budgets->create(30000);
        $this->runRow('first.example.org', ['budgetId'=>$first, 'web'=>60000], 'budget_pending');
        $this->runRow('second.example.org', ['budgetId'=>$second, 'web'=>60000], 'budget_pending');
        $args = ['--reason'=>'budget_pending', '--usd-per-budget'=>'0.07', '--max-total-usd'=>'0.1'];
        self::assertSame(Command::SUCCESS, $this->tester->execute($args));
        $preview = $this->commandResult($this->tester);
        self::assertCount(2, $preview['items']);
        self::assertNull($this->budgets->reserve((string)Uuid::v7(), $second, 'openai', 5000));
        self::assertSame(Command::FAILURE, $this->tester->execute($args + ['--yes'=>true, '--revision'=>$preview['revision']]));
        self::assertSame('revision_changed', $this->commandResult($this->tester)['code']);
        self::assertSame([30000, 30000], $this->db->fetchFirstColumn('SELECT limit_microusd FROM disclosure_budget'));
        self::assertSame(0, $this->auditCount());
    }
}
