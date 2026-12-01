<?php

// Dedicated PHP built-in server only; never include this from public/index.php.
// STUDIO_BROWSER_ROOT must identify a fresh librebugbounty-studio-* directory in the configured temp directory.
require dirname(__DIR__, 2).'/vendor/autoload.php';

$root = (string) getenv('STUDIO_BROWSER_ROOT');
if (dirname($root) !== rtrim(sys_get_temp_dir(), '/') || !preg_match('~^librebugbounty-studio-[a-zA-Z0-9_-]+$~D', basename($root)) || is_link($root)) {
    throw new RuntimeException('An isolated STUDIO_BROWSER_ROOT under the configured temp directory is required.');
}
foreach ([
    'APP_ENV' => 'dev',
    'APP_DEBUG' => '0',
    'APP_SECRET' => 'isolated-studio-browser-acceptance',
    'DATABASE_URL' => 'sqlite:///'. $root.'/database.sqlite',
    'EVIDENCE_STORAGE_DIR' => $root.'/artifacts',
    'PLAYWRIGHT_WORKER_URL' => 'http://127.0.0.1:1',
    'PLAYWRIGHT_INTERACTIVE_URL' => 'http://127.0.0.1:2',
    'PLAYWRIGHT_GATEWAY_TOKEN' => 'isolated-studio-health-gateway-token-1271',
    'RETEST_DEFAULT_TIMEOUT_MS' => '10000',
] as $key => $value) {
    putenv($key.'='.$value);
    $_SERVER[$key] = $_ENV[$key] = $value;
}

// This class exists only inside the isolated acceptance server. Every release
// lookup is local and recorded so tests can prove About GET never probes GitHub.
final class StudioReleaseAcceptanceClient
{
    public static function create(): Symfony\Component\HttpClient\MockHttpClient
    {
        return new Symfony\Component\HttpClient\MockHttpClient(static function (string $method, string $url): Symfony\Component\HttpClient\Response\MockResponse {
            $root = (string) getenv('STUDIO_BROWSER_ROOT');
            file_put_contents($root.'/release-requests', json_encode(['method' => $method, 'url' => $url], JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
            $scenario = @file_get_contents($root.'/release-response') ?: 'available';
            $tag = $scenario === 'current' ? 'v'.App\AppInfo::VERSION : App\Tests\Support\ReleaseVersionFixture::newerTag();

            return new Symfony\Component\HttpClient\Response\MockResponse(json_encode([
                'tag_name' => $tag,
                'draft' => false,
                'prerelease' => false,
                'name' => '<script>window.__releaseInjected=1</script>',
                'html_url' => 'https://untrusted.example/ignored',
            ], JSON_THROW_ON_ERROR), [
                'http_code' => $scenario === 'offline' ? 503 : 200,
                'response_headers' => ['content-type: application/json'],
            ]);
        });
    }
}

$kernel = new class('dev', false) extends App\Kernel {
    public function getCacheDir(): string { return (string) getenv('STUDIO_BROWSER_ROOT').'/cache'; }
    public function getLogDir(): string { return (string) getenv('STUDIO_BROWSER_ROOT').'/logs'; }
    protected function configureContainer(Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->parameters()->set('app.health_workers', App\Tests\Support\StudioHealthFixture::workers());
        $container->services()->set(App\Tests\Support\StudioContactFixture::class);
        $container->services()->set(App\Service\ContactDiscoveryService::class)->autowire()
            ->arg('$providers', [Symfony\Component\DependencyInjection\Loader\Configurator\service(App\Tests\Support\StudioContactFixture::class)]);
        $container->services()->set(App\Service\ContactResearchQueue::class)->autowire()->public();

        $container->services()->set('studio.health_http_client', Symfony\Component\HttpClient\MockHttpClient::class)
            ->factory([App\Tests\Support\StudioHealthFixture::class, 'httpClient']);
        $container->services()->set(App\Service\BrowserHealthService::class)->autowire()
            ->arg('$httpClient', Symfony\Component\DependencyInjection\Loader\Configurator\service('studio.health_http_client'));
        $container->services()->set(App\Service\InteractiveHealthService::class)->autowire()
            ->arg('$httpClient', Symfony\Component\DependencyInjection\Loader\Configurator\service('studio.health_http_client'))
            ->arg('$workerUrl', '%env(PLAYWRIGHT_INTERACTIVE_URL)%')
            ->arg('$gatewayToken', '%env(PLAYWRIGHT_GATEWAY_TOKEN)%');
        $container->services()->set('studio.release_http_client', Symfony\Component\HttpClient\MockHttpClient::class)
            ->factory([StudioReleaseAcceptanceClient::class, 'create']);
        $container->services()->set(App\Service\ReleaseUpdateService::class)->autowire()
            ->arg('$client', Symfony\Component\DependencyInjection\Loader\Configurator\service('studio.release_http_client'));
    }
};

if (PHP_SAPI === 'cli') {
    if (($argv[1] ?? '') !== 'init' || file_exists($root)) {
        throw new RuntimeException('Use init once with a new isolated root.');
    }
    mkdir($root, 0700, true);
    $kernel->boot();
    $db = $kernel->getContainer()->get('doctrine')->getConnection('migrations');
    $migrations = Doctrine\Migrations\DependencyFactory::fromConnection(
        new Doctrine\Migrations\Configuration\Migration\ConfigurationArray([
            'migrations_paths' => ['DoctrineMigrations' => $kernel->getProjectDir().'/migrations'],
        ]),
        new Doctrine\Migrations\Configuration\Connection\ExistingConnection($db),
    );
    $migrations->getMetadataStorage()->ensureInitialized();
    $latest = $migrations->getVersionAliasResolver()->resolveVersionAlias('latest');
    $plan = $migrations->getMigrationPlanCalculator()->getPlanUntilVersion($latest);
    $migrations->getMigrator()->migrate($plan, (new Doctrine\Migrations\MigratorConfiguration())->setAllOrNothing(true));
    $db->close();
    $database = new PDO('sqlite:'.$root.'/database.sqlite');
    $database->query('SELECT 1 FROM finding LIMIT 1');
    echo 'Initialized '.$root."\n";
    exit;
}

if (!is_file($root.'/database.sqlite')) {
    throw new RuntimeException('Initialize the isolated browser database before serving requests.');
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/__studio_acceptance_contact_work') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
    $kernel->boot();
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($kernel->getContainer()->get(App\Service\ContactResearchQueue::class)->once(), JSON_THROW_ON_ERROR);
    return;
}
if (in_array($path, ['/__studio_acceptance_help_snapshot', '/__studio_acceptance_help_marker'], true)) {
    $database = new PDO('sqlite:'.$root.'/database.sqlite');
    if ($path === '/__studio_acceptance_help_marker') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['marker']) || !is_string($_POST['marker'])) { http_response_code(400); exit; }
        $statement = $database->prepare('INSERT INTO setting (id, value, updated_at) VALUES (?, ?, ?) ON CONFLICT(id) DO UPDATE SET value = excluded.value');
        $statement->execute(['intake.default_payload', $_POST['marker'], gmdate('Y-m-d H:i:s')]);
        header('Content-Type: application/json');
        echo json_encode(['isolated' => true], JSON_THROW_ON_ERROR);
        return;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') { http_response_code(405); exit; }
    $database->exec('PRAGMA query_only=ON');
    $rows = [];
    foreach ($database->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $records = $database->query('SELECT * FROM "'.str_replace('"', '""', $table).'"')->fetchAll(PDO::FETCH_ASSOC);
        // Some migrated tables have no rowid. Compare their contents in a stable order as well.
        usort($records, static fn (array $a, array $b): int => strcmp(serialize($a), serialize($b)));
        $rows[$table] = $records;
    }
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['isolated' => true, 'fingerprint' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)), 'settings' => $rows['setting'] ?? [], 'counts' => array_map('count', $rows)], JSON_THROW_ON_ERROR);
    return;
}
if (in_array($path, ['/__studio_acceptance_release', '/__studio_acceptance_release_state'], true)) {
    $cacheDirectory = $root.'/cache/release-update';
    if ($path === '/__studio_acceptance_release') {
        $scenario = $_POST['scenario'] ?? '';
        $remote = $_POST['remote'] ?? 'available';
        if ($_SERVER['REQUEST_METHOD'] !== 'POST'
            || !in_array($scenario, ['unknown', 'current', 'available', 'ahead', 'error', 'stale', 'offline-candidate'], true)
            || !in_array($remote, ['available', 'current', 'offline'], true)) {
            http_response_code(400);
            exit;
        }
        (new Symfony\Component\Filesystem\Filesystem())->remove($cacheDirectory);
        file_put_contents($root.'/release-response', $remote);
        if ($scenario !== 'unknown') {
            mkdir($cacheDirectory, 0700, true);
            $hasCandidate = $scenario !== 'error';
            $at = time() - ($scenario === 'stale' ? 2 * 86400 : 120);
            file_put_contents($cacheDirectory.'/release.json', json_encode([
                'schema' => 1,
                'latestTag' => !$hasCandidate ? null : ($scenario === 'current' ? 'v'.App\AppInfo::VERSION : ($scenario === 'ahead' ? 'v2.0.0' : App\Tests\Support\ReleaseVersionFixture::newerTag())),
                'checkedAt' => $hasCandidate ? $at : null,
                'attemptedAt' => $at,
                'failed' => in_array($scenario, ['error', 'offline-candidate'], true),
            ], JSON_THROW_ON_ERROR));
        }
    } elseif ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        exit;
    }
    $cache = $cacheDirectory.'/release.json';
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode([
        'isolated' => true,
        'availableVersion' => App\Tests\Support\ReleaseVersionFixture::newerVersion(),
        'requests' => is_file($root.'/release-requests') ? count(file($root.'/release-requests', FILE_IGNORE_NEW_LINES)) : 0,
        'cacheHash' => is_file($cache) ? hash_file('sha256', $cache) : null,
    ], JSON_THROW_ON_ERROR);
    return;
}
if (in_array($path, ['/__studio_acceptance_diagnostics', '/__studio_acceptance_diagnostics_state'], true)) {
    $kernel->boot();
    $manager = $kernel->getContainer()->get('doctrine')->getManager();
    $storage = new App\Service\LocalEvidenceStorage($root.'/artifacts');
    if ($path === '/__studio_acceptance_diagnostics') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM finding') !== 0) {
            http_response_code(400);
            exit;
        }
        $result = App\Tests\Support\StudioDiagnosticsFixture::seed($manager, $storage);
    } else {
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') { http_response_code(405); exit; }
        $rows = [];
        foreach (['finding', 'finding_assessment', 'finding_review_acknowledgement', 'finding_assessment_reset', 'screenshot_job', 'retest_run', 'evidence', 'finding_claim', 'finding_claim_revision', 'http_observation', 'setting', 'interactive_browser_lease'] as $table) {
            $rows[$table] = $manager->getConnection()->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY rowid');
        }
        foreach ($storage->listPaths() as $file) $rows['files'][$file] = hash('sha256', $storage->read($file));
        $result = ['fingerprint' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)), 'snapshot' => $rows];
    }
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['isolated' => true, 'result' => $result], JSON_THROW_ON_ERROR);
    return;
}
if ($path === '/__studio_acceptance_health') {
    $scenario = $_POST['scenario'] ?? '';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !in_array($scenario, ['unknown', 'healthy', 'partial', 'stale', 'browser-down', 'interactive-down', 'gateway-down', 'interactive-busy', 'interactive-expired'], true)) {
        http_response_code(400);
        exit;
    }
    $database = new PDO('sqlite:'.$root.'/database.sqlite');
    $database->beginTransaction();
    $database->exec("DELETE FROM setting WHERE id LIKE 'worker.heartbeat.%'");
    $database->exec("UPDATE interactive_browser_lease SET state = 'available', expires_at = NULL");
    if (in_array($scenario, ['interactive-busy', 'interactive-expired'], true)) {
        $lease = $database->prepare("UPDATE interactive_browser_lease SET state = 'active', expires_at = ?");
        $lease->execute([time() + ($scenario === 'interactive-busy' ? 1200 : -1)]);
    }
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $insert = $database->prepare('INSERT INTO setting (id, value, updated_at) VALUES (?, ?, ?)');
    foreach (['recheck' => 'recheck-', 'screenshot' => 'shot-'] as $kind => $prefix) {
        foreach (range(1, 4) as $id) {
            if ($scenario === 'unknown' || ($scenario === 'partial' && ($id === 4 || ($kind === 'recheck' && $id > 1)))) continue;
            $stale = $scenario === 'stale' || ($scenario === 'partial' && $id > 1);
            $at = $stale ? $now->modify($kind === 'recheck' ? '-11 minutes' : '-6 minutes') : $now;
            $insert->execute(['worker.heartbeat.'.$kind.'.'.$prefix.$id, $at->format(DATE_ATOM), $now->format('Y-m-d H:i:s')]);
        }
    }
    $database->commit();
    file_put_contents($root.'/health-scenario', $scenario);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['isolated' => true, 'scenario' => $scenario]);
    return;
}
if ($path === '/__studio_acceptance_counts') {
    $database = new PDO('sqlite:'.$root.'/database.sqlite');
    $counts = [];
    foreach (['finding', 'screenshot_job', 'retest_run', 'evidence'] as $table) {
        $counts[$table] = (int) $database->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
    }
    $counts['queued'] = (int) $database->query("SELECT COUNT(*) FROM screenshot_job WHERE status = 'queued'")->fetchColumn();
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['isolated' => true, 'counts' => $counts], JSON_THROW_ON_ERROR);
    return;
}

// The built-in server may serve assets only from this project's public directory.
$public = realpath(dirname(__DIR__, 2).'/public');
$file = realpath($public.'/'.$path);
if ($path !== '/' && $file !== false && str_starts_with($file, $public.'/') && is_file($file)) {
    return false;
}

$request = Symfony\Component\HttpFoundation\Request::createFromGlobals();
// Preserve this acceptance fixture's historical German copy without deployment settings.
if (!$request->cookies->has('lbb_locale')) $request->cookies->set('lbb_locale', 'de');
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
