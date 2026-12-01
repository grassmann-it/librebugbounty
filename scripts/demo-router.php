<?php

declare(strict_types=1);

use App\Demo\DemoDatabase;
use App\Kernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__).'/vendor/autoload.php';

try {
    $database = DemoDatabase::path((string) getenv('LBB_DEMO_DATABASE'));
    // Keep the DB and its artifact directory on the same generation throughout a request.
    $directoryLock = fopen(dirname($database), 'r');
    if ($directoryLock === false || !flock($directoryLock, LOCK_SH)) {
        throw new RuntimeException('Could not read-lock the demo database directory.');
    }
    $marker = DemoDatabase::readMarker($database);
    $artifacts = DemoDatabase::artifacts($database, $marker['artifacts']);
    if (!is_dir($artifacts) || is_link($artifacts)) {
        throw new RuntimeException('The demo artifact directory is missing or invalid.');
    }
} catch (InvalidArgumentException|RuntimeException $error) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $error->getMessage()."\n");
        exit(1);
    }
    http_response_code(503);
    return;
}
if (PHP_SAPI === 'cli') {
    exit;
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/__demo/fixtures') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    header('X-LibreBugBounty-Demo: synthetic');
    echo json_encode(array_intersect_key($marker, array_flip(['reviewId', 'detailId', 'findingCount'])), JSON_THROW_ON_ERROR);
    return;
}

$root = dirname(__DIR__);
$public = $root.'/public';
$file = realpath($public.rawurldecode((string) $path));
if ($file !== false && str_starts_with($file, $public.'/') && is_file($file) && !str_ends_with($file, '.php')) {
    return false;
}

$runtime = $root.'/var/demo-runtime/'.$marker['artifacts'];
(new Symfony\Component\Filesystem\Filesystem())->mkdir($runtime.'/sessions', 0700);
ini_set('session.save_path', $runtime.'/sessions');
$databaseUrl = 'sqlite:///'.implode('/', array_map('rawurlencode', explode('/', $database)));
foreach ([
    'APP_SECRET' => 'local-synthetic-demo',
    'DATABASE_URL' => str_replace('%', '%%', $databaseUrl),
    // The demo marker check rejects databases with SQLite journal sidecars.
    'SQLITE_WAL_ENABLED' => '0',
    'EVIDENCE_STORAGE_DIR' => str_replace('%', '%%', $artifacts),
    'AI_SETUP_DIR' => $runtime.'/ai-setup',
    'PLAYWRIGHT_WORKER_URL' => 'http://127.0.0.1:1',
    'RETEST_DEFAULT_TIMEOUT_MS' => '1000',
] as $key => $value) {
    $_SERVER[$key] = $_ENV[$key] = $value;
}

$environment = getenv('LBB_DEMO_ENV') === 'dev' ? 'dev' : 'demo';
$kernel = new class($environment, false, $runtime) extends Kernel {
    public function __construct(string $environment, bool $debug, private readonly string $runtime)
    {
        parent::__construct($environment, $debug);
    }

    public function getCacheDir(): string { return $this->runtime.'/cache/'.$this->environment; }
    public function getLogDir(): string { return $this->runtime.'/log'; }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        if ($this->environment === 'dev') {
            // Keep synthetic traffic offline when exposing the dev-only catalog.
            $container->import($this->getProjectDir().'/config/services_demo.yaml');
        }
    }
};
$request = Request::createFromGlobals();
$response = $kernel->handle($request);
$response->headers->set('X-LibreBugBounty-Demo', 'synthetic');
$response->send();
$kernel->terminate($request, $response);
