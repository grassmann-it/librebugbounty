<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\EmailWritingProfileImport;
use PHPUnit\Framework\TestCase;

final class GenericWritingProfileLeakTest extends TestCase
{
    public function testShippedWritingProfilesContainNoPrivateMarkers(): void
    {
        $markers = __DIR__.'/../storage/private-style/style-markers.txt';
        if (!is_file($markers)) self::markTestSkipped('No local style marker file.');

        $seeds = glob(dirname(EmailWritingProfileImport::GENERIC_PROFILE).'/*.json') ?: [];
        self::assertNotEmpty($seeds);
        $text = [];
        foreach ($seeds as $file) {
            $bundle = json_decode((string)file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            array_walk_recursive($bundle, static function ($value) use (&$text): void {
                if (is_string($value)) $text[] = $value;
            });
        }
        $shipped = implode("\n\n", $text);
        $normalize = static fn (string $text): string => preg_replace('/\s+/u', ' ', mb_strtolower(trim($text)));
        $normalized = $normalize($shipped);
        $lines = @file($markers, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines, 'Local style markers could not be read.');
        foreach ($lines as $index => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) continue;
            if (str_starts_with($line, 're:')) {
                $hit = @preg_match("\x1f".substr($line, 3)."\x1fimu", $shipped);
                self::assertNotFalse($hit, 'Invalid private marker expression on line '.($index + 1));
            } else {
                $hit = (int)str_contains($normalized, $normalize($line));
            }
            self::assertSame(0, $hit, 'Shipped writing profile matches a private marker on line '.($index + 1));
        }
    }
}
