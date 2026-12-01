<?php

namespace App\Tests;

use App\Controller\ComponentCatalogController;
use App\Service\UiTranslator;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Routing\AttributeRouteControllerLoader;
use Symfony\Component\HttpFoundation\Request;

final class StudioLayoutTest extends TestCase
{
    public function testComponentCatalogIsRoutedOnlyInDevelopment(): void
    {
        foreach (['dev', 'demo', 'test', 'prod'] as $environment) {
            $routes = (new AttributeRouteControllerLoader($environment))->load(ComponentCatalogController::class);
            $route = $routes->get('studio_component_catalog');
            self::assertSame($environment === 'dev' ? '/dev/components' : null, $route?->getPath());
            if ($route !== null) {
                self::assertSame(['GET'], $route->getMethods());
            }
        }
    }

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

    public function testProductNavigationGroupsDesktopDestinationsAndPinsReviewAndInboxOnMobile(): void
    {
        foreach (['de' => ['Prüfen', 'Eingang', 'Fälle', 'Melden', 'KI', 'Entwürfe', 'Statistik'], 'en' => ['Review', 'Inbox', 'Cases', 'Report', 'AI', 'Drafts', 'Statistics']] as $locale => $labels) {
            $t = (new UiTranslator($locale))->trans(...);
            $escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
            $request = new Request(attributes: [
                'studio_review_ready_count' => static fn (): int => 1000,
                'studio_review_overdue_count' => static fn (): int => 7,
                'studio_inbox_counts' => static fn (): array => ['today' => 999, 'overdue' => 0],
            ]);
            $activeWorkspace = 'ai';
            $workspaceSection = 'gmail-follow-up';
            $icon = require __DIR__.'/../templates/studio/partials/icon.php';
            require __DIR__.'/../templates/studio/workspace-navigation.php';
            ob_start();
            require __DIR__.'/../templates/studio/navigation.php';
            $html = ob_get_clean();
            $document = new \DOMDocument();
            @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
            $xpath = new \DOMXPath($document);
            $desktop = '//nav[@class="studio-workspace-nav"]';
            $picker = '//details[@data-workspace-picker]';
            $destinations = ['/review', '/inbox', '/findings', '/ai/workflow', '/ai/models', '/ai/gmail-follow-up', '/statistics', '/export'];
            foreach ([
                [$desktop.'//', $destinations, [...$labels, 'Export']],
                [$picker.'/nav/', array_slice($destinations, 2), [...array_slice($labels, 2), 'Export']],
            ] as [$nav, $expectedDestinations, $expectedLabels]) {
                $hrefs = $xpath->query($nav.'a/@href');
                self::assertSame($expectedDestinations,
                    array_map(static fn (\DOMAttr $href): string => $href->value, iterator_to_array($hrefs)));
                $spans = $xpath->query($nav.'a/span[@class="lbb-product-label"]/text()[1]');
                self::assertSame($expectedLabels, array_map(static fn (\DOMText $span): string => trim($span->textContent), iterator_to_array($spans)));
                self::assertSame('/ai/gmail-follow-up', $xpath->evaluate('string('.$nav.'a[@aria-current]/@href)'));
            }
            $outerLinks = $xpath->query('//footer/div[@class="lbb-product-bar"]/a/@href');
            self::assertSame(['/review', '/inbox'], array_map(static fn (\DOMAttr $href): string => $href->value, iterator_to_array($outerLinks)));
            self::assertSame($locale === 'de' ? 'Mehr' : 'More',
                $xpath->evaluate('string('.$picker.'/summary[@data-current-workspace]/span[1])'));
            self::assertSame(', '.$labels[5], $xpath->evaluate('string('.$picker.'/summary/span[@class="lbb-visually-hidden"])'));
            self::assertSame('999+', $xpath->evaluate('string(//*[@data-footer-count="review" and @aria-hidden="true"])'));
            self::assertSame('999', $xpath->evaluate('string(//*[@data-footer-count="inbox" and @aria-hidden="true"])'));
            self::assertSame(2, $xpath->query('//a[@href="/inbox"]/*[@data-footer-warning and @hidden]')->length);
            $reviewTitle = $xpath->evaluate('string((//a[@data-footer-review-count])[1]/@title)');
            self::assertStringContainsString($locale === 'de' ? '1000 bereit, 7 überfällig' : '1000 ready, 7 overdue', $reviewTitle);
            self::assertSame($locale === 'de' ? 'Wiedervorlagen' : 'Follow-up reminders', $workspaceTabs['gmail-follow-up'][1]);
        }
    }
}
