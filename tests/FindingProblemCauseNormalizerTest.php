<?php

namespace App\Tests;

use App\Service\FindingProblemCauseNormalizer;
use App\Value\FindingProblemCause as Cause;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FindingProblemCauseNormalizerTest extends TestCase
{
    #[DataProvider('causes')]
    public function testNormalizesRetainedErrorMessages(?string $message, ?int $status, Cause $expected): void
    {
        self::assertSame($expected, (new FindingProblemCauseNormalizer())->normalize($message, $status));
    }

    public function testSafeMessageKeepsTheCauseWithoutRetainingTheOriginalText(): void
    {
        $normalizer = new FindingProblemCauseNormalizer();
        $message = $normalizer->safeMessage('net::ERR_SSL_PROTOCOL_ERROR at https://target.invalid/?token=demo', 'fallback');
        self::assertSame('tls', $message);
        self::assertSame(Cause::TLS, $normalizer->normalize($message));
        self::assertSame('fallback', $normalizer->safeMessage('SQL error in /fixture/internal.db', 'fallback'));
    }

    public static function causes(): iterable
    {
        yield 'Playwright timeout' => ["page.goto: Timeout 45000ms exceeded.\nCall log:\n  - navigating to https://target.invalid", null, Cause::TIMEOUT];
        yield 'connection timeout' => ['net::ERR_CONNECTION_TIMED_OUT', null, Cause::TIMEOUT];
        yield 'DNS' => ['page.goto: net::ERR_NAME_NOT_RESOLVED at https://target.invalid', null, Cause::CONNECTION];
        yield 'connection refused' => ['Failed to connect to target.invalid: Connection refused', null, Cause::CONNECTION];
        yield 'TLS protocol' => ['page.goto: net::ERR_SSL_PROTOCOL_ERROR', null, Cause::TLS];
        yield 'certificate' => ['net::ERR_CERT_DATE_INVALID', null, Cause::TLS];
        yield 'HTTP status in retained text' => ['Request failed with HTTP status 403', null, Cause::HTTP_STATUS];
        yield 'structured HTTP status' => [null, 503, Cause::HTTP_STATUS];
        yield 'explicit cause beats recorded HTTP response' => ['page.screenshot: Timeout 10000ms exceeded.', 503, Cause::TIMEOUT];
        yield 'browser closure' => ["browserType.launch: Target page, context or browser has been closed\nBrowser logs:\nconnection refused", null, Cause::BROWSER_CRASH];
        yield 'page crash' => ['page.goto: Page crashed', null, Cause::BROWSER_CRASH];
        yield 'capture without output' => ['Screenshot capture completed without an image.', null, Cause::EMPTY_SCREENSHOT];
        yield 'black frame' => ['Screenshot was black.', null, Cause::EMPTY_SCREENSHOT];
        yield 'empty frame' => ['Screenshot buffer is empty.', null, Cause::EMPTY_SCREENSHOT];
        yield 'URL and call log cannot determine the cause' => ["page.goto: Unknown error at https://target.invalid/timeout\r\nCall log:\r\n  - net::ERR_NAME_NOT_RESOLVED", 200, Cause::OTHER];
        yield 'legacy message without diagnostic' => ['Screenshot was interrupted.', null, Cause::OTHER];
        yield 'unknown' => [null, null, Cause::OTHER];
    }
}
