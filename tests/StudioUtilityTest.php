<?php

namespace App\Tests;

use App\AppInfo;
use App\Service\BrowserHealthService;
use App\Service\InteractiveHealthService;
use App\Service\UiTranslator;
use App\Service\WorkerHeartbeatService;
use App\Service\WorkerHealthRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class StudioUtilityTest extends DatabaseTestCase
{
    private Session $session;

    protected function usesGermanCopy(): bool
    {
        return false;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->recordMigrationsApplied();
        $this->session = new Session(new MockArraySessionStorage());
    }

    public function testSettingsAndAboutNeverProbeHealthOnGetOrPostIncludingValidationErrors(): void
    {
        $client = $this->mockBrowsers();
        // Any attempted queue snapshot must also fail, even if browser checks
        // were accidentally removed from that snapshot in the future.
        $this->entityManager->getConnection()->executeStatement('DROP TABLE screenshot_job');

        foreach (['/settings', '/legacy/settings', '/about', '/about?fragment=1'] as $path) {
            self::assertSame(Response::HTTP_OK, $this->request($path)->getStatusCode(), $path);
        }
        $token = $this->xpath($this->request('/settings')->getContent())
            ->evaluate('string(//form[@action="/settings"]/input[@name="_token"]/@value)');
        foreach ([
            [[], Response::HTTP_BAD_REQUEST],
            [['default_payload' => '', 'review_timeout_ms' => '999'], Response::HTTP_UNPROCESSABLE_ENTITY],
            [['default_payload' => 'SAVED', 'review_timeout_ms' => '45000'], Response::HTTP_FOUND],
        ] as [$parameters, $status]) {
            self::assertSame($status, $this->request('/settings', 'POST', $parameters + ['_token' => $token])->getStatusCode());
        }
        self::assertSame(0, $client->getRequestsCount());
        $settings = $this->request('/settings')->getContent();
        $settingsLinks = $this->xpath($settings);
        // UI8 (N4): settings only link to Models & routes from their section list.
        self::assertSame(1, $settingsLinks->query('//main//nav//a[@href="/ai/models"]')->length);
        self::assertStringContainsString('settings-cribrum-title', $settings);
        self::assertStringContainsString('data-cribrum-pack="core"', $settings);
        self::assertStringContainsString('app:cribrum:reclassify', $settings);
    }

    public static function utilityLocales(): iterable
    {
        foreach (['de', 'en'] as $locale) {
            foreach (['about', 'status'] as $utility) {
                yield $utility.' '.$locale => [$utility, $locale];
            }
        }
    }

    #[DataProvider('utilityLocales')]
    public function testDirectPagesHaveShellWhileFragmentsOnlyContainUtilityContent(string $utility, string $locale): void
    {
        self::getContainer()->set(UiTranslator::class, new UiTranslator($locale));
        $client = $this->mockBrowsers();
        $before = $this->databaseRows();
        $direct = $this->request('/'.$utility);
        $fragment = $this->request('/'.$utility.'?fragment=1');
        foreach ([$direct, $fragment] as $response) {
            self::assertSame(Response::HTTP_OK, $response->getStatusCode());
            self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            self::assertStringContainsString('text/html', $response->headers->get('Content-Type'));
            $xpath = $this->xpath($response->getContent());
            self::assertSame(1, $xpath->query('//*[@data-utility-content="'.$utility.'" and @data-utility-title]')->length);
            self::assertNotSame('', $xpath->evaluate('string(//*[@data-utility-content]/@data-utility-title)'));
            self::assertSame(0, $xpath->query('//*[@data-restrictions] | //form[@action="/settings"]')->length);
        }
        $directXpath = $this->xpath($direct->getContent());
        self::assertSame($locale, $directXpath->evaluate('string(/html/@lang)'));
        self::assertSame(1, $directXpath->query('//body[@data-studio-settings]')->length);
        self::assertSame(1, $directXpath->query('//nav[contains(@class,"studio-workspace-nav")]')->length);
        self::assertSame(1, $directXpath->query('//link[starts-with(@href, "/css/studio-settings.css?v=")]')->length);
        self::assertSame(
            $directXpath->evaluate('string(//*[@data-utility-content]/@data-utility-title)'),
            $directXpath->evaluate('string(//main//h1)'),
        );

        $html = $fragment->getContent();
        self::assertStringStartsWith('<section ', trim($html));
        foreach (['<!doctype', '<html', '<head>', '<body', '<main', '<script', '<link', 'studio-workspace-nav', 'studio-shell', 'data-language-switcher'] as $shellMarkup) {
            self::assertStringNotContainsString($shellMarkup, $html);
        }
        $xpath = $this->xpath($html);
        self::assertSame(1, $xpath->query('/html/body/*')->length, 'Fragment has exactly one root element.');
        if ($utility === 'about') {
            self::assertStringContainsString(AppInfo::NAME, $xpath->evaluate('string(//*[@data-utility-title]/@data-utility-title)'));
            self::assertStringContainsString(AppInfo::VERSION, $html);
            self::assertSame(0, $xpath->query('//*[@data-utility-warning or @data-health-kind]')->length);
            self::assertSame(0, $client->getRequestsCount());
        } else {
            self::assertSame(3, $xpath->query('//*[@data-health-kind]')->length);
            self::assertStringContainsString('data-cribrum-status', $response->getContent());
            self::assertStringContainsString('2026.11.27', $response->getContent());
            self::assertSame(2, $xpath->query('//*[@data-health-interactive-service]')->length);
            self::assertSame('/status', $xpath->evaluate('string(//a[contains(@class,"studio-health-refresh")]/@href)'));
            self::assertSame(0, $xpath->query('//*[@data-health-kind]//details')->length);
            self::assertSame(8, $xpath->query('//*[@data-health-worker and not(ancestor::details)]')->length);
            self::assertSame(4, $xpath->query('//meter[@data-health-meter and @aria-label]')->length);
            self::assertSame(2, $xpath->query('//*[@data-health-errors="technical" or @data-health-errors="screenshot"][not(ancestor::details)]')->length);
            $registry = self::getContainer()->get(WorkerHealthRegistry::class);
            self::assertSame(2 * (count($registry->browserUrls()) + 2), $client->getRequestsCount());
        }
        self::assertSame($before, $this->databaseRows(), 'Both utility responses are read-only.');
    }

    public static function healthStates(): iterable
    {
        yield 'healthy' => ['ok', 4, 'now', true, 'false'];
        yield 'no signals' => ['unknown', 0, 'now', true, 'true'];
        yield 'expired signals' => ['stale', 4, '-11 minutes', true, 'true'];
        yield 'one fresh lane' => ['degraded', 1, 'now', true, 'true'];
        yield 'browser unavailable despite fresh workers' => ['degraded', 4, 'now', false, 'true'];
    }

    public function testStatusShowsWorkerStartCodeAndPendingMigrationsWithoutWrites(): void
    {
        $container = self::getContainer();
        $container->set(WorkerHealthRegistry::class, new WorkerHealthRegistry([
            'recheck' => ['recheck-1' => 'http://recheck.invalid'],
            'screenshot' => ['shot-1' => 'http://screenshot.invalid'],
            'report' => ['ai-report-worker' => null],
            'update' => ['update-worker' => null],
        ]));
        $this->mockBrowsers();
        $db = $this->entityManager->getConnection();
        $pending = $db->fetchOne('SELECT version FROM doctrine_migration_versions ORDER BY version DESC LIMIT 1');
        $db->delete('doctrine_migration_versions', ['version' => $pending]);
        $heartbeats = $container->get(WorkerHeartbeatService::class);
        $generation = $container->get(\App\Service\CodeGeneration::class)->current();
        $now = new \DateTimeImmutable();
        $start = new \DateTimeImmutable('2026-11-26T11:15:00+01:00');
        $heartbeats->signal(WorkerHeartbeatService::REPORT, 'ai-report-worker', $now, $start, $generation);
        $heartbeats->signal(WorkerHeartbeatService::SCREENSHOT, 'shot-1', $now, $start, str_repeat('a', 64));
        $before = $this->databaseRows();

        $response = $this->request('/status?fragment=1');
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $xpath = $this->xpath($response->getContent());
        foreach (['ai-report-worker' => 'current', 'shot-1' => 'outdated', 'update-worker' => 'unknown', 'recheck-1' => 'unknown'] as $id => $state) {
            self::assertSame($state, $xpath->evaluate('string(//*[@data-health-worker="'.$id.'"]//*[@data-worker-code-state]/@data-worker-code-state)'));
        }
        self::assertSame('1', $xpath->evaluate('string(//*[@data-pending-migrations]/@data-pending-migrations)'));
        self::assertStringContainsString('Running since 26/11/2026 · 11:15:00 CET', $response->getContent());
        self::assertStringContainsString('Pending migrations: 1. Workers wait until “php bin/console app:db:init” (in DDEV: “ddev restart”) succeeds, then resume on their own.', $response->getContent());
        self::assertSame($before, $this->databaseRows());
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions WHERE version = ?', [$pending]));
    }

    public function testStatusShowsTheLastGmailChecksAndBridgeVersionWithoutPolling(): void
    {
        $this->mockBrowsers();
        $container = self::getContainer();
        $db = $this->entityManager->getConnection();
        $account = 'fixture@example.invalid';
        $gateway = $this->createMock(\App\Service\GmailDraftGatewayInterface::class);
        $gateway->expects(self::never())->method('configured');
        $gateway->expects(self::never())->method('sync');
        $gateway->expects(self::never())->method('track');
        $sync = new \App\Service\GmailReceiptSync($db, $gateway, $container->get(\App\Service\SettingsService::class),
            $container->get(\App\Service\DisclosureRecordService::class), $account);
        $container->set(\App\Service\GmailReceiptSync::class, $sync);
        $time = (new \DateTimeImmutable('2026-11-26T11:15:00+01:00'))->getTimestamp();
        \App\Service\GmailReceiptSync::noteDraftCheck($db, $account, $time, 'missing', 'deleted', ['bridge_version'=>'1.1.0']);
        $db->insert('setting', ['id'=>'gmail.sync.receipts.'.hash('sha256', $account), 'updated_at'=>'2026-11-26 11:15:00',
            'value'=>json_encode(['at'=>$time, 'version'=>'1.1.0', 'counts'=>['checked'=>4, 'sent'=>2, 'deleted'=>0, 'errors'=>1]], JSON_THROW_ON_ERROR)]);

        $response = $this->request('/status?fragment=1');
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $card = $this->xpath('<meta charset="UTF-8">'.$response->getContent())->evaluate('normalize-space(//*[@data-gmail-sync])');
        self::assertStringContainsString('Bridge version 1.1.0', $card);
        self::assertStringContainsString('26/11/2026 · 11:15:00 CET', $card);
        self::assertStringContainsString('Checked 1 · Sent 0 · Deleted 1 · Errors 0', $card);
        self::assertStringContainsString('Checked 4 · Sent 2 · Deleted 0 · Errors 1', $card);
    }

    #[DataProvider('healthStates')]
    public function testStatusWarningUsesActualHealthGroupStates(string $state, int $workers, string $time, bool $browsersReachable, string $warning): void
    {
        $this->mockBrowsers($browsersReachable);
        $heartbeats = self::getContainer()->get(WorkerHeartbeatService::class);
        $registry = self::getContainer()->get(WorkerHealthRegistry::class);
        foreach ([WorkerHeartbeatService::RECHECK, WorkerHeartbeatService::SCREENSHOT] as $kind) {
            foreach (array_slice(array_keys($registry->forKind($kind)), 0, $workers) as $id) {
                $heartbeats->touch($kind, new \DateTimeImmutable($time), $id);
            }
        }
        $before = $this->databaseRows();
        foreach (['/status', '/status?fragment=1'] as $path) {
            $response = $this->request($path);
            self::assertSame(Response::HTTP_OK, $response->getStatusCode());
            $xpath = $this->xpath($response->getContent());
            self::assertSame($warning, $xpath->evaluate('string(//*[@data-utility-content]/@data-utility-warning)'));
            self::assertSame(2, $xpath->query('//*[@data-health-kind!="interactive" and @data-health-state="'.$state.'"]')->length);
            self::assertSame($warning, $xpath->evaluate('string(//*[@data-service-warning]/@data-service-warning)'));
            $active = $time === 'now' ? $workers : 0;
            self::assertSame(2, $xpath->query('//meter[@data-health-meter="workers" and @value="'.$active.'" and @max="4"]')->length);
            foreach (['recheck' => 1, 'screenshot' => 4] as $kind => $expected) {
                self::assertSame((string) $expected, $xpath->evaluate('string(//*[@data-health-kind="'.$kind.'"]//meter[@data-health-meter="browsers"]/@max)'));
                self::assertSame((string) ($browsersReachable ? $expected : 0), $xpath->evaluate('string(//*[@data-health-kind="'.$kind.'"]//meter[@data-health-meter="browsers"]/@value)'));
            }
        }
        self::assertSame($before, $this->databaseRows());
    }

    public static function interactiveStates(): iterable
    {
        yield 'worker down' => [false, true, 'available', 'available', 'true'];
        yield 'gateway down' => [true, false, 'available', 'available', 'true'];
        yield 'free' => [true, true, 'available', 'available', 'false'];
        yield 'busy' => [true, true, 'active', 'busy', 'false'];
        yield 'expired' => [true, true, 'active', 'expired', 'false'];
    }

    #[DataProvider('interactiveStates')]
    public function testInteractiveServiceFailuresAffectOverallWarningWhileLeaseAvailabilityStaysSeparate(bool $worker, bool $gateway, string $leaseState, string $availability, string $warning): void
    {
        $this->mockBrowsers(true, false);
        $registry = self::getContainer()->get(WorkerHealthRegistry::class);
        $heartbeats = self::getContainer()->get(WorkerHeartbeatService::class);
        foreach ([WorkerHeartbeatService::RECHECK, WorkerHeartbeatService::SCREENSHOT] as $kind) {
            foreach (array_keys($registry->forKind($kind)) as $id) {
                $heartbeats->touch($kind, new \DateTimeImmutable(), $id);
            }
        }
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('DROP TABLE IF EXISTS interactive_browser_lease');
        require_once dirname(__DIR__).'/migrations/Version20261017000000.php';
        $migration = new \DoctrineMigrations\Version20261017000000($connection, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $sql) {
            $connection->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
        }
        $connection->executeStatement('UPDATE interactive_browser_lease SET state = ?, expires_at = ?, finding_id = ?, owner_hash = ?, channel_id = ?', [$leaseState, $availability === 'expired' ? time() - 1 : time() + 1200, 'private-finding', 'private-owner', 'private-channel']);
        $client = new MockHttpClient(static fn (string $method, string $url) => new MockResponse(str_ends_with($url, '/health') ? ($worker ? '{"ok":true}' : '{"ok":false}') : ($gateway ? '{"activeGeneration":1,"sockets":[]}' : '{"error":"unavailable"}')));
        self::getContainer()->set(InteractiveHealthService::class, new InteractiveHealthService($connection, $client, 'http://interactive:3000', 'private-token'));
        $before = $this->databaseRows();
        $leaseBefore = $connection->fetchAllAssociative('SELECT * FROM interactive_browser_lease');
        try {
            foreach (['/status', '/status?fragment=1'] as $path) {
                $response = $this->request($path);
                self::assertSame(200, $response->getStatusCode());
                $html = $response->getContent();
                $xpath = $this->xpath($html);
                self::assertSame($warning, $xpath->evaluate('string(//*[@data-service-warning]/@data-service-warning)'));
                self::assertSame($availability, $xpath->evaluate('string(//*[@data-health-interactive-availability]/@data-health-interactive-availability)'));
                self::assertSame($worker && $gateway ? 'ok' : 'degraded', $xpath->evaluate('string(//*[@data-health-kind="interactive"]/@data-health-state)'));
                self::assertSame(2, $xpath->query('//*[@data-health-kind!="interactive" and @data-health-state="ok"]')->length);
                foreach (['private-finding', 'private-owner', 'private-channel', 'private-token'] as $secret) {
                    self::assertStringNotContainsString($secret, $html);
                }
            }
            self::assertSame(4, $client->getRequestsCount(), 'Each explicit status render performs exactly two read-only interactive checks.');
            self::assertSame($before, $this->databaseRows());
            self::assertSame($leaseBefore, $connection->fetchAllAssociative('SELECT * FROM interactive_browser_lease'));
        } finally {
            $connection->executeStatement('DROP TABLE interactive_browser_lease');
        }
    }

    private function mockBrowsers(bool $reachable = true, bool $interactive = true): MockHttpClient
    {
        $client = new MockHttpClient(static fn (string $method, string $url) => new MockResponse(str_ends_with($url, '/vnc-control/state') ? '{"activeGeneration":null,"sockets":[]}' : ($reachable ? '{"ok":true}' : '{"ok":false}')));
        self::getContainer()->set(BrowserHealthService::class, new BrowserHealthService($client, self::getContainer()->get(WorkerHealthRegistry::class)));
        if ($interactive) {
            self::getContainer()->set(InteractiveHealthService::class, new InteractiveHealthService($this->entityManager->getConnection(), $client, 'http://interactive:3000', 'isolated-health-token'));
        }

        return $client;
    }

    private function request(string $path, string $method = 'GET', array $parameters = []): Response
    {
        $request = Request::create($path, $method, $parameters);
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);

        return $response;
    }

    private function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        @$document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new \DOMXPath($document);
    }

    private function databaseRows(): array
    {
        $connection = $this->entityManager->getConnection();
        $rows = [];
        foreach (['setting', 'finding', 'screenshot_job'] as $table) {
            $rows[$table] = $connection->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY id');
        }

        return $rows;
    }
}
