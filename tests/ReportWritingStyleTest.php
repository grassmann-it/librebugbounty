<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\EmailWritingProfileService;
use App\Service\ReportWritingStyle;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

final class ReportWritingStyleTest extends TestCase
{
    public function testOnlyTheExampleModeIncludesFilteredExcerptsWithinTheDefaultLimits(): void
    {
        $styles = new ReportWritingStyle(new EmailWritingProfileService(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])));
        $source = [
            'instructions' => str_repeat('Use concise language. ', 200),
            'examples' => [
                ['text' => "An example demonstrates the preferred tone.\nsender@other.example.org\nWe would appreciate a short acknowledgement."],
                ['text' => 'Could you confirm who handles this matter?'],
                ['text' => 'Please let me know when you receive this.'],
                ['text' => 'I am available to clarify the report.'],
                ['text' => 'The fifth sample exceeds the default example count.'],
            ],
            'blocks' => [['name' => 'signature', 'text' => 'Fixed contact: editor@example.org', 'position' => 'closing']],
        ];

        $structure = $styles->profileMaterial($source, EmailWritingProfileService::STRUCTURE_ONLY);
        $examples = $styles->profileMaterial($source, EmailWritingProfileService::WITH_EXAMPLES);
        self::assertArrayNotHasKey('style_excerpts', $structure);
        self::assertSame($structure['block_slots'], $examples['block_slots']);
        self::assertSame(4000, mb_strlen($structure['editorial_directions']));
        self::assertCount(4, $examples['style_excerpts']);
        self::assertSame("An example demonstrates the preferred tone.\nWe would appreciate a short acknowledgement.", $examples['style_excerpts'][0]);
        self::assertGreaterThan(ReportWritingStyle::estimateTokens($structure), ReportWritingStyle::estimateTokens($examples));
    }

    public function testPhrasingExamplesAreSelectedForTheCaseAndCheckedForEchoes(): void
    {
        $library = [
            ['field'=>'opening','language'=>'de','type'=>'xss','contact'=>'direct','domains'=>'single','text'=>'Betroffen ist die Suche unter „/suche“ mit dem URL-Parameter „q“.'],
            ['field'=>'opening','language'=>'de','type'=>'xss','contact'=>'third_party','domains'=>'single','text'=>'Betroffen ist der URL-Parameter „ziel“ unter „/reisen.php“ auf beispiel.de.'],
            ['field'=>'opening','language'=>'de','type'=>'sql','contact'=>'any','domains'=>'any','text'=>'Die Standortauswahl verwendet das Feld „region“ im Terminfilter.'],
            ['field'=>'opening','language'=>'en','type'=>'xss','contact'=>'any','domains'=>'any','text'=>'The affected function is the product search.'],
        ];
        $basis = ['language'=>'de', 'selected_findings'=>[['label'=>'Cross-Site Scripting','certainty'=>'confirmed']],
            'technical'=>"Betroffene Website: projekt.example\n\nText", 'emailContact'=>['destination'=>'planung@stadt.example']];
        $style = ReportWritingStyle::forCase(['editorial_directions'=>'Sachlich.', 'phrasing'=>$library], $basis, 1);
        self::assertArrayNotHasKey('phrasing', $style);
        self::assertSame([['field'=>'opening','text'=>$library[1]['text']]], $style['phrasing_examples'], 'A third-party mailbox prefers the matching situation.');

        $direct = ReportWritingStyle::forCase(['phrasing'=>$library], ['emailContact'=>['destination'=>'info@projekt.example']] + $basis);
        self::assertSame([$library[0]['text'], $library[1]['text']], array_column($direct['phrasing_examples'], 'text'), 'Type and language filter; SQL and English stay out.');
        self::assertTrue(ReportWritingStyle::echoesMaterial(['opening'=>$library[0]['text']], $direct));
        self::assertFalse(ReportWritingStyle::echoesMaterial(['opening'=>$library[3]['text']], $direct));
        self::assertSame(['editorial_directions'=>'Sachlich.'], ReportWritingStyle::forCase(['editorial_directions'=>'Sachlich.'], $basis));
    }

    public function testShortPhrasingExamplesCountAsEchoes(): void
    {
        $result = ['closing' => 'An amber mosaic.'];
        self::assertTrue(ReportWritingStyle::echoesMaterial($result, ['phrasing_examples' => [['field' => 'closing', 'text' => 'Amber mosaic.']]]));
        self::assertFalse(ReportWritingStyle::echoesMaterial($result, ['style_excerpts' => ['Amber mosaic.']]));
    }

    public function testSymbolOnlyMaterialRequiresAnExactNonEmptySubstringInOneField(): void
    {
        $result = ['body' => ['closing' => 'Warm regards ✦👋✦.']];
        $source = " \n✦👋✦\t";
        foreach ([['style_excerpts' => [$source]], ['editorial_directions' => $source],
            ['phrasing_examples' => [['field' => 'closing', 'text' => $source]]]] as $style) {
            self::assertTrue(ReportWritingStyle::echoesMaterial($result, $style));
            self::assertFalse(ReportWritingStyle::echoesMaterial(['opening' => '✦👋', 'closing' => '✦'], $style));
        }
        self::assertFalse(ReportWritingStyle::echoesMaterial($result, ['style_excerpts' => [" \t\n", '✦ 👋 ✦']]));
    }
}
