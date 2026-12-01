<?php

declare(strict_types=1);

namespace App\Tests\Cribrum;

use App\Cribrum\CribrumClassifier;
use App\Cribrum\Detector\DatabaseErrorText;
use App\Cribrum\ObservationInput;
use App\Cribrum\Taxonomy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseErrorReviewCoverageTest extends TestCase
{
    #[DataProvider('responses')]
    public function testRoutesDatabaseErrorsToReview(string $body, int $status, bool $sqlError): void
    {
        $input = new ObservationInput('https://example.invalid/', $body, null, 'text/html', $status, null, null, null, false, null);
        $result = (new CribrumClassifier('/nonexistent'))->classify($input);

        $hints = array_values(array_filter($result->signals, static fn (array $signal): bool =>
            ($signal['kind'] ?? null) === DatabaseErrorText::REVIEW_HINT_KIND));
        self::assertSame($sqlError ? ['sql_error_observed'] : [], array_column($hints, 'code'));
        self::assertNotContains(Taxonomy::SQL_INJECTION, array_column($result->suggestions, 'claim'));
    }

    public function testSqlReviewAndNativeDialogCanCoexist(): void
    {
        $input = new ObservationInput(
            'https://example.invalid/',
            '<p>Microsoft OLE DB Provider for SQL Server: Incorrect syntax near &#039;token&#039;.</p>',
            null,
            'text/html',
            200,
            null,
            null,
            'fixture-marker',
            true,
            'fixture-marker',
        );
        $result = (new CribrumClassifier('/nonexistent'))->classify($input);

        self::assertContains(Taxonomy::XSS, array_column($result->suggestions, 'claim'));
        self::assertContains(DatabaseErrorText::REVIEW_HINT_KIND, array_column($result->signals, 'kind'));
    }

    public function testBareEnglishSyntaxSentenceIsNoDatabaseHint(): void
    {
        foreach (['<p>Incorrect syntax near &#039;token&#039;.</p>', '<div class="waf">Request blocked. Incorrect syntax near "value".</div>'] as $html) {
            $result = (new CribrumClassifier('/nonexistent'))->classify(new ObservationInput('https://example.invalid/', $html, null, 'text/html', 400, null, null, 'fixture-marker', false, 'fixture-marker'));
            self::assertNotContains(DatabaseErrorText::REVIEW_HINT_KIND, array_column($result->signals, 'kind'));
        }
    }

    public function testDomOnlyInputWithoutRawHtmlClassifies(): void
    {
        $result = (new CribrumClassifier('/nonexistent'))->classify(new ObservationInput('https://example.invalid/', null, 'Plain page text', 'text/html', 200, null, null, 'fixture-marker', false, 'fixture-marker'));
        self::assertNotContains(DatabaseErrorText::REVIEW_HINT_KIND, array_column($result->signals, 'kind'));
    }

    public static function responses(): iterable
    {
        $responses = json_decode(file_get_contents(__DIR__.'/Fixtures/database-error-review-misses.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($responses as $response) {
            yield $response['name'] => [$response['body'], $response['status'], $response['sqlError']];
        }
    }
}
