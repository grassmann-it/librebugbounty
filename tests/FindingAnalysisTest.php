<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\FindingAnalysis;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FindingAnalysisTest extends TestCase
{
    #[DataProvider('locations')]
    public function testFeatureAndLocationUseOnlyPathAndParameterNames(
        string $url,
        ?string $feature,
        ?string $endpoint,
        ?array $parameters,
    ): void {
        $analysis = (new FindingAnalysis())->analyze($url, 'unclassified', []);
        $fields = $analysis['fields'];
        self::assertSame($feature, $fields['feature']['value']);
        self::assertSame($endpoint, $fields['endpoint']['value']);
        self::assertSame($parameters, $fields['parameter']['value']);
        self::assertNull($fields['finding_type']['value']);
        self::assertNull($fields['status']['value']);
        self::assertNull($fields['impact']['value']);
        self::assertNull($fields['fix']['value']);
        self::assertStringNotContainsString('private-value', json_encode($analysis, JSON_THROW_ON_ERROR));
    }

    public static function locations(): iterable
    {
        yield 'WordPress search' => ['https://example.org/?s=private-value', 'Suchfunktion', 'example.org/', ['s']];
        yield 'Search route' => ['https://example.org/search?q=private-value#private-value', 'Suchfunktion', 'example.org/search', ['q']];
        yield 'Login parameter' => ['https://example.org/session?user=private-value', 'Anmeldung', 'example.org/session', ['user']];
        yield 'Multiple parameters' => ['https://example.org/search?q=private-value&page=2&q=again', 'Suchfunktion', 'example.org/search', ['q', 'page']];
        yield 'WordPress login' => ['https://example.org/wp-login.php', 'Anmeldung', 'example.org/wp-login.php', null];
        yield 'WordPress API' => ['https://example.org/wp-admin/admin-ajax.php', 'WordPress-Schnittstelle', 'example.org/wp-admin/admin-ajax.php', null];
        yield 'Contact form' => ['https://example.org/contact', 'Kontaktformular', 'example.org/contact', null];
        yield 'Newsletter' => ['https://example.org/newsletter', 'Newsletter', 'example.org/newsletter', null];
        yield 'Sorting' => ['https://example.org/catalog?order=private-value', 'Sortierung und Filter', 'example.org/catalog', ['order']];
        yield 'Pagination' => ['https://example.org/catalog?p=private-value', 'Paginierung', 'example.org/catalog', ['p']];
        yield 'Unknown feature' => ['https://example.org/catalog?id=private-value', null, 'example.org/catalog', ['id']];
        yield 'Ambiguous parameters' => ['https://example.org/?s=private-value&user=private-value', null, 'example.org/', ['s', 'user']];
        yield 'Unstructured path and name' => ['https://example.org/%3Cprivate-value%3E?%3Cprivate-value%3E=1&q=private-value', 'Suchfunktion', null, ['q']];
    }

    public function testGroupingNeedsOperatorAndMatchingLocationTypeAndContext(): void
    {
        $analyzer = new FindingAnalysis();
        $urls = [
            'a' => 'https://example.org/search?q=one',
            'b' => 'https://example.org/search?q=two',
            'c' => 'https://example.org/catalog?q=one',
            'd' => 'https://shop.example.org/search?q=one',
            'e' => 'https://example.org/search?q=one&page=1',
            'f' => 'http://example.org/search?q=one',
            'g' => 'https://example.org/search?q=one',
            'h' => 'https://example.org/search?q=one',
            'i' => 'https://example.org/search?q=one',
        ];
        $analyses = [];
        foreach ($urls as $id => $url) {
            $analyses[$id] = $analyzer->analyze($url, $id === 'g' ? 'sql_injection' : 'xss', []);
        }
        $analyses['h']['fields']['feature']['value'] = 'Produktsuche';
        $owners = array_fill_keys(array_keys($urls), 'owner-a');
        $owners['i'] = 'owner-b';
        self::assertSame([
            'operator:owner-a' => [['a', 'b'], ['c'], ['d'], ['e'], ['f'], ['g'], ['h']],
            'operator:owner-b' => [['i']],
        ], $analyzer->group($analyses, $owners));

        self::assertSame([
            'host:example.org' => [['a', 'b']],
            'host:shop.example.org' => [['d']],
        ], $analyzer->group(array_intersect_key($analyses, array_flip(['a', 'b', 'd']))));
    }
}
