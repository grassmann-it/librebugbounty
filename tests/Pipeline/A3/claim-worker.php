<?php

declare(strict_types=1);

use App\Pipeline\Operator\ClaimConflict;
use App\Pipeline\Operator\EpcSepaList;
use App\Pipeline\Operator\OperatorClaims;
use App\Pipeline\Operator\OperatorDirectory;
use App\Tests\Pipeline\A3\OperatorFixture;

require dirname(__DIR__, 3).'/vendor/autoload.php';

[, $path, $gate, $name] = $argv;
$db = OperatorFixture::connection($path);
$fixture = new OperatorFixture(200000);
$claims = new OperatorClaims($db, new OperatorDirectory($db), $fixture, fn () => $fixture->now);
touch($gate.'.'.$name);
$deadline = microtime(true) + 7;
while (!is_file($gate)) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('Timed out waiting for the claim race.');
    }
    usleep(10000);
}
try {
    $claims->claimBundle($name, 1, 'worker-'.$name, [OperatorFixture::candidate('case-'.$name, $name.'.fixture.test')], EpcSepaList::load());
    echo "acquired\n";
} catch (ClaimConflict $e) {
    echo $e->reasonCode, "\n";
}
