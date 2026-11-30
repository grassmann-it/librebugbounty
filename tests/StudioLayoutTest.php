<?php

namespace App\Tests;

use App\Service\UiTranslator;
use PHPUnit\Framework\TestCase;

final class StudioLayoutTest extends TestCase
{
    public function testOnlyTheStudioLayoutDeclaresAnHtmlDocument(): void
    {
        $root = dirname(__DIR__).'/templates';
        $templates = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $documents = [];

        foreach ($templates as $template) {
            if ($template->isFile() && preg_match('/<html\b/i', file_get_contents($template->getPathname()))) {
                $documents[] = substr($template->getPathname(), strlen($root) + 1);
            }
        }

        self::assertSame(['studio/layout.php'], $documents);
    }

    public function testMobileNavigationPinsReviewAndMarksExportInThePicker(): void
    {
        $t = (new UiTranslator('de'))->trans(...);
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $activeWorkspace = 'export';
        $icon = require __DIR__.'/../templates/studio/partials/icon.php';
        require __DIR__.'/../templates/studio/workspace-navigation.php';
        ob_start();
        require __DIR__.'/../templates/studio/navigation.php';
        $html = ob_get_clean();
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($document);
        $picker = '//details[@data-workspace-picker]';
        $links = $xpath->query($picker.'/nav/a/@href');
        self::assertSame(['/inbox', '/findings', '/statistics', '/export'],
            array_map(static fn (\DOMAttr $link): string => $link->value, iterator_to_array($links)));
        self::assertSame('/review', $xpath->evaluate('string(//footer/div/a[@class="lbb-product-mobile"]/@href)'));
        self::assertSame('/export', $xpath->evaluate('string(//footer/div/a[@class="lbb-product-desktop" and @aria-current="true"]/@href)'));
        self::assertSame('/export', $xpath->evaluate('string('.$picker.'/nav/a[@aria-current="true"]/@href)'));
        self::assertSame('Export', $xpath->evaluate('string('.$picker.'/summary[@data-current-workspace]/strong)'));
        self::assertSame('Bereiche', $xpath->evaluate('string('.$picker.'/summary/span[@class="lbb-visually-hidden"])'));
    }
}
