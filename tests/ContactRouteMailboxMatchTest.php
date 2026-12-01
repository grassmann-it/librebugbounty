<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\ContactRouteService;
use PHPUnit\Framework\TestCase;

final class ContactRouteMailboxMatchTest extends TestCase
{
    public function testLocalPartIsExactAndDomainIsCaseInsensitive(): void
    {
        $match = new \ReflectionMethod(ContactRouteService::class, 'sameMailbox');
        self::assertTrue($match->invoke(null, 'office@Unrelated.test', 'office@unrelated.test'));
        self::assertFalse($match->invoke(null, 'Office@unrelated.test', 'office@unrelated.test'));
        self::assertFalse($match->invoke(null, 'office@unrelated.test', 'office@other.test'));
    }
}
