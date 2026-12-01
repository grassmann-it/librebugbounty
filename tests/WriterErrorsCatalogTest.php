<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\EmailLint\EmailBlockLint;
use App\Service\WriterRules;
use PHPUnit\Framework\TestCase;

final class WriterErrorsCatalogTest extends TestCase
{
    public function testEveryLintRuleResolvesToTheCuratedAuditCatalog(): void
    {
        self::assertSame(['ORT', 'SLUG', 'WURZEL', 'BELEG', 'UMFANG', 'VAGE', 'FORMULAR', 'ANREDE', 'ROLLE',
            'PERSPEKTIVE', 'SPRACHE', 'HINWEIS', 'ABDECKUNG', 'PLATTFORM', 'SAMMELZIEL'], array_keys(WriterRules::CHECKS));
        foreach (EmailBlockLint::RULES as $rule) {
            $id = WriterRules::checkId($rule);
            self::assertArrayHasKey($id, WriterRules::CHECKS);
            [$owner, $positiveRule] = WriterRules::CHECKS[$id];
            self::assertContains($owner, ['basis', 'contact', 'bundle', 'renderer', 'writer']);
            self::assertNotSame('', $positiveRule);
        }
        self::assertSame('FORMULAR', WriterRules::checkId('FORMULAR'));
        self::assertNull(WriterRules::checkId('unclassified'));
    }
}
