<?php

namespace App\Tests;

use PHPUnit\Framework\TestCase;

final class StudioTokenLintTest extends TestCase
{
    private const LENGTH = '/(?<![\w-])(?:\d*\.)?\d+(?:[a-z]+|%)(?![\w-])/i';
    private const COLOR = '/#[\da-f]{3,8}\b|\b(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\s*\(/i';

    public function testStylesUseTokensForColorsRadiiTypeAndShadows(): void
    {
        $directory = dirname(__DIR__).'/public/css';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        $actual = [];
        foreach ($files as $file) {
            if ($file->getExtension() !== 'css' || $file->getPathname() === $directory.'/tokens.css') {
                continue;
            }

            $css = (string) file_get_contents($file->getPathname());
            $css = preg_replace('~/\*.*?\*/~s', '', $css);
            preg_match_all('/(?:^|(?<=[;{}]))\s*([\w-]+)\s*:\s*([^;{}]+)(?=[;}]|$)/', $css, $declarations, PREG_SET_ORDER);
            foreach ($declarations as [, $property, $value]) {
                $value = trim(preg_replace('/\s+/', ' ', $value));
                if ($this->hasLiteral(strtolower($property), $value)) {
                    $key = substr($file->getPathname(), strlen($directory) + 1).' | '.$property.': '.$value;
                    $actual[$key] = ($actual[$key] ?? 0) + 1;
                }
            }
        }
        ksort($actual);

        $path = __DIR__.'/studio-token-exceptions.json';
        $expected = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($expected, $actual, 'Use a token for new CSS and remove obsolete exception entries.');
    }

    private function hasLiteral(string $property, string $value): bool
    {
        // Ignore strings and resource URLs. Keep fallbacks in var() and colors
        // inside gradients eligible for the check.
        $value = preg_replace('~url\([^)]*\)|"[^"]*"|\'[^\']*\'~i', '', $value);
        if (preg_match(self::COLOR, $value)) {
            return true;
        }
        if (preg_match('/(?:^|-)(?:color|fill|stroke)$|^background$/', $property)
            && preg_match('/^[a-z]+$/i', $value)
            && !in_array(strtolower($value), ['transparent', 'currentcolor', 'inherit', 'initial', 'unset', 'revert', 'none'], true)
        ) {
            return true;
        }
        if (str_starts_with($property, 'border-') && str_ends_with($property, '-radius')) {
            return (bool) preg_match(self::LENGTH, $value);
        }
        if ($property === 'font-size' || $property === 'font') {
            return (bool) preg_match(self::LENGTH, $value)
                || (bool) preg_match('/^(?:xx?-small|small|medium|large|xx?-large|xxx-large|0)(?:\s|$)/i', $value);
        }

        return in_array($property, ['box-shadow', 'text-shadow'], true) && (bool) preg_match(self::LENGTH, $value);
    }
}
