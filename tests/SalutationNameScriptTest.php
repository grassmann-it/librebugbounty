<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\SalutationName;
use PHPUnit\Framework\TestCase;

final class SalutationNameScriptTest extends TestCase
{
    public function testNonLatinOperatorNamesFallBackToTheHost(): void
    {
        $names = new SalutationName('cms.org.cy', null, '/search', false);
        self::assertNull($names->name('Κυπριακή μαθηματική εταιρία', []));
        self::assertNull($names->name('Общество ООО', []));
        self::assertSame('Dear cms.org.cy team,', $names->team(['Κυπριακή μαθηματική εταιρία'], [], static fn (string $n): string => $n));
    }
}
