<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\DisclosureStageQueue;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class OperatorFixClassificationTest extends TestCase
{
    #[TestWith([['B3', 'B8'], 'Adjust the salutation. The previous audit mentioned "B1".', false])]
    #[TestWith([['B3'], 'B1: Previous audit label', true])]
    #[TestWith([['B3'], "B3 – Anrede\n\nB2\nCheck the scope.", true])]
    #[TestWith([['B1'], 'B3 – Anrede', true])]
    #[TestWith([['B4', 'B2'], 'Correct the path.', true])]
    #[TestWith([[], 'B7 – Sprache', true])]
    #[TestWith([[], 'B3 – Anrede', false])]
    #[TestWith([[], "B3 – Anrede\nB1: Empfänger", true])]
    #[TestWith([[], "B1\nConfirm the recipient.", true])]
    #[TestWith([[], "B3: Salutation\r\n  B2 Check the scope.", true])]
    #[TestWith([[], 'B7', true])]
    #[TestWith([[], "['B1'", true])]
    #[TestWith([[], "['B3', 'B2']", true])]
    #[TestWith([[], '"B1: Empfänger" is already addressed. Clarify the wording.', false])]
    #[TestWith([[], 'Clarify the phrase "B7 – Sprache" in the body.', false])]
    #[TestWith([[], 'The previous audit listed B2 as a blocker.', false])]
    #[TestWith([[], 'B12: Correct the wording.', false])]
    #[TestWith([[], 'B1-compatible wording.', false])]
    public function testOperatorFixRequired(array $blockers, string $hint, bool $expected): void
    {
        self::assertSame($expected, DisclosureStageQueue::operatorFixRequired($hint, $blockers));
    }
}
