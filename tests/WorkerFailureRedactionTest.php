<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\WorkerFailure;
use PHPUnit\Framework\TestCase;

final class WorkerFailureRedactionTest extends TestCase
{
    public function testWholeCookieHeadersAreRedacted(): void
    {
        foreach (["Cookie: theme=dark; sessionid=fixture-value\nnext", "Set-Cookie: a=1; sid=fixture-value; Path=/"] as $body) {
            $redacted = WorkerFailure::redact($body, null);
            self::assertStringNotContainsString('fixture-value', $redacted);
            self::assertStringNotContainsString('theme=dark', $redacted);
        }
    }
}
