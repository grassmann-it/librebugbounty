<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\EmailLint\EmailBlockLint;
use App\Service\EmailPreparationService;
use App\Service\EmailWritingProfileImport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GenericWritingProfileSeedTest extends TestCase
{
    #[DataProvider('cases')]
    public function testSeedEmailPassesLintWithAnOriginalAndWithoutASender(int $index, string $language,
        string $host, string $code, string $parameter, bool $thirdParty, string $proofPlaceholder): void
    {
        $seed = json_decode(file_get_contents(EmailWritingProfileImport::GENERIC_PROFILE), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(4, $seed['examples']);
        [$header, $body] = explode("\n\n", $seed['examples'][$index]['text'], 2);
        $prefix = $language === 'de' ? 'Betreff: ' : 'Subject: ';
        self::assertStringStartsWith($prefix, $header);
        $subject = substr($header, strlen($prefix));

        $original = 'https://'.$host.'/sample?'.$parameter.'=fixture%20value';
        self::assertSame(1, preg_match('/^'.preg_quote($proofPlaceholder, '/').'$/m', $body));
        $paragraphs = explode("\n\n", $body);
        $sentences = explode('. ', $paragraphs[1]);
        $opening = end($sentences);
        $context = [
            'host' => $host, 'components' => EmailPreparationService::selectedFindings([$code]),
            'parameters' => [$parameter], 'originals' => [$original], 'thirdParty' => $thirdParty, 'opening' => $opening,
        ];
        $lint = new EmailBlockLint();
        $draft = ['subject' => $subject, 'language' => $language, 'body' => $body];
        self::assertSame(['P01'], array_column($lint->inspect($draft, $context), 'rule'));

        $body = str_replace($proofPlaceholder, $original, $body);
        $body = rtrim(str_replace(['[Absender]', '[Sender]'], '', $body));
        self::assertDoesNotMatchRegularExpression('/\[(?:Original(?:nachweis| evidence)|Absender|Sender)\b/u', $body);
        $draft['body'] = $body;
        self::assertSame([], $lint->inspect($draft, $context));
    }

    public static function cases(): iterable
    {
        yield 'German XSS, direct' => [0, 'de', 'atlas.example', 'xss_confirmed', 'q', false, '[Originalnachweis A]'];
        yield 'English suspected SQL injection, direct' => [1, 'en', 'birch.example', 'sqli_suspected', 'ref', false, '[Original evidence B]'];
        yield 'German suspected SQL injection, service partner' => [2, 'de', 'lumen.example', 'sqli_suspected', 'ort', true, '[Originalnachweis C]'];
        yield 'English XSS, service partner' => [3, 'en', 'orchard.example', 'xss_confirmed', 'caption', true, '[Original evidence D]'];
    }
}
