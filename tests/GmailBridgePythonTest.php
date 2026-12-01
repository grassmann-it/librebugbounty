<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class GmailBridgePythonTest extends TestCase
{
    public function testHostProtocolWithOfflineGmailFixtures(): void
    {
        $process = new Process(['python3', 'tests/gmail_draft_bridge_test.py'], dirname(__DIR__), ['PYTHONDONTWRITEBYTECODE' => '1']);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
    }
}
