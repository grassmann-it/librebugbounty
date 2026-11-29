<?php

namespace App\Tests;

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
}
