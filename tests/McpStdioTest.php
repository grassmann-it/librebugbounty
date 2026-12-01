<?php

declare(strict_types=1);

namespace App\Tests;

use App\Doctrine\{SqliteConnection, SqliteMiddleware};
use Doctrine\DBAL\{Configuration, DriverManager};
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Process\{InputStream, Process};
use Symfony\Component\Uid\Uuid;

final class McpStdioTest extends TestCase
{
    private const MARKER = 'MCP_PRIVATE_FIXTURE_MARKER';
    private const COST_WINDOW = ['from'=>'2026-01-01T00:00:00Z', 'until'=>'2027-01-01T00:00:00Z'];
    private string $root;
    private array $env;
    private Process $server;
    private InputStream $input;
    private int $nextId = 1;

    protected function setUp(): void
    {
        $this->root = APP_TEST_ROOT.'/mcp-'.bin2hex(random_bytes(5));
        mkdir($this->root, 0700);
        $this->env = [
            'APP_ENV'=>'test', 'APP_DEBUG'=>'0', 'DATABASE_URL'=>'sqlite:///'.$this->root.'/test.sqlite',
            'EVIDENCE_STORAGE_DIR'=>$this->root.'/artifacts', 'AI_SETUP_DIR'=>$this->root.'/ai',
            'LBB_MCP_DIRECTORY'=>$this->root, 'LBB_MCP_TOKEN'=>false, 'LBB_MCP_TOKEN_FILE'=>false,
            'LBB_MCP_RUNTIME'=>'local',
        ];
        $token = bin2hex(random_bytes(32));
        $this->writePrivate('read.token', $token);
        $this->setProfile(['token_sha256'=>hash('sha256', $token)]);
        $this->migration()->mustRun();
    }

    protected function tearDown(): void
    {
        if (isset($this->server) && $this->server->isRunning()) {
            $this->input->close();
            $this->server->stop();
        }
    }

    public function testConsoleListsMcpProfileInJsonAndXml(): void
    {
        $json = new Process([PHP_BINARY, 'bin/console', 'list', '--format=json'], dirname(__DIR__), $this->env);
        $commands = json_decode($json->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR)['commands'];
        $mcp = array_column($commands, 'definition', 'name')['app:mcp:serve'];
        self::assertTrue($mcp['options']['mcp-profile']['is_value_required']);
        self::assertFalse($mcp['options']['profile']['accept_value']);

        $xml = new Process([PHP_BINARY, 'bin/console', 'list', '--format=xml'], dirname(__DIR__), $this->env);
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($xml->mustRun()->getOutput(), LIBXML_NONET));
        $xpath = new \DOMXPath($document);
        self::assertSame(1.0, $xpath->evaluate('count(/symfony/commands/command[@name="app:mcp:serve"]'
            .'/options/option[@name="--mcp-profile" and @is_value_required="1"])'));
    }

    public function testReadProfileAndProtocolStayReadOnly(): void
    {
        $db = $this->database();
        $db->exec('PRAGMA journal_mode=DELETE');
        $before = hash_file('sha256', $this->root.'/test.sqlite');
        $this->start();
        $this->input->write("{malformed\n");
        self::assertSame(-32700, $this->receive()['error']['code']);
        self::assertSame(-32002, $this->request('tools/list')['error']['code']);
        $this->initialize('2025-06-18');
        $tools = $this->request('tools/list')['result']['tools'];
        self::assertSame(['lbb_queue_status','lbb_work_list','lbb_case_get','lbb_cost_summary'], array_column($tools, 'name'));
        foreach ($tools as $tool) {
            self::assertTrue($tool['annotations']['readOnlyHint']);
        }
        foreach (['lbb_review_decide', 'lbb_contact_select', 'lbb_retry', 'lbb_draft_revise', 'lbb_cribrum_analyze',
            'lbb_gmail_create', 'lbb_gmail_send', 'lbb_prompt_activate', 'lbb_prompt_list'] as $action) {
            self::assertSame(-32602, $this->request('tools/call', ['name'=>$action])['error']['code']);
        }
        self::assertSame([], $this->tool('lbb_queue_status')['items']);
        self::assertSame([], $this->tool('lbb_work_list', ['kind'=>'error_lead'])['items']);
        self::assertSame('invalid_arguments', $this->tool('lbb_queue_status', ['limit'=>'3'])['code']);
        $this->stop();
        self::assertSame('delete', $db->query('PRAGMA journal_mode')->fetchColumn());
        self::assertSame($before, hash_file('sha256', $this->root.'/test.sqlite'));
    }

    public function testModernDiscoveryAndProfileRevocation(): void
    {
        $this->setProfile(['worker_status'=>true]);
        $this->start(direct: true);
        $meta = ['_meta'=>['io.modelcontextprotocol/protocolVersion'=>'2026-07-28']];
        $discovery = $this->request('server/discover', $meta)['result'];
        self::assertContains('2026-07-28', $discovery['supportedVersions']);
        self::assertSame('complete', $discovery['resultType']);
        $list = $this->request('tools/list', $meta)['result'];
        self::assertSame('complete', $list['resultType']);
        self::assertContains('lbb_worker_status', array_column($list['tools'], 'name'));
        self::assertSame([], $this->request('tools/call', $meta + ['name'=>'lbb_worker_status'])['result']['structuredContent']['items']);
        $this->setProfile(['worker_status'=>false]);
        self::assertSame(-32602, $this->request('tools/call', $meta + ['name'=>'lbb_worker_status'])['error']['code']);
        $this->setProfile(['revoked'=>true]);
        self::assertSame(-32000, $this->request('tools/list', $meta)['error']['code']);
        $this->stop();

        $this->setProfile(['revoked'=>false]);
        foreach (['act', 'gmail', 'prompt'] as $profile) {
            $this->start(profile: $profile);
            $this->stop(1);
        }
        $this->start(env: ['LBB_MCP_TOKEN'=>str_repeat('x', 64)]);
        $this->stop(1);
        $this->setProfile(['database'=>$this->root.'/other.sqlite']);
        $this->start();
        $this->stop(1);
    }

    public function testSqliteRestrictionSurvivesReconnectAndDisablingQueryOnly(): void
    {
        $configuration = new Configuration();
        $configuration->setMiddlewares([new SqliteMiddleware(1000, true, new NullLogger())]);
        $db = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'path'=>$this->root.'/test.sqlite',
            'wrapperClass'=>SqliteConnection::class], $configuration);
        self::assertInstanceOf(SqliteConnection::class, $db);
        $db->restrictToReadOnly();

        for ($attempt = 0; $attempt < 2; ++$attempt) {
            self::assertSame(1, $db->fetchOne('PRAGMA query_only'));
            self::assertSame(1, SqliteConnection::readTransactional($db, static fn ($db) => $db->fetchOne('SELECT 1')));
            $db->executeStatement('PRAGMA query_only=OFF');
            try {
                $db->executeStatement('CREATE TABLE mcp_write_probe (id INTEGER)');
                self::fail('The restricted connection accepted a write.');
            } catch (DriverException $error) {
                self::assertStringContainsString('readonly', $error->getMessage());
            } finally {
                $db->close();
            }
        }
    }

    public function testCaseMetadataOmitsPrivateTextAndPaginationKeepsItsSnapshot(): void
    {
        $db = $this->database();
        [$first, $run] = $this->caseFixture($db, 'review.example.test', 4, 'review_decision', time() - 60);
        [$second] = $this->caseFixture($db, 'contact.example.test', 2, 'contact_decision', time());
        $db->prepare("INSERT INTO contact_discovery (id,finding_id,provider,result,fetched_at) VALUES (?,?,'security_txt',?,?)")
            ->execute([(string) Uuid::v7(), $second, self::json(['status'=>'found',
                'source'=>'https://contact.example.test/'.self::MARKER,
                'contacts'=>[['channel'=>'email', 'value'=>self::MARKER.'@contact.example.test']],
            ]), gmdate('Y-m-d H:i:s')]);
        $round = (string) Uuid::v7();
        $writer = (string) Uuid::v7();
        $review = (string) Uuid::v7();
        $db->prepare("INSERT INTO ai_text_round (id,finding_id,basis,basis_hash,state,created_at) VALUES (?,?,'{}','fixture','done',1)")
            ->execute([$round, $first]);
        $db->prepare("INSERT INTO ai_text_job (id,round_id,kind,identity,config,state,result,created_at)
            VALUES (?,?,'writer','writer','{}','done',?,1)")
            ->execute([$writer, $round, self::json(['body'=>self::MARKER])]);
        $db->prepare("INSERT INTO ai_text_job (id,round_id,parent_id,kind,identity,config,state,result,created_at)
            VALUES (?,?,?,'review','review','{}','done',?,1)")
            ->execute([$review, $round, $writer, self::json(['verdict'=>'approved', 'feedback'=>self::MARKER])]);
        $db->prepare('UPDATE disclosure_stage_run SET details=? WHERE id=?')
            ->execute([self::json(compact('round', 'writer', 'review') + ['reviewNote'=>self::MARKER]), $run]);

        $this->start();
        $this->initialize();
        self::assertSame($first, $this->tool('lbb_work_list', ['kind'=>'review'])['items'][0]['case_id']);
        $draft = $this->tool('lbb_case_get', ['case_id'=>$first, 'view'=>'draft']);
        self::assertSame(['verdict'=>'approved'], $draft['draft']);
        self::assertSame([], $draft['allowed_actions']);
        self::assertSame('operator_decision', $draft['run']['next_action']);
        self::assertSame($first, $this->tool('lbb_case_get', ['case_id'=>$first])['analysis']['case_id']);
        $contact = $this->tool('lbb_case_get', ['case_id'=>$second, 'view'=>'contact']);
        self::assertArrayHasKey('candidates', $contact, $contact['code'] ?? $contact['availability'] ?? '');
        self::assertSame('[address masked]', $contact['candidates'][0]['target']);
        self::assertSame('unknown', $contact['candidates'][0]['mx_status']);

        $page = $this->tool('lbb_queue_status', ['limit'=>1]);
        self::assertCount(1, $page['items']);
        self::assertSame($second, $page['items'][0]['case_id']);
        self::assertNotNull($page['next_cursor']);
        $db->prepare("UPDATE disclosure_stage_run SET reason='held' WHERE finding_id=?")->execute([$first]);
        $cursor = $page['next_cursor'];
        $page = $this->tool('lbb_queue_status', ['cursor'=>$cursor, 'limit'=>1]);
        self::assertSame($first, $page['items'][0]['case_id']);
        self::assertSame('review_decision', $page['items'][0]['reason']);
        self::assertNull($page['next_cursor']);
        self::assertSame('cursor_expired', $this->tool('lbb_queue_status', ['cursor'=>$cursor, 'limit'=>2])['code']);
        $this->stop();
        self::assertStringNotContainsString(self::MARKER, file_get_contents($this->root.'/audit.sqlite'));
    }

    public function testCostAttributionKeepsSubscriptionUsageOutsideMeteredSpend(): void
    {
        $db = $this->database();
        $session = (string) Uuid::v7();
        $db->prepare("INSERT INTO mcp_budget (budget_id,receipt,client,session,ceiling)
            VALUES ('own','own-receipt','read',?,100),('other','other-receipt','another',?,100)")->execute([$session, $session]);
        $date = strtotime('2026-06-01T00:00:00Z');
        $db->prepare("INSERT INTO disclosure_spend (id,budget_id,provider,reserved,charged,mcp_booked_at)
            VALUES ('own-charge','own','other',9,7,?),('reserve','own','other',5,NULL,?),('other-charge','other','other',22,20,?)")
            ->execute([$date, $date, $date]);
        $db->prepare("INSERT INTO ai_text_attempt (id,job_id,attempt_no,pool,state,started,expires,finished,reserved,
            provider_cost,comparison_cost,tariff,simulated) VALUES ('plan','legacy-job',1,'nanogpt','done',?, ?, ?, 200,150,150,?,0)")
            ->execute([$date, $date + 1, $date, self::json(['billing'=>'subscription'])]);

        $this->start();
        $this->initialize();
        self::assertSame('cost_scope_required', $this->tool('lbb_cost_summary', self::COST_WINDOW)['code']);
        $own = $this->tool('lbb_cost_summary', self::COST_WINDOW + ['group_by'=>'client']);
        self::assertSame(['read'], array_keys($own['groups']));
        self::assertSame(7, $own['charged_microusd']);
        self::assertSame(5, $own['reserved_open_microusd']);
        $own = $this->tool('lbb_cost_summary', self::COST_WINDOW + ['group_by'=>'session']);
        self::assertSame([$session], array_keys($own['groups']));
        $this->setProfile(['workspace_costs'=>true]);
        $workspace = $this->tool('lbb_cost_summary', self::COST_WINDOW);
        self::assertSame(27, $workspace['charged_microusd']);
        self::assertSame(5, $workspace['reserved_open_microusd']);
        self::assertSame(0, $workspace['groups']['nanogpt']['charged_microusd']);
        $this->stop();
    }

    public function testMcpMigrationUpgradeAndRollbackGuard(): void
    {
        $this->migration('20261130010000')->mustRun();
        $db = $this->database();
        $db->exec("INSERT INTO disclosure_spend (id,provider,reserved,charged) VALUES ('old-spend','other',6,5)");
        $this->migration('20261130010100')->mustRun();
        $db->exec("INSERT INTO mcp_budget (budget_id,receipt,client,session,ceiling) VALUES ('budget','receipt','read','session',100)");
        $this->migration()->mustRun();
        self::assertSame([2000000, 10000000, null], $db->query(
            'SELECT session_limit_microusd,client_daily_limit_microusd,authorization FROM mcp_budget')->fetch(\PDO::FETCH_NUM));
        self::assertSame([6, 5, null, 0], $db->query(
            'SELECT reserved,charged,mcp_booked_at,prompt_probe FROM disclosure_spend')->fetch(\PDO::FETCH_NUM));
        $db->exec('UPDATE mcp_budget SET session_limit_microusd=7,client_daily_limit_microusd=11');
        $rollback = $this->migration('20261130010100');
        self::assertNotSame(0, $rollback->run());
        self::assertStringContainsString('Keep existing MCP session and daily cost limits.', $rollback->getOutput().$rollback->getErrorOutput());
        $this->migration()->mustRun();
        self::assertSame([7, 11], $db->query(
            'SELECT session_limit_microusd,client_daily_limit_microusd FROM mcp_budget')->fetch(\PDO::FETCH_NUM));
    }

    public function testMcpMigrationRollbackKeepsSpendMetadata(): void
    {
        $this->migration('20261130010100')->mustRun();
        $db = $this->database();
        $db->exec("INSERT INTO disclosure_spend (id,provider,reserved,charged) VALUES ('spend','other',6,5)");
        $setMetadata = $db->prepare('UPDATE disclosure_spend SET mcp_booked_at=?, prompt_probe=?');

        foreach ([[0, 0], [null, 1]] as [$bookedAt, $probe]) {
            $setMetadata->execute([$bookedAt, $probe]);
            $rollback = $this->migration('20261130010000');
            self::assertNotSame(0, $rollback->run());
            self::assertStringContainsString('Keep existing MCP cost and prompt history.', $rollback->getOutput().$rollback->getErrorOutput());
            self::assertSame([$bookedAt, $probe], $db->query(
                'SELECT mcp_booked_at,prompt_probe FROM disclosure_spend')->fetch(\PDO::FETCH_NUM));
        }

        $setMetadata->execute([null, 0]);
        $this->migration('20261130010000')->mustRun();
        self::assertSame([6, 5], $db->query('SELECT reserved,charged FROM disclosure_spend')->fetch(\PDO::FETCH_NUM));
    }

    private function caseFixture(\PDO $db, string $host, int $stage, string $reason, int $time): array
    {
        $finding = (string) Uuid::v7();
        $domain = (string) Uuid::v7();
        $run = (string) Uuid::v7();
        $date = gmdate('Y-m-d H:i:s', $time);
        $db->prepare('INSERT INTO domain (id,hostname,authorized,created_at,updated_at) VALUES (?,?,0,?,?)')
            ->execute([$domain, $host, $date, $date]);
        $db->prepare("INSERT INTO finding (id,domain_id,title,type,severity,status,url,method,created_at,updated_at)
            VALUES (?,?,?,'unclassified','info','new',?,'GET',?,?)")
            ->execute([$finding, $domain, self::MARKER, 'https://'.$host.'/?ref='.self::MARKER, $date, $date]);
        $db->prepare("INSERT INTO disclosure_stage_run (id,finding_id,basis,stage,target,state,reason,details,history,updated_at)
            VALUES (?,?,'fixture',?,4,'waiting',?,'{}','[]',?)")->execute([$run, $finding, $stage, $reason, $time]);
        return [$finding, $run];
    }

    private function migration(?string $version = null): Process
    {
        $args = $version === null ? [] : ['DoctrineMigrations\\Version'.$version];
        return new Process([PHP_BINARY, 'bin/console', 'doctrine:migrations:migrate', '-n', ...$args], dirname(__DIR__), $this->env);
    }

    private function database(): \PDO
    {
        return new \PDO('sqlite:'.$this->root.'/test.sqlite');
    }

    private function setProfile(array $changes): void
    {
        $path = $this->root.'/read.json';
        $current = is_file($path) ? json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR) : [];
        $this->writePrivate('read.new', self::json($changes + $current + [
            'profile'=>'read', 'database'=>$this->root.'/test.sqlite', 'expires_at'=>time() + 600,
        ]));
        rename($this->root.'/read.new', $path);
    }

    private function writePrivate(string $file, string $bytes): void
    {
        $previous = umask(0077);
        try {
            file_put_contents($this->root.'/'.$file, $bytes);
        } finally {
            umask($previous);
        }
    }

    private function start(bool $direct = false, string $profile = 'read', array $env = []): void
    {
        $command = $direct ? [PHP_BINARY, 'bin/console', 'app:mcp:serve', '--no-interaction'] : ['bin/lbb-mcp'];
        $this->input = new InputStream();
        $this->server = new Process([...$command, '--mcp-profile='.$profile, '--client=read'],
            dirname(__DIR__), $env + $this->env, $this->input, 10);
        $this->server->start();
    }

    private function stop(int $exit = 0): void
    {
        $this->input->close();
        self::assertSame($exit, $this->server->wait(), $this->server->getErrorOutput());
        self::assertSame('', $this->server->getIncrementalOutput());
        self::assertSame($exit === 0 ? '' : "LBB MCP: local service unavailable.\n", $this->server->getErrorOutput());
        self::assertStringNotContainsString(self::MARKER, $this->server->getOutput());
    }

    private function initialize(string $version = '2025-11-25'): void
    {
        $result = $this->request('initialize', ['protocolVersion'=>$version,
            'capabilities'=>(object)[], 'clientInfo'=>['name'=>'fixture', 'version'=>'1']]);
        self::assertSame($version, $result['result']['protocolVersion']);
        $this->input->write("{\"jsonrpc\":\"2.0\",\"method\":\"notifications/initialized\"}\n");
    }

    private function request(string $method, array $params = []): array
    {
        $id = $this->nextId++;
        $this->input->write(self::json(['jsonrpc'=>'2.0', 'id'=>$id, 'method'=>$method, 'params'=>(object)$params])."\n");
        $response = $this->receive();
        self::assertSame($id, $response['id']);
        return $response;
    }

    private function tool(string $name, array $args = []): array
    {
        $response = $this->request('tools/call', ['name'=>$name, 'arguments'=>(object)$args]);
        self::assertArrayHasKey('result', $response);
        $result = $response['result'];
        self::assertSame($result['structuredContent'], json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR));
        return $result['structuredContent'];
    }

    private function receive(): array
    {
        $frame = '';
        $received = $this->server->waitUntil(static function (string $type, string $chunk) use (&$frame): bool {
            if ($type === Process::OUT) $frame .= $chunk;
            return str_contains($frame, "\n");
        });
        self::assertTrue($received, $this->server->getErrorOutput());
        $this->server->getIncrementalOutput();
        return json_decode($frame, true, flags: JSON_THROW_ON_ERROR);
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR);
    }
}
