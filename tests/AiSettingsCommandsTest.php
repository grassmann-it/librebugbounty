<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\{AiConnectionStore, AiModelPromptStore, AiPlanQuota, ContactSelection, ReportRoundCatalog, SettingsService};
use Doctrine\DBAL\Schema\Schema;
use Psr\Log\{LoggerInterface, NullLogger};
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\EventListener\ErrorListener;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\{BufferedOutput, ConsoleOutput};
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;

final class AiSettingsCommandsTest extends DatabaseTestCase
{
    private const KEY = 'isolated-ai-command-test-credential';
    private const RATES = ['source'=>'Fixture pricing', 'checked'=>'2026-11-26', 'currency'=>'USD', 'input'=>1000, 'cached'=>250, 'output'=>2000];
    private const VAULT = '/ai-setup/connections.json';

    private Application $application;
    private AiConnectionStore $accounts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->application = new Application(self::$kernel);
        $this->accounts = self::getContainer()->get(AiConnectionStore::class);
    }

    protected function usesGermanCopy(): bool
    {
        return false;
    }

    public function testBudgetShowReadsDefaultsAndOverrides(): void
    {
        self::getContainer()->get(SettingsService::class)->save(['ai.budget.google'=>'123456']);

        $result = $this->runCommand('app:ai:budget:show');

        self::assertSame(Command::SUCCESS, $result->getStatusCode(), $result->getErrorOutput());
        self::assertSame([
            'stages.budget 25.000000 USD',
            'ai.budget.openai 50.000000 USD',
            'ai.budget.anthropic 20.000000 USD',
            'ai.budget.google 0.123456 USD',
            'ai.budget.commandcode 25.000000 USD',
        ], explode("\n", trim($result->getDisplay())));
        self::assertSame(1, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM setting'));
        self::assertFileDoesNotExist(APP_TEST_ROOT.self::VAULT);
    }

    public function testBudgetSetPreviewsValidatesAndPersistsOnlyTheSelectedKey(): void
    {
        $db = $this->entityManager->getConnection();
        $command = 'app:ai:budget:set';
        $key = 'ai.budget.anthropic';
        $arguments = ['--key'=>$key, '--usd'=>'0,123456'];
        $preview = $this->runCommand($command, $arguments + ['--dry-run'=>true]);
        self::assertSame(Command::SUCCESS, $preview->getStatusCode(), $preview->getErrorOutput());
        self::assertSame("$key 20.000000 USD → 0.123456 USD (dry run)", trim($preview->getDisplay()));
        foreach ([
            ['--key'=>'ai.budget.custom', '--usd'=>'25'],
            ['--key'=>$key, '--usd'=>'1000.000001'],
            ['--key'=>$key, '--usd'=>'0.1234567'],
            ['--key'=>$key, '--usd'=>'-1', '--dry-run'=>true],
            ['--key'=>$key],
        ] as $invalid) {
            self::assertSame(Command::FAILURE, $this->runCommand($command, $invalid)->getStatusCode());
        }
        self::assertSame([], $db->fetchAllKeyValue('SELECT id,value FROM setting'));
        $saved = $this->runCommand($command, $arguments);
        self::assertSame(Command::SUCCESS, $saved->getStatusCode(), $saved->getErrorOutput());
        self::assertSame("$key 20.000000 USD → 0.123456 USD", trim($saved->getDisplay()));
        self::assertSame([$key=>'123456'], $db->fetchAllKeyValue('SELECT id,value FROM setting'));
        self::assertSame("$key 0.123456 USD → 0.000000 USD", trim($this->runCommand($command, ['--key'=>$key, '--usd'=>'0'])->getDisplay()));
    }

    public function testRoutesShowUsesSavedDefaultsBudgetAndQuotaWithoutProviderRequests(): void
    {
        $settings = self::getContainer()->get(SettingsService::class);
        $http = new MockHttpClient(static fn () => throw new \LogicException('Unexpected provider request.'));
        self::getContainer()->set(AiPlanQuota::class, new AiPlanQuota($this->accounts, $http, $settings));
        $this->accounts->connect('openai', self::KEY, models: ['sql-draft']);
        $this->accounts->connect('synthetic', self::KEY, models: ['draft-review']);
        $this->accounts->connect('codex', '', models: ['manual-draft']);
        $rows = $this->accounts->connections();
        $this->accounts->assign('openai', 'sql-draft', ['writer'], 'Fixture private prompt', self::RATES, 1000000,
            $rows['openai']['generation']);
        $this->accounts->assign('synthetic', 'draft-review', ['reviewer'], null, null, null,
            $rows['synthetic']['generation'], billing:'subscription', confirmSubscription:true);
        $this->accounts->assign('codex', 'manual-draft', ['writer'], null, null, null, $rows['codex']['generation']);
        $reviewer = AiConnectionStore::profileId('synthetic', 'draft-review');
        $settings->save([
            'ai.round.writer_sql'=>AiConnectionStore::profileId('openai', 'sql-draft'),
            'ai.manual.writer'=>AiConnectionStore::profileId('codex', 'manual-draft'),
            'ai.round.reviewer'=>$reviewer,
            ContactSelection::ROUTE=>$reviewer,
            'ai.budget.openai'=>'0',
            'ai.quota.synthetic.'.$rows['synthetic']['generation']=>'{"time":1795700000,"windows":[{"window":"week","percent":9}]}',
        ]);
        $before = file_get_contents(APP_TEST_ROOT.self::VAULT);

        $result = $this->runCommand('app:ai:routes:show');

        self::assertSame(Command::SUCCESS, $result->getStatusCode(), $result->getErrorOutput());
        self::assertStringNotContainsString(self::KEY, $result->getDisplay());
        self::assertStringNotContainsString('Fixture private prompt', $result->getDisplay());
        $routes = json_decode($result->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['writer', 'writer_sql', 'reviewer', 'contact_choice'], array_keys($routes));
        self::assertSame(['provider'=>'codex', 'model'=>'manual-draft', 'billing'=>'cli'], $routes['writer']['manual_default']);
        self::assertSame(['provider'=>'openai', 'model'=>'sql-draft', 'billing'=>'metered'], $routes['writer_sql']['default']);
        self::assertSame('blocked', $routes['writer_sql']['status']);
        self::assertSame(['Provider budget exhausted'], $routes['writer_sql']['reasons']);
        self::assertSame(['provider'=>'synthetic', 'model'=>'draft-review', 'billing'=>'subscription'], $routes['reviewer']['default']);
        self::assertSame('warning', $routes['reviewer']['status']);
        self::assertEquals(9, $routes['reviewer']['quota']['percent']);
        self::assertSame('week', $routes['reviewer']['quota']['window']);
        self::assertSame($routes['reviewer']['default'], $routes['contact_choice']['default']);
        self::assertSame('Contact selection', $routes['contact_choice']['label']);
        self::assertSame(0, $http->getRequestsCount());
        self::assertSame($before, file_get_contents(APP_TEST_ROOT.self::VAULT));
    }

    public function testRoleAssignDryRunAndRoleScopedSavePreserveGlobalDefaults(): void
    {
        require_once dirname(__DIR__).'/migrations/Version20261127140000.php';
        $db = $this->entityManager->getConnection();
        $migration = new \DoctrineMigrations\Version20261127140000($db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement());
        $this->accounts->connect('openai', self::KEY, models: ['draft-a']);
        $this->accounts->saveBudget(1000000, $this->accounts->catalogPromptRevision());
        $row = $this->accounts->connections()['openai'];
        $prompt = APP_TEST_ROOT.'/assignment-prompt.txt';
        file_put_contents($prompt, "  Use short paragraphs.\n");
        $arguments = ['--provider'=>'openai', '--model'=>'draft-a', '--role'=>'both', '--prompt-file'=>$prompt,
            '--input-rate'=>'1', '--output-rate'=>'2', '--cached-rate'=>'0.25', '--price-source'=>'Fixture pricing'];
        $before = file_get_contents(APP_TEST_ROOT.self::VAULT);

        $preview = $this->runCommand('app:ai:role:assign', $arguments + ['--dry-run'=>true, '--default'=>true]);
        self::assertSame(Command::SUCCESS, $preview->getStatusCode(), $preview->getErrorOutput());
        self::assertStringContainsString('Dry run', $preview->getDisplay());
        self::assertSame($before, file_get_contents(APP_TEST_ROOT.self::VAULT));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM ai_model_prompt_revision'));
        self::assertSame([], $db->fetchAllKeyValue('SELECT id,value FROM setting'));

        $assigned = $this->runCommand('app:ai:role:assign', $arguments);
        self::assertSame(Command::SUCCESS, $assigned->getStatusCode(), $assigned->getErrorOutput());
        self::assertStringNotContainsString('Use short paragraphs.', $assigned->getDisplay());
        $updated = self::getContainer()->get(AiModelPromptStore::class)->connections()['openai'];
        self::assertSame(['writer', 'reviewer'], $updated['modelRoles']['draft-a']);
        self::assertSame(['writer'=>'draft-a', 'reviewer'=>'draft-a'], $updated['preferred']);
        self::assertEquals(['writer'=>'Use short paragraphs.', 'reviewer'=>'Use short paragraphs.'], $updated['modelPrompts']['draft-a']);
        self::assertSame(array_replace(self::RATES, ['checked'=>gmdate('Y-m-d')]), $updated['rates']['draft-a']);
        self::assertSame($row['generation'], $updated['generation']);
        self::assertNotSame($row['assignmentRevision'], $updated['assignmentRevision']);
        self::assertSame([], $db->fetchAllKeyValue('SELECT id,value FROM setting'));

        $default = $this->runCommand('app:ai:role:assign', [
            '--provider'=>'openai', '--model'=>'draft-a', '--role'=>'both', '--default'=>true,
        ]);
        self::assertSame(Command::SUCCESS, $default->getStatusCode(), $default->getErrorOutput());
        $profile = AiConnectionStore::profileId('openai', 'draft-a');
        self::assertSame(['ai.round.reviewer'=>$profile, 'ai.round.writer'=>$profile],
            $db->fetchAllKeyValue('SELECT id,value FROM setting ORDER BY id'));
        self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM ai_model_prompt_revision'));
    }

    public function testRoleAssignValidationAndSubscriptionConfirmation(): void
    {
        $this->accounts->connect('synthetic', self::KEY, models: ['draft-a']);
        $before = file_get_contents(APP_TEST_ROOT.self::VAULT);
        $arguments = ['--provider'=>'synthetic', '--model'=>'draft-a', '--role'=>'reviewer', '--billing'=>'subscription'];
        $confirmed = $arguments + ['--confirm-subscription'=>true];
        $prompt = APP_TEST_ROOT.'/assignment-invalid-prompt.txt';
        file_put_contents($prompt, self::KEY);
        foreach ([
            $arguments,
            $arguments + ['--dry-run'=>true],
            ['--role'=>'unknown'] + $confirmed,
            ['--model'=>'unknown'] + $confirmed,
            ['--provider'=>'unknown'] + $confirmed,
            ['--billing'=>'unknown'] + $confirmed,
            ['--billing'=>'metered', '--input-rate'=>'0.0001', '--output-rate'=>'2', '--price-source'=>'Fixture'] + $confirmed,
            ['--billing'=>'metered', '--input-rate'=>'1', '--output-rate'=>'2', '--price-source'=>'Fixture', '--default'=>true] + $confirmed,
            ['--prompt-file'=>$prompt] + $confirmed,
            ['--prompt-file'=>$prompt.'.missing'] + $confirmed,
            ['--input-rate'=>'1', '--output-rate'=>'2', '--price-source'=>self::KEY, '--dry-run'=>true] + $confirmed,
        ] as $invalid) {
            $result = $this->runCommand('app:ai:role:assign', $invalid);
            self::assertSame(Command::FAILURE, $result->getStatusCode(), $result->getErrorOutput());
            self::assertSame('', $result->getDisplay());
            self::assertStringNotContainsString(self::KEY, $result->getErrorOutput());
            self::assertSame($before, file_get_contents(APP_TEST_ROOT.self::VAULT));
        }
        $db = $this->entityManager->getConnection();
        self::assertSame([], $db->fetchAllKeyValue('SELECT id,value FROM setting'));
        $default = $this->runCommand('app:ai:role:assign', $confirmed + ['--default'=>true]);
        self::assertSame(Command::SUCCESS, $default->getStatusCode(), $default->getErrorOutput());
        $row = $this->accounts->connections()['synthetic'];
        self::assertTrue($row['planModels']['draft-a']);
        self::assertSame(['reviewer'], $row['modelRoles']['draft-a']);
        self::assertSame(['ai.round.reviewer'=>AiConnectionStore::profileId('synthetic', 'draft-a')],
            $db->fetchAllKeyValue('SELECT id,value FROM setting'));
    }

    public function testWriteCommandsRedactValidationErrorsAtMaximumVerbosity(): void
    {
        $this->accounts->connect('openai', self::KEY, models: ['draft-a']);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('critical');
        $logger->expects(self::never())->method('debug');
        self::getContainer()->get('event_dispatcher')->addSubscriber(new ErrorListener($logger));
        $this->application->setAutoExit(false);
        $this->application->setCatchExceptions(false);
        $cases = [
            [
                ['app:ai:role:assign', '--provider=openai', '--model=draft-a', '--role=writer',
                    '--input-rate=1', '--output-rate=2', '--price-source='.self::KEY],
                'Remove the stored credential from the assignment fields.',
            ],
            [
                ['app:ai:budget:set', '--key=ai.budget.openai', '--usd='.self::KEY],
                'Specify an amount from 0 to 1,000 USD with up to six decimal places.',
            ],
            [
                ['app:ai:role:assign', '--'.self::KEY],
                'Check the command options shown in --help.',
            ],
            [
                ['app:ai:budget:set', '--key='.self::KEY, '--usd'],
                'Check the command options shown in --help.',
            ],
        ];
        foreach ($cases as [$arguments, $message]) {
            $output = new ConsoleOutput(decorated: false);
            $stderr = new BufferedOutput();
            $output->setErrorOutput($stderr);
            self::assertSame(1, $this->application->run(new ArgvInput(['console', ...$arguments, '-vvv']), $output));
            self::assertSame(ConsoleOutput::VERBOSITY_DEBUG, $stderr->getVerbosity());
            self::assertSame($message."\n", $stderr->fetch());
        }
    }

    public function testRoleAssignPartialPricingKeepsOmittedFieldsAndCachedRate(): void
    {
        $this->accounts->connect('openai', self::KEY, models: ['draft-a']);
        $row = $this->accounts->connections()['openai'];
        $this->accounts->assign('openai', 'draft-a', ['writer'], null, self::RATES, null, $row['generation']);
        $selection = ['--provider'=>'openai', '--model'=>'draft-a', '--role'=>'writer'];

        $partial = $this->runCommand('app:ai:role:assign', $selection + ['--output-rate'=>'3.125']);
        self::assertSame(Command::SUCCESS, $partial->getStatusCode(), $partial->getErrorOutput());
        $expected = array_replace(self::RATES, ['output'=>3125, 'checked'=>gmdate('Y-m-d')]);
        self::assertSame($expected, $this->accounts->connections()['openai']['rates']['draft-a']);

        $full = $this->runCommand('app:ai:role:assign', $selection + [
            '--input-rate'=>'1.5', '--output-rate'=>'3.125', '--price-source'=>'Updated fixture pricing',
        ]);
        self::assertSame(Command::SUCCESS, $full->getStatusCode(), $full->getErrorOutput());
        $expected = array_replace($expected, ['input'=>1500, 'source'=>'Updated fixture pricing']);
        self::assertSame($expected, $this->accounts->connections()['openai']['rates']['draft-a']);

        $cacheFallback = $this->runCommand('app:ai:role:assign', $selection + ['--cached-rate'=>'']);
        self::assertSame(Command::SUCCESS, $cacheFallback->getStatusCode(), $cacheFallback->getErrorOutput());
        self::assertSame(array_replace($expected, ['cached'=>1500]), $this->accounts->connections()['openai']['rates']['draft-a']);
    }

    public function testRoleAssignRoundBudgetEnablesFirstPaidDefault(): void
    {
        $this->accounts->connect('openai', self::KEY, models: ['draft-a']);
        $catalog = self::getContainer()->get(ReportRoundCatalog::class);
        $db = $this->entityManager->getConnection();
        $arguments = ['--provider'=>'openai', '--model'=>'draft-a', '--role'=>'writer', '--default'=>true,
            '--input-rate'=>'1', '--output-rate'=>'2', '--price-source'=>'Fixture pricing'];
        $before = file_get_contents(APP_TEST_ROOT.self::VAULT);
        self::assertSame(0, $catalog->read()['budget']);

        foreach ([
            [],
            ['--round-budget'=>'0.001'],
            ['--round-budget'=>'100000.000001'],
        ] as $budget) {
            $rejected = $this->runCommand('app:ai:role:assign', $arguments + $budget);
            self::assertSame(Command::FAILURE, $rejected->getStatusCode());
            self::assertStringContainsString('budget', $rejected->getErrorOutput());
        }
        $funded = $arguments + ['--round-budget'=>'0.125001'];
        $preview = $this->runCommand('app:ai:role:assign', $funded + ['--dry-run'=>true]);
        self::assertSame(Command::SUCCESS, $preview->getStatusCode(), $preview->getErrorOutput());
        self::assertSame($before, file_get_contents(APP_TEST_ROOT.self::VAULT));
        self::assertSame([], $db->fetchAllKeyValue('SELECT id,value FROM setting'));

        $saved = $this->runCommand('app:ai:role:assign', $funded);
        self::assertSame(Command::SUCCESS, $saved->getStatusCode(), $saved->getErrorOutput());
        self::assertSame(125001, $catalog->read()['budget']);
        self::assertSame(['ai.round.writer'=>AiConnectionStore::profileId('openai', 'draft-a')],
            $db->fetchAllKeyValue('SELECT id,value FROM setting'));
    }

    private function runCommand(string $name, array $arguments = []): CommandTester
    {
        $command = new CommandTester($this->application->find($name));
        $command->execute($arguments, ['capture_stderr_separately'=>true]);
        return $command;
    }
}
