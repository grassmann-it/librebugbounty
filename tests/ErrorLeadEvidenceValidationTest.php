<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\ErrorLeadEvidence;
use PHPUnit\Framework\TestCase;

final class ErrorLeadEvidenceValidationTest extends TestCase
{
    private const HTML = '<p>x</p><b>Warning</b>: foo() in <b>/var/www/app/index.php</b> on line <b>12</b> · Warning again /var/www/app/index.php';

    private static function input(): array
    {
        return ['response'=>['html'=>self::HTML, 'header.x-powered-by'=>'PHP/8.1.2', 'header.server'=>'nginx'],
            'credentialLabels'=>[], 'inputEchoes'=>[]];
    }

    private static function decode(string $json): mixed
    {
        return json_decode($json, false, 8, JSON_THROW_ON_ERROR);
    }

    public function testExtraKeysAndCanonicalRationaleAreTolerated(): void
    {
        $start = strpos(self::HTML, '/var/www/app/index.php');
        $result = ErrorLeadEvidence::validate(self::decode(json_encode(['findings'=>[[
            'category'=>'path_disclosure', 'confidence'=>'0.8', 'rationale'=>'path', 'note'=>'extra',
            'evidence_span'=>['field'=>'html', 'startByte'=>$start, 'endByte'=>$start + 22, 'quote'=>'/var/www/app/index.php', 'why'=>'x'],
        ]], 'notes'=>'free text'])), self::input());
        self::assertSame([['category'=>'path_disclosure', 'confidence'=>0.8, 'rationale'=>'filesystem_path',
            'evidence_span'=>['field'=>'html', 'startByte'=>$start, 'endByte'=>$start + 22, 'quote'=>'/var/www/app/index.php']]], $result);
    }

    public function testMiscountedOffsetsMoveToTheNearestVerbatimOccurrence(): void
    {
        $second = strrpos(self::HTML, '/var/www/app/index.php');
        $result = ErrorLeadEvidence::validate(self::decode(json_encode(['findings'=>[[
            'category'=>'path_disclosure', 'confidence'=>0.7, 'rationale'=>'filesystem_path',
            'evidence_span'=>['field'=>'html', 'startByte'=>$second - 5, 'endByte'=>$second + 3, 'quote'=>'/var/www/app/index.php'],
        ]]])), self::input());
        self::assertSame(['field'=>'html', 'startByte'=>$second, 'endByte'=>$second + 22, 'quote'=>'/var/www/app/index.php'], $result[0]['evidence_span']);
        self::assertSame('/var/www/app/index.php', substr(self::HTML, $result[0]['evidence_span']['startByte'], 22));
    }

    public function testFailedEvidenceIsFilteredWithoutTurningTheReviewInvalid(): void
    {
        $result = ErrorLeadEvidence::validate(self::decode(json_encode(['findings'=>[
            ['category'=>'path_disclosure', 'confidence'=>0.9, 'rationale'=>'filesystem_path',
                'evidence_span'=>['field'=>'html', 'startByte'=>0, 'endByte'=>10, 'quote'=>'/etc/passwd']],
            ['category'=>'version_disclosure', 'confidence'=>0.5, 'rationale'=>'version_label',
                'evidence_span'=>['field'=>'header.server', 'startByte'=>0, 'endByte'=>5, 'quote'=>'nginx']],
            ['category'=>'stack_trace', 'confidence'=>0.5, 'rationale'=>'call_frames',
                'evidence_span'=>['field'=>'header.missing', 'startByte'=>0, 'endByte'=>3, 'quote'=>'PHP']],
        ]])), self::input(), $diagnostic);
        // The first two cite evidence that fails a check; the third names a field the response does not have.
        self::assertSame([], $result);
        self::assertSame('evidence_filtered', $diagnostic);
    }

    public function testSchemaErrorsAloneStayInvalidOutput(): void
    {
        $this->expectException(\DomainException::class);
        ErrorLeadEvidence::validate(self::decode(json_encode(['findings'=>[
            ['category'=>'not_a_category', 'confidence'=>0.9, 'rationale'=>'x', 'evidence_span'=>['field'=>'html', 'startByte'=>0, 'endByte'=>3, 'quote'=>'<p>']],
            ['category'=>'path_disclosure', 'confidence'=>'high', 'rationale'=>'filesystem_path', 'evidence_span'=>['field'=>'html', 'startByte'=>0, 'endByte'=>3, 'quote'=>'<p>']],
            ['category'=>'path_disclosure', 'confidence'=>0.5, 'rationale'=>'filesystem_path'],
        ]])), self::input());
    }

    public function testValidItemsSurviveNextToFilteredOnes(): void
    {
        $result = ErrorLeadEvidence::validate(self::decode(json_encode(['findings'=>[
            ['category'=>'stack_trace', 'confidence'=>0.9, 'rationale'=>'call_frames', 'evidence_span'=>['field'=>'html', 'startByte'=>0, 'endByte'=>3, 'quote'=>'<p>x</p>']],
            ['category'=>'path_disclosure', 'confidence'=>0.9, 'rationale'=>'filesystem_path', 'evidence_span'=>['field'=>'html', 'startByte'=>0, 'endByte'=>3, 'quote'=>'/var/www/app/index.php']],
        ]])), self::input(), $diagnostic);
        self::assertSame(['/var/www/app/index.php'], array_map(static fn (array $r): string => $r['evidence_span']['quote'], $result));
        self::assertNull($diagnostic);
    }

    public function testVersionWithDigitsInHeaderIsKept(): void
    {
        $result = ErrorLeadEvidence::validate(self::decode('{"findings":[{"category":"version_disclosure","confidence":0.9,"rationale":"version_label",'
            .'"evidence_span":{"field":"header.x-powered-by","startByte":0,"endByte":12,"quote":"PHP/8.1.2"}}]}'), self::input());
        self::assertSame(['field'=>'header.x-powered-by', 'startByte'=>0, 'endByte'=>9, 'quote'=>'PHP/8.1.2'], $result[0]['evidence_span']);
    }

    public function testMissingFindingsListIsInvalid(): void
    {
        $this->expectException(\DomainException::class);
        ErrorLeadEvidence::validate(self::decode('{"result":[]}'), self::input());
    }

    public function testPathDisclosureNeedsAnAbsoluteFilesystemPath(): void
    {
        $html = 'see .cz/rezervace/times.php</b> and inc/header.php or https://example.org/a/b and D:\WEB\site\x.php';
        $input = ['response'=>['html'=>$html], 'credentialLabels'=>[], 'inputEchoes'=>[]];
        $item = static fn (string $quote): array => ['category'=>'path_disclosure', 'confidence'=>0.9, 'rationale'=>'filesystem_path',
            'evidence_span'=>['field'=>'html', 'startByte'=>0, 'endByte'=>1, 'quote'=>$quote]];
        $result = ErrorLeadEvidence::validate(self::decode(json_encode(['findings'=>[
            $item('.cz/rezervace/times.php</b>'), $item('inc/header.php'), $item('https://example.org/a/b'), $item('D:\WEB\site\x.php'),
        ]])), $input);
        self::assertSame(['D:\WEB\site\x.php'], array_map(static fn (array $r): string => $r['evidence_span']['quote'], $result));
    }

    public function testEchoedInputAloneIsNoSqlInjectionEvidence(): void
    {
        $html = "<p>x' AND 1=1</p> You have an error in your SQL syntax near 'x' AND 1=1'";
        $echo = strpos($html, "x' AND 1=1");
        $input = ['response'=>['html'=>$html], 'credentialLabels'=>[], 'inputEchoes'=>[[$echo, $echo + 10]]];
        $item = static fn (string $quote): array => ['category'=>'sql_injection', 'confidence'=>0.8, 'rationale'=>'input_in_query_diagnostic',
            'evidence_span'=>['field'=>'html', 'startByte'=>0, 'endByte'=>1, 'quote'=>$quote]];
        $result = ErrorLeadEvidence::validate(self::decode(json_encode(['findings'=>[
            $item("x' AND 1=1"), $item('You have an error in your SQL syntax'),
        ]])), $input);
        self::assertSame(['You have an error in your SQL syntax'], array_map(static fn (array $r): string => $r['evidence_span']['quote'], $result));
    }

    public function testInstructionAsksForExactQuotesInsteadOfCountedOffsets(): void
    {
        self::assertStringContainsString('approximate UTF-8 byte offsets', ErrorLeadEvidence::instruction());
        self::assertStringContainsString('no other keys', ErrorLeadEvidence::instruction());
    }

    public function testOversizedHtmlIsWindowedAroundCribrumSpansAndQuotesMapBack(): void
    {
        $html = str_repeat('a', 5000).'Warning: x in /srv/app/a.php on line 4'.str_repeat('b', 5000).'Notice: y in /srv/app/b.php on line 9'.str_repeat('c', 5000);
        $first = strpos($html, 'Warning');
        $second = strpos($html, 'Notice');
        $input = ['response'=>['html'=>$html, 'header.server'=>'Apache/2.4.1'], 'credentialLabels'=>[], 'inputEchoes'=>[],
            'cribrumSpans'=>[[$first, $first + 7], [$second, $second + 6]]];
        $size = static fn (array $candidate): int => strlen(json_encode($candidate, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        self::assertSame($input, ErrorLeadEvidence::fit($input, 100000, $size));
        $fitted = ErrorLeadEvidence::fit($input, 3000, $size);
        self::assertNotNull($fitted);
        self::assertLessThanOrEqual(3000, $size($fitted));
        self::assertCount(2, $fitted['htmlSegments']);
        foreach ($fitted['htmlSegments'] as [$excerpt, $origin, $length]) {
            self::assertSame(substr($html, $origin, $length), substr($fitted['response']['html'], $excerpt, $length));
        }

        $item = static fn (string $quote, int $start): array => ['category'=>'path_disclosure', 'confidence'=>0.9, 'rationale'=>'filesystem_path',
            'evidence_span'=>['field'=>'html', 'startByte'=>$start, 'endByte'=>$start + 1, 'quote'=>$quote]];
        $result = ErrorLeadEvidence::validate(json_decode(json_encode(['findings'=>[
            $item('/srv/app/b.php', $second),          // original offset as hint
            $item('/srv/app/a.php', 0),                // no useful hint
            $item("bbb\n[…]\nccc", 0),                 // crosses a window boundary
        ]])), $fitted);
        self::assertSame([
            ['field'=>'html', 'startByte'=>strpos($html, '/srv/app/b.php'), 'endByte'=>strpos($html, '/srv/app/b.php') + 14, 'quote'=>'/srv/app/b.php'],
            ['field'=>'html', 'startByte'=>strpos($html, '/srv/app/a.php'), 'endByte'=>strpos($html, '/srv/app/a.php') + 14, 'quote'=>'/srv/app/a.php'],
        ], array_column($result, 'evidence_span'));
    }

    public function testWindowingFallsBackToVisibleDiagnosticsAndRefusesImpossibleLimits(): void
    {
        $html = str_repeat('x', 20000).'Fatal error: boom in /srv/a.php on line 2'.str_repeat('y', 20000);
        $input = ['response'=>['html'=>$html], 'credentialLabels'=>[], 'inputEchoes'=>[], 'cribrumSpans'=>[]];
        $size = static fn (array $candidate): int => strlen(json_encode($candidate, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $fitted = ErrorLeadEvidence::fit($input, 4096, $size);
        self::assertStringContainsString('Fatal error: boom in /srv/a.php on line 2', $fitted['response']['html']);
        self::assertNull(ErrorLeadEvidence::fit($input, 200, $size));
        self::assertNull(ErrorLeadEvidence::fit(['response'=>['dom'=>$html]] + $input, 4096, $size));
    }

    public function testMarkupAttributesAreNoEvidence(): void
    {
        $html = '<div id="frame-1"><pre class="language-php highlightable-code scrollbar-hidden"><div id="frame-1" data-frame="1">#0 /var/www/app/Kernel.php(42): App\Kernel->handle()</div>'
            .'<p>APP_DEBUG is enabled</p><span style="color:red">x</span></pre>';
        $input = ['response'=>['html'=>$html, 'header.x-debug-token'=>'abc123'], 'credentialLabels'=>[], 'inputEchoes'=>[]];
        $item = static fn (string $category, string $quote, string $field = 'html'): array => ['category'=>$category, 'confidence'=>0.8,
            'rationale'=>ErrorLeadEvidence::CATEGORIES[$category][1], 'evidence_span'=>['field'=>$field, 'startByte'=>0, 'endByte'=>1, 'quote'=>$quote]];
        $result = ErrorLeadEvidence::validate(json_decode(json_encode(['findings'=>[
            $item('debug_mode', 'class="language-php highlightable-code scrollbar-hidden"'),
            $item('stack_trace', 'id="frame-1"'),
            $item('stack_trace', '<div id="frame-1" data-frame="1">'),
            $item('stack_trace', '<div id="frame-1"'),
            $item('debug_mode', 'style="color:red"'),
            $item('stack_trace', '#0 /var/www/app/Kernel.php(42): App\Kernel->handle()'),
            $item('debug_mode', 'APP_DEBUG is enabled'),
            $item('debug_mode', 'abc123', 'header.x-debug-token'),
        ]])), $input);
        self::assertSame(['#0 /var/www/app/Kernel.php(42): App\Kernel->handle()', 'APP_DEBUG is enabled', 'abc123'],
            array_map(static fn (array $r): string => $r['evidence_span']['quote'], $result));
    }

    public function testStackTraceNeedsAFrameNotJustAWord(): void
    {
        $html = '<h2>Frames</h2><p>at com.example.Reader.read(Reader.java:22)</p>';
        $input = ['response'=>['html'=>$html], 'credentialLabels'=>[], 'inputEchoes'=>[]];
        $item = static fn (string $quote): array => ['category'=>'stack_trace', 'confidence'=>0.8, 'rationale'=>'call_frames',
            'evidence_span'=>['field'=>'html', 'startByte'=>0, 'endByte'=>1, 'quote'=>$quote]];
        $result = ErrorLeadEvidence::validate(json_decode(json_encode(['findings'=>[$item('Frames'), $item('at com.example.Reader.read(Reader.java:22)')]])), $input);
        self::assertSame(['at com.example.Reader.read(Reader.java:22)'], array_map(static fn (array $r): string => $r['evidence_span']['quote'], $result));
    }
}
