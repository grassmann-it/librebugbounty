<?php

declare(strict_types=1);

namespace App\Tests\Cribrum;

use App\Cribrum\CribrumClassifier;
use App\Cribrum\Detector\ReflectedSqlQuery;
use App\Cribrum\ObservationInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReflectedSqlQueryTest extends TestCase
{
    private const URL = 'https://fixture.invalid/?q=fixture-term';

    #[DataProvider('fragments')]
    public function testRecognizesSqlOnlyWithInputInsideTheFragment(string $fragment): void
    {
        self::assertSame('text', ReflectedSqlQuery::representation(null, $fragment, self::URL, null));
        self::assertSame('raw', ReflectedSqlQuery::representation('<div>'.htmlspecialchars($fragment).'</div>', null, self::URL, null));
        self::assertNull(ReflectedSqlQuery::representation(null, $fragment, 'https://fixture.invalid/?q=other-term', null));
    }

    public static function fragments(): iterable
    {
        yield 'projection' => ["SELECT 'fixture-term', records.id FROM fixture.records"];
        yield 'qualified LIKE' => ["WHERE (records.title LIKE '%fixture-term%' OR records.label LIKE '%fixture-term%')"];
        yield 'union' => ["UNION ALL SELECT records.id, 'fixture-term'"];
        yield 'grouping' => ["GROUP BY records.id, 'fixture-term'"];
        yield 'ordering expression' => ["ORDER BY CASE WHEN records.title = 'fixture-term' THEN 1 ELSE 2 END"];
        yield 'multiline query' => ["SELECT records.id FROM fixture.records\nWHERE records.title LIKE '%fixture-term%'\nGROUP BY records.id ORDER BY records.id"];
    }

    public function testRecognizesTheRecordedMarkupInputWithAndWithoutEntities(): void
    {
        $input = '<span>fixture-term</span>';
        $fragment = "WHERE records.title LIKE '%$input%'";
        foreach ([$fragment, htmlspecialchars($fragment)] as $body) {
            self::assertSame('raw', ReflectedSqlQuery::representation('<div>'.$body.'</div>', null, 'https://fixture.invalid/', $input));
        }
        self::assertSame('text', ReflectedSqlQuery::representation(null, 'WHERE records.title LIKE &apos;%fixture-term%&apos;', self::URL, null));
    }

    public function testIgnoresProseExamplesAndQueryTextSuppliedEntirelyByTheRequest(): void
    {
        $static = "WHERE records.title LIKE '%static-example%'";
        $bound = "WHERE records.title LIKE '%fixture-term%'";
        foreach ([
            '<p>Select from our range for fixture-term.</p>',
            '<code>'.$static.'</code><p>Search: fixture-term</p>',
            "<pre>WHERE records.title LIKE '</pre><p>fixture-term</p><pre>'</pre>",
            '<script>const sample = '.json_encode($bound).';</script>',
            '<template>'.$bound.'</template>',
            '<!-- '.$bound.' -->',
            '<p title="'.$bound.'">Example</p>',
            '<div>'.str_replace('fixture-term', 'prefix-fixture-term-suffix', $bound).'</div>',
        ] as $html) {
            self::assertNull(ReflectedSqlQuery::representation($html, strip_tags($html), self::URL, null));
        }
        self::assertNull(ReflectedSqlQuery::representation(null, $bound, 'https://fixture.invalid/?q='.rawurlencode($bound).'&label=fixture-term', null));
        self::assertSame('raw', ReflectedSqlQuery::representation('<code>'.$bound.'</code>', null, self::URL, null));
    }

    #[DataProvider('encodedFragments')]
    public function testMatchesNormalizedRequestValues(string $body, string $input): void
    {
        $url = 'https://fixture.invalid/?q='.rawurlencode($input);
        self::assertSame('raw', ReflectedSqlQuery::representation('<div>'.$body.'</div>', null, $url, null));
        self::assertSame('text', ReflectedSqlQuery::representation(null, $body, $url, null));
        self::assertNull(ReflectedSqlQuery::representation('<div>'.$body.'</div>', null, 'https://fixture.invalid/?q=unrelated', null));
    }

    public static function encodedFragments(): iterable
    {
        yield 'mixed URL and HTML encoding' => [
            "WHERE records.title LIKE '%&apos;%22fixture%2Dterm&apos;%'",
            "'\"fixture-term'",
        ];
        yield 'encoded value supplied by transport' => [
            'WHERE records.title = &quot;fixture-term&quot;',
            '%66ixture%2Dterm',
        ];
        yield 'backslash escapes and truncated value' => [
            <<<'SQL'
            WHERE ((records.title LIKE '%\'\"&lt;strong%')
            SQL,
            '\'"<strong>fixture-term</strong>',
        ];
        yield 'SQL doubled quotes' => [
            "WHERE records.title LIKE '%start''fixture-end%'",
            "start'fixture-end suffix",
        ];
    }

    public function testPartialValueMustHaveAtLeastEightCharacters(): void
    {
        $input = 'prefix-é é é é-suffix';
        $short = "WHERE records.title = 'é é é é'";
        $long = "WHERE records.title = 'é é é é-'";
        self::assertNull(ReflectedSqlQuery::representation(null, $short, 'https://fixture.invalid/', $input));
        self::assertSame('text', ReflectedSqlQuery::representation(null, $long, 'https://fixture.invalid/', $input));
    }

    public function testTextFallbackRequiresThePartialValueToBelongToASelectStatement(): void
    {
        $raw = '<p>Incomplete source</p>';
        $input = 'prefix-fixture-value-suffix';
        $sql = "SELECT id FROM records WHERE title = 'fixture-value'";
        self::assertSame('text', ReflectedSqlQuery::representation($raw, $sql, 'https://fixture.invalid/', $input));
        self::assertNull(ReflectedSqlQuery::representation($raw, str_replace(' WHERE', '; WHERE', $sql), 'https://fixture.invalid/', $input));
    }

    public function testRecognizesRequestBoundSqlInDebugCarriers(): void
    {
        $input = '\'"<strong>fixture-value</strong>';
        $query = "SELECT * FROM records WHERE title LIKE '%&apos;&quot;&lt;strong%'";
        foreach ([
            '<!-- '.$query.' -->',
            '<input type="hidden" value="'.$query.'" />',
            '<pre>Database Error; SQL: '.$query.'; Error: Syntax error</pre>',
        ] as $html) {
            self::assertSame('raw', ReflectedSqlQuery::representation($html, '', 'https://fixture.invalid/', $input));
            self::assertNull(ReflectedSqlQuery::representation($html, '', 'https://fixture.invalid/', 'other fixture'));
        }
        self::assertNull(ReflectedSqlQuery::representation('<a href="'.$query.'">Help</a>', '', 'https://fixture.invalid/', $input));
    }

    public function testCanBindAStatementToItsDiagnosticParameterDump(): void
    {
        $url = 'https://fixture.invalid/?q=fixture-term';
        $statement = '<pre>Error for Statement "SELECT id FROM records WHERE title = ?" with ParamValues: ';
        self::assertSame('raw', ReflectedSqlQuery::representation($statement."0='fixture-term']</pre>", '', $url, null));
        self::assertNull(ReflectedSqlQuery::representation($statement."0='other-term']</pre><p>fixture-term</p>", '', $url, null));
    }

    public function testDebugDumpCanBindAnExactStrippedValueToTheFullRequestField(): void
    {
        $input = "mark'<span data-label=\"fixture\"></span>";
        $dump = "<pre>Array (\n    [input] => $input\n    [sql] => SELECT id FROM records WHERE title LIKE '%mark&apos;%'\n)</pre>";
        self::assertSame('raw', ReflectedSqlQuery::representation($dump, '', 'https://fixture.invalid/', $input));
        self::assertNull(ReflectedSqlQuery::representation(str_replace($input, 'other', $dump), '', 'https://fixture.invalid/', $input));
    }

    public function testClassificationAddsAReviewHintWithoutASqlInjectionClaim(): void
    {
        $input = ObservationInput::fromArray([
            'url' => self::URL, 'httpStatus' => 200,
            'rawHtml' => "<div>WHERE records.title LIKE '%fixture-term%'</div>",
        ]);
        $result = (new CribrumClassifier('/nonexistent'))->classify($input)->toArray();

        $hints = array_filter($result['signals'], static fn (array $signal): bool =>
            ($signal['kind'] ?? null) === ReflectedSqlQuery::REVIEW_HINT_KIND);
        self::assertCount(1, $hints);
        self::assertSame('internal_information_exposed', reset($hints)['code']);
        self::assertStringNotContainsString('fixture-term', json_encode($hints, JSON_THROW_ON_ERROR));
        self::assertNotContains('sql_injection', array_column($result['suggestions'], 'claim'));
    }
}
