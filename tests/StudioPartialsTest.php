<?php

namespace App\Tests;

use App\Service\StudioView;
use App\Service\UiTranslator;
use PHPUnit\Framework\TestCase;

final class StudioPartialsTest extends TestCase
{
    public function testIconPartialRendersLucideForExistingNames(): void
    {
        $icon = require dirname(__DIR__).'/templates/studio/partials/icon.php';
        $names = ['intake', 'review', 'send', 'activity', 'search', 'settings', 'keyboard', 'info',
            'chev-down', 'external', 'refresh', 'check-circle', 'alert', 'plus', 'x'];
        $attributes = [
            'class' => 'lbb-icon',
            'viewBox' => '0 0 24 24',
            'fill' => 'none',
            'stroke' => 'currentColor',
            'stroke-width' => '2',
            'stroke-linecap' => 'round',
            'stroke-linejoin' => 'round',
            'aria-hidden' => 'true',
            'focusable' => 'false',
        ];

        foreach ($names as $name) {
            $document = new \DOMDocument();
            self::assertTrue($document->loadXML($icon($name)), $name);
            $svg = $document->documentElement;
            self::assertSame('svg', $svg->tagName, $name);
            self::assertNotNull($svg->firstElementChild, $name);
            self::assertSame(0, $svg->getElementsByTagName('use')->length, $name);
            foreach ($attributes as $attribute => $value) {
                self::assertSame($value, $svg->getAttribute($attribute), "$name $attribute");
            }
        }
    }

    public function testSharedPartialsRenderEscapedContentAndNativeControls(): void
    {
        $i18n = new UiTranslator('en');
        $t = $i18n->trans(...);
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $response = StudioView::response([
            'partials/button',
            'partials/page-header',
            'partials/badge',
            'partials/empty-state',
            'partials/note',
            'partials/danger-zone',
            'partials/dialog',
            'partials/setting-row',
            'partials/stepper',
        ], [
            't' => $t,
            'escape' => $escape,
            'button' => ['label' => 'Continue', 'shortcut' => 'A', 'attributes' => ['disabled' => true]],
            'pageHeader' => [
                'title' => '<Inventory>',
                'description' => 'Review open cases.',
                'breadcrumbs' => [['label' => 'Studio', 'href' => '/']],
                'actions' => [['label' => 'Add case', 'href' => '/intake', 'variant' => 'primary']],
            ],
            'badge' => ['label' => 'Observed', 'tone' => 'info', 'symbol' => '◆'],
            'emptyState' => ['title' => 'No matches', 'description' => 'Clear the filters.', 'action' => ['label' => 'Reset', 'href' => '/findings']],
            'note' => ['tone' => 'warn', 'title' => 'Check due', 'text' => 'Review the result.'],
            'dangerZone' => [['label' => 'Delete case', 'dialogId' => 'delete-case']],
            'dialog' => [
                'id' => 'delete-case',
                'formId' => 'delete-form',
                'title' => 'Delete this case?',
                'text' => 'This removes the case.',
                'consequence' => 'The evidence will be deleted.',
                'acknowledgement' => 'I understand.',
                'confirmLabel' => 'Delete',
                'danger' => true,
            ],
            'settingRow' => [
                'id' => 'days',
                'label' => 'Review window',
                'control' => '<input id="days" value="0" aria-invalid="true" aria-describedby="days-hint days-error">',
                'hint' => 'Default 14 · Allowed 1–90',
                'unit' => 'days',
                'changed' => true,
                'error' => 'Enter at least 1 day.',
                'reset' => ['label' => 'Reset'],
            ],
            'stepper' => [
                ['title' => 'Contact verified', 'state' => 'done'],
                ['title' => 'Review open', 'state' => 'now'],
                ['title' => 'Draft', 'state' => 'blocked', 'description' => 'Review required.'],
            ],
        ]);

        $document = new \DOMDocument();
        $document->loadHTML('<meta charset="utf-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);

        self::assertSame('A', $xpath->evaluate('string(//button[@disabled]/kbd)'));
        self::assertSame('<Inventory>', $xpath->evaluate('string(//h1)'));
        self::assertSame('Breadcrumb', $xpath->evaluate('string(//nav/@aria-label)'));
        self::assertSame('/intake', $xpath->evaluate('string(//header//a[@class="lbb-btn lbb-btn--primary"]/@href)'));
        self::assertSame(1, $xpath->query('//span[@class="lbb-badge lbb-badge--info"]/span[@aria-hidden="true"]')->length);
        self::assertSame('Reset', $xpath->evaluate('string(//section[@class="lbb-empty"]/a)'));
        self::assertSame('Review the result.', $xpath->evaluate('string(//div[@class="lbb-note lbb-note--warn"]/p)'));
        self::assertSame('delete-case', $xpath->evaluate('string(//button[@command="show-modal"]/@commandfor)'));
        self::assertSame('delete-case-title', $xpath->evaluate('string(//dialog/@aria-labelledby)'));
        self::assertSame('Cancel', $xpath->evaluate('string(//dialog//form[@method="dialog"]/button[@autofocus])'));
        self::assertSame(1, $xpath->query('//dialog//input[@type="checkbox" and @required and @form="delete-form"]')->length);
        self::assertSame('Delete', $xpath->evaluate('string(//dialog//button[@form="delete-form"])'));
        self::assertSame('0', $xpath->evaluate('string(//input[@id="days"]/@value)'));
        self::assertSame('Enter at least 1 day.', $xpath->evaluate('string(//*[@id="days-error"])'));
        self::assertSame('Changed', $xpath->evaluate('string(//*[@class="lbb-setting-changed"])'));
        self::assertSame('Review open', $xpath->evaluate('string(//li[@aria-current="step"]/strong)'));
        self::assertSame('Review required.', $xpath->evaluate('string(//li[@class="lbb-stepper--blocked"]/p)'));
    }
}
