<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\DisclosureGrouping;
use PHPUnit\Framework\TestCase;

final class PlatformAttributionNordicTest extends TestCase
{
    /** @return iterable<string, array{string, bool, 2?: string, 3?: string, 4?: string}> */
    public static function footers(): iterable
    {
        yield 'swedish provided by' => ['Hemsidan tillhandahålls av platform.example', true];
        yield 'swedish runs' => ['Webbplatsen drivs av platform.example', true];
        yield 'norwegian' => ['Nettsiden driftes av platform.example', true];
        yield 'danish' => ['Hjemmesiden leveres af platform.example', true];
        yield 'english still works' => ['Website powered by platform.example', true];
        yield 'joined footer block' => ['Sitemap | RSS Hemsidan tillhandahålls av platform.example', true];
        yield 'joined footer containing cookies' => ['Information om cookies | Sitemap | RSS Hemsidan tillhandahålls av Molnkontoret.example',
            true, '', 'molnkontoret.example', 'Hemsidan tillhandahålls av Molnkontoret.example'];
        yield 'other services in separate footer segments' => ["Cookie settings · Reviews • Sitemap\nWebsite powered by platform.example", true];
        yield 'checkout in another segment of the same block' => ["Cookie settings · Checkout • Sitemap\nWebsite powered by platform.example", false];
        yield 'payment processor after middle dot' => ['Zahlungsabwicklung · Plattform: pay.example', false, '', 'pay.example'];
        yield 'payment processor after bullet' => ['Zahlungsabwicklung • Plattform: pay.example', false, '', 'pay.example'];
        yield 'payment processor in the same segment' => ['Zahlungsabwicklung. Plattform: pay.example', false, '', 'pay.example'];
        yield 'unrelated swedish text' => ['Vi levererar platform.example till kunder', false];
        yield 'unqualified footer' => ['Powered by platform.example', false];
        yield 'website in another sentence' => ['This is our website. Provided by platform.example', false];
        yield 'payment processor under German heading' => ['Powered by pay.example', false, 'Zahlungsabwicklung', 'pay.example'];
        yield 'explicit attribution under German payment heading' => ['Sitemap | Platform provided by pay.example', false, 'Zahlungsabwicklung', 'pay.example'];
        foreach (['Zahlung', 'Payment processing', 'Checkout', 'Kasse', 'Versand', 'Shipping', 'Hosting', 'Paiement', 'Betaling', 'Betalning', 'Maksu'] as $heading) {
            yield $heading => ['Shop powered by platform.example', false, $heading];
            yield $heading.' in another segment' => [$heading.' | Shop powered by platform.example', false];
        }
        foreach (['Cookie consent', 'Analytics', 'Tracking', 'Reviews'] as $label) {
            yield $label.' heading' => ['Shop powered by platform.example', true, $label];
            yield $label.' in same segment' => [$label.'. Shop powered by platform.example', false];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('footers')]
    public function testNordicPlatformFooters(string $quote, bool $expected, string $heading = '', string $domain = 'platform.example',
        ?string $excerpt = null): void
    {
        $method = new \ReflectionMethod(DisclosureGrouping::class, 'platformAttribution');
        $result = $method->invoke(null, ['blocks' => [$quote], 'blockHeadings' => [$quote=>[$heading]], 'footerBlocks' => [$quote=>true]], $domain);
        self::assertSame($expected, $result !== null, $quote);
        if ($excerpt !== null) {
            self::assertSame($quote, $result['quote']);
            self::assertSame($excerpt, $result['excerpt']);
            self::assertSame('Molnkontoret', $result['name']);
        }
    }
}
