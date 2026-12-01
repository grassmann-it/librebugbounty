<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\EmailWritingBlocks;
use App\Service\ReportRoundAdapter;
use App\Service\ReportRoundService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReportRoundFunctionRuleTest extends TestCase
{
    #[DataProvider('prompts')]
    public function testOpeningUsesTheSameFunctionAndPathRuleAcrossPrompts(string $prompt): void
    {
        self::assertSame(1, substr_count($prompt, 'Use the path form by default'));
        self::assertStringContainsString('Betroffen ist der URL-Parameter „x“ unter „/pfad“.', $prompt);
        self::assertStringContainsString('The issue affects the URL parameter “x” under “/path”.', $prompt);
        self::assertStringContainsString('use the shortest supported generic path for the parameter', $prompt);
        self::assertStringContainsString('Keep fixed filenames such as hotel.html in the path.', $prompt);
        self::assertStringContainsString('only if the affected endpoint is shown to be the home page', $prompt);
        self::assertStringNotContainsString('page_kind', $prompt);

        self::assertStringContainsString('search requires a labelled search field, sort requires a visible sorting control, filter or select requires visible option labels', $prompt);
        self::assertStringContainsString('form requires a form with a labelled control', $prompt);
        self::assertStringContainsString('A form heading alone does not establish a labelled control', $prompt);
        self::assertStringContainsString('A function_hint alone never establishes a function', $prompt);
        self::assertStringNotContainsString('finding_analysis.function_hint', $prompt);
        self::assertStringContainsString('Always use the path form for function_evidence.kind=nav or anchor', $prompt);
        self::assertStringContainsString('Name pagination only when function_evidence.kind=pagination and the parameter name itself denotes a page number (page, p, pagina, seite, sida, sivu or an equivalent)', $prompt);
        self::assertStringContainsString('including a view switch or a page-size control labelled as pagination, use the path form', $prompt);
        self::assertStringContainsString('When naming a function at “/”, omit the location', $prompt);
        self::assertStringContainsString('“artikelen”, “Artikel” and “producten” mean products', $prompt);
    }

    public static function prompts(): iterable
    {
        foreach (['writer', 'revision', 'review'] as $kind) {
            $instruction = ReportRoundAdapter::instruction($kind);
            yield $kind => [ReportRoundAdapter::withFindingAnalysis($instruction, $kind, true)];
            yield $kind.' with legacy context' => [ReportRoundAdapter::withFindingAnalysis($instruction, $kind, true, false)];
        }

        yield 'full review' => [ReportRoundAdapter::disclosureReviewInstruction()];
        yield 'full review with legacy context' => [ReportRoundAdapter::disclosureReviewInstruction(false)];
        yield 'writer with blocks' => [ReportRoundAdapter::withFindingAnalysis(ReportRoundAdapter::instruction('writer'), 'writer', true)
            .EmailWritingBlocks::WRITER_INSTRUCTION];
    }

    public function testMissingEndpointDoesNotImplyAHomePage(): void
    {
        $input = ReportRoundService::modelInput(['language' => 'en', 'selected_findings' => [],
            'finding_analysis' => ['parameter' => ['q']], 'technical' => '']);
        self::assertSame('search', $input['finding_analysis']['function_hint']);
        self::assertArrayNotHasKey('parameter_location', $input['finding_analysis']);
    }

    #[DataProvider('paths')]
    public function testModelInputUsesTheShortPath(string $endpoint, string $expected): void
    {
        $input = ReportRoundService::modelInput(['language' => 'en', 'selected_findings' => [],
            'finding_analysis' => ['endpoint' => 'booking.invalid'.$endpoint, 'parameter' => ['q']], 'technical' => '']);
        self::assertSame($expected, $input['finding_analysis']['parameter_location']);
    }

    public function testPageKindStaysOutOfWriterAndReviewInputs(): void
    {
        $analysis = ['endpoint' => 'booking.invalid/4711-seeblick.html', 'parameter' => ['q'], 'page_kind' => 'content'];
        $basis = ['language' => 'en', 'selected_findings' => [], 'finding_analysis' => $analysis, 'member_analysis' => [$analysis]];
        foreach ([false, true] as $forReview) {
            $input = ReportRoundService::modelInput($basis, forReview: $forReview);
            self::assertArrayNotHasKey('page_kind', $input['finding_analysis']);
            self::assertArrayNotHasKey('parameter_location', $input['finding_analysis']);
            self::assertArrayNotHasKey('page_kind', $input['member_analysis'][0]);
        }
    }

    public static function paths(): iterable
    {
        yield 'fixed filename after a version directory' => ['/v2/reisen/hotel.html', '/v2/reisen/hotel.html'];
        yield 'long fixed path' => ['/reisen/unterkuenfte/buchungsinformationen/hotel.html', '/reisen/unterkuenfte/buchungsinformationen/hotel.html'];
        yield 'filename with a number in the stem' => ['/v2/reisen/Hotel2026.html', '/v2/reisen'];
        yield 'filename starting with a record number' => ['/reisen/4711-seeblick.html', '/reisen'];
        yield 'extensionless slug starting with a record number' => ['/reisen/4711-seeblick', '/reisen'];
        yield 'filename with a hyphenated record name' => ['/reisen/unterkuenfte/hotel-am-see.html', '/reisen/unterkuenfte'];
        yield 'record id before a filename' => ['/reisen/42/hotel.html', '/reisen'];
        yield 'record id as filename' => ['/reisen/42.html', '/reisen'];
        yield 'hexadecimal record id as filename' => ['/reisen/abcdefab.html', '/reisen'];
        yield 'record slug before a filename' => ['/reisen/mein-langer-beitrag-zum-thema/details.html', '/reisen'];
    }
}
