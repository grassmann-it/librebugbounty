<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\FunctionEvidence;
use App\Service\ReportRoundCatalog;
use PHPUnit\Framework\TestCase;

final class FunctionEvidenceTest extends TestCase
{
    public function testRecognisesPaginationAndCountsRepeatedLinksForTheExactParameter(): void
    {
        $html = <<<'HTML'
            <h2>Resultaten</h2>
            <a href="?p=2">2</a><a href="?p=3">3</a>
            <a href="/aanbod?cat=3&amp;p=2"><span>Volgende</span></a>
            <a href="?p=2" aria-label="Volgende"></a>
            <a href="?p=1">Vorige</a><a href="?page=2">Unrelated</a>
            HTML;

        self::assertSame(['p' => [
            'kind'=>'pagination',
            'pagination'=>true,
            'links'=>[['text'=>'2 / 3','count'=>2], ['text'=>'Volgende','count'=>2], ['text'=>'Vorige','count'=>1]],
            'heading'=>'Resultaten',
        ]], FunctionEvidence::extract($html, 'p'));
        foreach (['Next', 'Previous', 'Weiter', 'Zurück', 'Nästa', 'Næste'] as $label) {
            self::assertTrue(FunctionEvidence::extract('<a href="?p=next">'.$label.'</a>', 'p')['p']['pagination']);
        }
    }

    public function testReadsSearchAndSelectFieldsAndLanguageNavigation(): void
    {
        $html = <<<'HTML'
            <h2>Botenaanbod</h2>
            <form action="https://fixture.invalid/aanbod/zoeken?scope=boats">
              <h3>Options</h3>
              <label for="search">Zoeken</label>
              <input id="search" name="q" type="search" placeholder="Zoek in ons aanbod" aria-label="Zoek boten" title="Zoekterm">
            </form>
            <h3>Weergave</h3><form action="/aanbod">
              <label><select name="limit"><option>5</option><option>10</option><option>20</option><option>60</option><option>100</option></select> per pagina</label>
            </form>
            <a href="?lang=nl">Kies je taal</a><a href="?lang=en">Kies je taal</a>
            HTML;

        $evidence = FunctionEvidence::extract($html, ['q', 'limit', 'lang']);
        self::assertSame([
            'kind'=>'search',
            'field'=>['type'=>'search','label'=>'Zoeken','placeholder'=>'Zoek in ons aanbod','aria-label'=>'Zoek boten','title'=>'Zoekterm'],
            'action'=>'/aanbod/zoeken','heading'=>'Botenaanbod',
        ], $evidence['q']);
        self::assertSame(['type'=>'select','label'=>'per pagina','options'=>['5','10','20','60']], $evidence['limit']['field']);
        self::assertSame('/aanbod', $evidence['limit']['action']);
        self::assertSame([['text'=>'Kies je taal','count'=>2]], $evidence['lang']['links']);
        self::assertArrayNotHasKey('pagination', $evidence['lang']);
        self::assertArrayNotHasKey('pagination', FunctionEvidence::extract('<a href="?id=42">Open detail</a>', 'id')['id']);
        self::assertSame('select', $evidence['limit']['kind']);
        self::assertSame(['term[]'=>['kind'=>'search','field'=>['type'=>'text','label'=>'Search']]],
            FunctionEvidence::extract('<label>Search<input name="term[]"></label>', 'term[]'));
    }

    public function testRecognisesMenuNavigationSelectionsAndAnchors(): void
    {
        self::assertSame('nav', FunctionEvidence::extract('<a href="?page=home">Home</a><a href="?page=cart">Warenkorb</a>', 'page')['page']['kind']);
        self::assertSame('select', FunctionEvidence::extract('<a href="?color=b">Bruin</a><a href="?color=z">Zwart</a>', 'color')['color']['kind']);
        self::assertSame('anchor', FunctionEvidence::extract('<a href="?id=8#c2">Coaching</a>', 'id')['id']['kind']);
        self::assertSame('form', FunctionEvidence::extract('<h2>Inschrijfformulier</h2><form><input name="naam"></form>', 'naam')['naam']['kind']);
    }

    public function testDiscardsReflectedSuffixesMarkupAndValues(): void
    {
        $html = <<<'HTML'
            <h3>Aanbod &amp;lt;fragment AFTER_MARKUP</h3>
            <form action="/aanbod/%3CREFLECTED%3E">
              <input name="q" placeholder="Zoek hier OPENBUGBOUNTY AFTER_MARKER" title="Zoekterm%253CAFTER_ENCODED_MARKUP" value="REFLECTED_VALUE">
              <label for="q">Unused</label>
            </form>
            <a href="/aanbod?q=ENCODED_VALUE">Zoeken<img src="data:,"><span>AFTER_NODE</span></a>
            <a href="/aanbod?q=ENCODED_VALUE">Naar aanbod<!-- reflected fragment -->AFTER_COMMENT</a>
            HTML;

        $evidence = FunctionEvidence::extract($html, 'q');
        self::assertSame('Zoek hier', $evidence['q']['field']['placeholder']);
        self::assertSame('Zoekterm', $evidence['q']['field']['title']);
        self::assertSame('Aanbod', $evidence['q']['heading']);
        self::assertSame([['text'=>'Zoeken','count'=>1], ['text'=>'Naar aanbod','count'=>1]], $evidence['q']['links']);
        self::assertDoesNotMatchRegularExpression('/OPENBUGBOUNTY|AFTER_|REFLECTED|ENCODED|[<>]/', ReportRoundCatalog::json($evidence));
    }

    public function testLimitsEncodedEvidenceAcrossAllParameters(): void
    {
        $html = '';
        $names = [];
        $text = str_repeat('éë æø ', 25);
        for ($i = 0; $i < 12; ++$i) {
            $names[] = 'p'.$i;
            $html .= '<h3>'.$text.'</h3><form action="/aanbod"><input name="p'.$i.'" placeholder="'.$text.'"></form>'
                .'<a href="?p'.$i.'=2">Volgende</a><a href="?p'.$i.'=3">'.$text.'</a>';
        }
        $encoded = ReportRoundCatalog::json(FunctionEvidence::extract($html, $names));
        self::assertLessThanOrEqual(600, strlen($encoded));
        self::assertGreaterThan(450, strlen($encoded));
        self::assertStringContainsString('Volgende', $encoded);
    }
}
