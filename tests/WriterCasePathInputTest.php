<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\WriterCaseLocation;
use PHPUnit\Framework\TestCase;

final class WriterCasePathInputTest extends TestCase
{
    public function testSinglePathSegmentIsTheLocation(): void
    {
        self::assertSame('path_segment', WriterCaseLocation::pathInput('https://example.invalid/shop/MARK', 'MARK', null, [])['type'] ?? null);
    }

    public function testPayloadAlsoInTheFragmentIsAmbiguous(): void
    {
        self::assertSame('ambiguous', WriterCaseLocation::pathInput('https://example.invalid/shop/MARK#sample-MARK', 'sample-MARK', 'MARK', [])['type'] ?? null);
    }

    public function testDoubleEncodedCarryingParameterIsNotReplacedByThePath(): void
    {
        self::assertSame('ambiguous', WriterCaseLocation::pathInput('https://example.invalid/shop/MARK?q=%2541BC&lang=en', 'ABC', 'MARK', [])['type'] ?? null);
    }

    public function testDeeplyEncodedCarriersAreAmbiguous(): void
    {
        self::assertSame('ambiguous', WriterCaseLocation::pathInput('https://example.invalid/shop/MARK?q=%252541BC&lang=en', 'ABC', 'MARK', [])['type'] ?? null);
        self::assertSame('ambiguous', WriterCaseLocation::pathInput('https://example.invalid/shop/MARK', 'ABC', 'MARK', ['%2541BC'=>'x'])['type'] ?? null);
    }
}
