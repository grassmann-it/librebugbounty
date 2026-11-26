<?php

namespace App\Tests;

use PHPUnit\Framework\TestCase;

final class StudioColorContrastTest extends TestCase
{
    private const CSS = __DIR__.'/../public/css';

    public function testDarkPaletteMeetsContrastTargets(): void
    {
        $colors = $this->themeColors(':root');

        foreach (['--c-bg', '--c-panel', '--c-raised', '#30363e'] as $surface) {
            $this->assertContrast($colors, '--c-control', $surface, 3.0);
            foreach (['--c-text', '--c-muted', '--c-accent', '--c-ok', '--c-warn', '--c-err', '--c-info'] as $foreground) {
                $this->assertContrast($colors, $foreground, $surface, 4.5);
            }
        }

        // Include the native dark select fill and the tinted export scope field.
        foreach (['#3b3b3b', '#202a36'] as $fieldSurface) {
            foreach (['--c-control', '--c-accent', '--c-err'] as $border) {
                $this->assertContrast($colors, $border, $fieldSurface, 3.0);
            }
            $this->assertContrast($colors, '--c-text', $fieldSurface, 4.5);
            $this->assertContrast($colors, '--c-muted', $fieldSurface, 4.5);
        }

        foreach (['--c-ok', '--c-warn', '--c-err', '--c-info'] as $status) {
            $this->assertContrast($colors, $status, $status.'-surface', 4.5);
        }

        // Keep the luminance separation of the oChan palette even without hue.
        $this->assertContrast($colors, '--c-ok', '--c-err', 2.0);
        self::assertGreaterThan(self::luminance($colors['--c-err']), self::luminance($colors['--c-ok']));
    }

    public function testLegacyStatusAndFieldBorderLiteralsStayOutOfComponentStyles(): void
    {
        foreach (glob(self::CSS.'/*.css') as $file) {
            if (basename($file) === 'tokens.css') {
                continue;
            }
            $css = (string) file_get_contents($file);
            self::assertDoesNotMatchRegularExpression(
                '/#(?:f49b9b|83d4ac|e8bf78)(?:[\da-f]{2})?\b/i',
                $css,
                basename($file).' should use the shared status colors.',
            );
            self::assertDoesNotMatchRegularExpression(
                '/\b(?:input|select|textarea)\b[^{}]*\{[^{}]*\bborder\s*:\s*1px\s+solid\s+(?:#495260\b|var\(--studio-line\))/i',
                $css,
                basename($file).' should use the shared control border for fields.',
            );
        }
    }

    public function testLightAccentMeetsAaOnThePlannedLightSurfaces(): void
    {
        $colors = $this->themeColors('[data-theme="light"]');
        self::assertNotSame($this->themeColors(':root')['--c-accent'], $colors['--c-accent']);

        foreach (['--c-bg', '--c-panel', '--c-raised', '--c-hover', '#fbfcfd'] as $surface) {
            $this->assertContrast($colors, '--c-accent', $surface, 4.5);
            $this->assertContrast($colors, '--c-accent-hover', $surface, 4.5);
        }
        $this->assertContrast($colors, '--c-on-accent', '--c-accent', 4.5);
        $this->assertContrast($colors, '--c-on-accent', '--c-accent-hover', 4.5);
        foreach (['--c-ok', '--c-err', '--c-info'] as $status) {
            $this->assertContrast($colors, $status, $status.'-surface', 4.5);
        }
    }

    public function testMachineConfirmationBadgesUseInformationTokens(): void
    {
        foreach ([
            'components.css' => '.lbb-badge--info',
            'studio.css' => '.cribrum-badge[data-certainty="confirmed"]',
            'studio-review.css' => '.review-claim-badge[data-review-claim-state="confirmed"]:has(input:checked)',
        ] as $file => $selector) {
            $css = (string) file_get_contents(self::CSS.'/'.$file);
            self::assertSame(1, preg_match('/'.preg_quote($selector, '/').'\s*\{([^}]+)\}/', $css, $rule));
            self::assertStringContainsString('color: var(--c-info);', $rule[1]);
            self::assertStringContainsString('background: var(--c-info-surface);', $rule[1]);
        }
    }

    /** @return array<string, string> */
    private function themeColors(string $selector): array
    {
        $css = (string) file_get_contents(self::CSS.'/tokens.css');
        self::assertSame(1, preg_match('/'.preg_quote($selector, '/').'\s*\{([^}]+)\}/', $css, $block));
        preg_match_all('/(--c-[a-z-]+):\s*(#[0-9a-f]{6});/i', $block[1], $matches);

        return array_combine($matches[1], $matches[2]);
    }

    /** @param array<string, string> $colors */
    private function assertContrast(array $colors, string $foreground, string $background, float $minimum): void
    {
        self::assertArrayHasKey($foreground, $colors);
        if (str_starts_with($background, '--')) {
            self::assertArrayHasKey($background, $colors);
        }
        $first = self::luminance($colors[$foreground]);
        $second = self::luminance($colors[$background] ?? $background);
        $ratio = (max($first, $second) + 0.05) / (min($first, $second) + 0.05);

        self::assertGreaterThanOrEqual($minimum, $ratio, sprintf('%s on %s has %.2f:1 contrast.', $foreground, $background, $ratio));
    }

    private static function luminance(string $hex): float
    {
        $channels = array_map(static function (string $hexChannel): float {
            $srgb = hexdec($hexChannel) / 255;

            return $srgb <= 0.04045 ? $srgb / 12.92 : (($srgb + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($hex, 1), 2));

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }
}
