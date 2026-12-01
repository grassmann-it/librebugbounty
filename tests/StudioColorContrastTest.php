<?php

namespace App\Tests;

use PHPUnit\Framework\TestCase;

final class StudioColorContrastTest extends TestCase
{
    private const CSS = __DIR__.'/../public/css';

    public function testDarkPaletteMeetsContrastTargets(): void
    {
        $colors = $this->themeColors('dark');

        foreach (['--c-bg', '--c-panel', '--c-raised', '--c-hover'] as $surface) {
            $this->assertContrast($colors, '--line-field', $surface, 3.0);
            $this->assertContrast($colors, '--line-strong', $surface, 1.25);
            foreach (['--c-text', '--c-muted', '--c-accent', '--c-ok', '--c-warn', '--c-err', '--c-info'] as $foreground) {
                $this->assertContrast($colors, $foreground, $surface, 4.5);
            }
        }

        foreach (['--c-field', '--c-panel'] as $fieldSurface) {
            foreach (['--line-field', '--c-accent', '--c-err'] as $border) {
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

    public function testLightPaletteMeetsContrastTargets(): void
    {
        $colors = $this->themeColors('light');
        self::assertNotSame($this->themeColors('dark')['--c-accent'], $colors['--c-accent']);

        foreach (['--c-bg', '--c-panel', '--c-raised', '--c-hover', '#fbfcfd'] as $surface) {
            $this->assertContrast($colors, '--c-accent', $surface, 4.5);
            $this->assertContrast($colors, '--c-accent-hover', $surface, 4.5);
        }
        foreach (['--c-field', '--c-bg', '--c-panel', '--c-raised', '--c-overlay'] as $surface) {
            $this->assertContrast($colors, '--line-field', $surface, 3.0);
        }
        foreach (['--c-ok', '--c-err', '--c-info'] as $status) {
            $this->assertContrast($colors, $status, $status.'-surface', 4.5);
        }
    }

    public function testPrimaryActionsUseTheOnAccentColorInBothThemes(): void
    {
        foreach ([
            'ai-settings.css' => ['.ai-button.ai-primary', '--c-accent'],
            'email-preparation.css' => ['.email-primary', '--studio-blue'],
        ] as $file => [$selector, $accent]) {
            $css = (string) file_get_contents(self::CSS.'/'.$file);
            self::assertSame(1, preg_match('/'.preg_quote($selector, '/').'\s*\{([^}]+)\}/', $css, $rule));
            self::assertStringContainsString("background: var($accent);", $rule[1]);
            self::assertMatchesRegularExpression('/(?<![\w-])color: var\(--c-on-accent\)(?: !important)?;/', $rule[1]);
        }

        foreach (['light', 'dark'] as $theme) {
            $colors = $this->themeColors($theme);
            $this->assertContrast($colors, '--c-on-accent', '--c-accent', 4.5);
            $this->assertContrast($colors, '--c-on-accent', '--c-accent-hover', 4.5);
        }
    }

    public function testNavigationAndWorkflowSignalsMeetContrastTargetsInBothThemes(): void
    {
        foreach (['light', 'dark'] as $theme) {
            $colors = $this->themeColors($theme);
            foreach (['--c-bg', '--c-panel', '--c-overlay', '--c-hover'] as $surface) {
                $this->assertContrast($colors, '--c-muted', $surface, 4.5);
                $this->assertContrast($colors, '--c-accent', $surface, 4.5);
                $this->assertContrast($colors, $surface === '--c-hover' ? '--c-muted' : '--line-field', $surface, 3.0);
            }
            foreach (['--c-warn', '--c-err'] as $state) {
                $this->assertContrast($colors, $state, $state.'-surface', 4.5);
            }
        }
    }

    public function testCribrumFilterHelpMeetsPanelContrastInBothThemes(): void
    {
        $css = (string) file_get_contents(self::CSS.'/studio.css');
        self::assertMatchesRegularExpression('/\.cribrum-filter-help\s*\{\s*color: var\(--c-muted\);/', $css);

        foreach (['light', 'dark'] as $theme) {
            $this->assertContrast($this->themeColors($theme), '--c-muted', '--c-panel', 4.5);
        }
    }

    public function testReviewViewportFollowUpAndCaseEvidenceUseReadableThemeSurfaces(): void
    {
        $interactive = (string) file_get_contents(self::CSS.'/studio-review-interactive.css');
        $statistics = (string) file_get_contents(self::CSS.'/studio-statistics.css');
        $detail = (string) file_get_contents(self::CSS.'/studio-detail.css');
        self::assertMatchesRegularExpression('/\.novnc-viewport\s*\{[^}]*background: var\(--c-stage\);/', $interactive);
        self::assertMatchesRegularExpression('/\.novnc-notice, [^{]+\{[^}]*background: var\(--c-warn-surface\); color: var\(--c-text\);/', $interactive);
        self::assertMatchesRegularExpression('/\[data-follow-up-statistics\]\s*\{[^}]*color: var\(--c-text\);[^}]*background: var\(--c-panel\);/', $statistics);
        self::assertMatchesRegularExpression('/\.studio-shot\s*\{[^}]*background: var\(--c-panel\);/', $detail);
        self::assertMatchesRegularExpression('/\.studio-challenge-notice\s*\{[^}]*color: var\(--c-warn\)/', $detail);

        foreach (['light', 'dark'] as $theme) {
            $colors = $this->themeColors($theme);
            foreach ([
                '--c-stage' => ['--c-text', '--c-muted', '--c-accent', '--c-warn'],
                '--c-panel' => ['--c-text', '--c-muted', '--c-warn'],
                '--c-warn-surface' => ['--c-text', '--c-warn'],
            ] as $background => $foregrounds) {
                foreach ($foregrounds as $foreground) {
                    $this->assertContrast($colors, $foreground, $background, 4.5);
                }
            }
        }
    }

    public function testThemeForegroundsDoNotUseHardcodedDarkBackgrounds(): void
    {
        $mixed = [];
        $foreground = '/(?:^|;)\s*color\s*:\s*var\(\s*--(?:c-(?:text|muted)|studio-(?:text|muted|amber))\s*[,)]/i';
        $darkBackground = '/(?:^|;)\s*background(?:-color)?\s*:[^;]*#(?:0[9a-f]|[12][0-9a-f]|3[0-5])[0-9a-f]{4}(?:[0-9a-f]{2})?(?![0-9a-f])/i';
        foreach (glob(self::CSS.'/*.css') as $file) {
            $css = preg_replace('~/\*.*?\*/~s', '', file_get_contents($file));
            preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
            foreach ($rules as [, $selector, $declarations]) {
                if (preg_match($foreground, $declarations) && preg_match($darkBackground, $declarations)) {
                    $mixed[] = basename($file).' '.trim($selector);
                }
            }
        }

        self::assertSame([], $mixed);
    }

    public function testMachineConfirmationBadgesUseInformationTokens(): void
    {
        foreach ([
            'components.css' => '.lbb-badge--info',
            'studio.css' => '.cribrum-badge[data-certainty="confirmed"]',
            'studio-review.css' => '.review-claim-badge[data-review-claim-state="confirmed"]',
        ] as $file => $selector) {
            $css = (string) file_get_contents(self::CSS.'/'.$file);
            self::assertSame(1, preg_match('/'.preg_quote($selector, '/').'\s*\{([^}]+)\}/', $css, $rule));
            self::assertStringContainsString('color: var(--c-info);', $rule[1]);
            self::assertStringContainsString('background: var(--c-info-surface);', $rule[1]);
        }
    }

    public function testInstrumentContoursFollowTheirComponentRoles(): void
    {
        $css = (string) file_get_contents(self::CSS.'/components.css');
        foreach (['.lbb-badge--outline', '.lbb-dialog', '.lbb-stepper-marker'] as $selector) {
            self::assertSame(1, preg_match('/'.preg_quote($selector, '/').'\s*\{([^}]+)\}/', $css, $rule));
            self::assertStringContainsString('solid var(--line-strong)', $rule[1]);
        }
        self::assertMatchesRegularExpression('/\(a, button\)\.lbb-btn\s*\{[^}]+solid var\(--line-field\)/', $css);
        self::assertMatchesRegularExpression('/\.lbb-palette input\s*\{[^}]+solid var\(--line-field\)/', $css);
        self::assertMatchesRegularExpression('/\.lbb-dialog\s*\{[^}]+box-shadow: var\(--shadow-overlay\)/', $css);
    }

    /** @return array<string, string> */
    private function themeColors(string $scheme): array
    {
        $css = (string) file_get_contents(self::CSS.'/tokens.css');
        preg_match_all('/(--[a-z-]+): light-dark\((#[0-9a-f]{6}), (#[0-9a-f]{6})\);/i', $css, $matches);

        return array_combine($matches[1], $matches[$scheme === 'light' ? 2 : 3]);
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
