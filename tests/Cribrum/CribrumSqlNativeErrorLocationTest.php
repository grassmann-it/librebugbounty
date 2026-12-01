<?php

declare(strict_types=1);

namespace App\Tests\Cribrum;

use App\Cribrum\CribrumClassifier;
use App\Cribrum\ObservationInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CribrumSqlNativeErrorLocationTest extends TestCase
{
    #[DataProvider('diagnostics')]
    public function testDiagnosesOnlyRequestBoundSyntax(string $query, string $body, bool $suspected): void
    {
        $raw = '<p>'.$body.'</p>';
        $input = ObservationInput::fromArray([
            'url' => 'https://fixture.test/?'.$query,
            'rawHtml' => $raw,
            'httpStatus' => 500,
        ]);
        $claims = array_column((new CribrumClassifier('/nonexistent'))->classify($input)->toArray()['suggestions'], null, 'claim');
        self::assertSame('observed', $claims['error_disclosure']['state'] ?? null);
        if (!$suspected) {
            self::assertArrayNotHasKey('sql_injection', $claims);

            return;
        }
        self::assertSame('suspected', $claims['sql_injection']['state'] ?? null);
        $spans = $claims['sql_injection']['spans'];
        self::assertNotEmpty($spans);
        foreach ($spans as $span) {
            self::assertSame('raw', $span['representation']);
            self::assertSame($span['excerpt'], mb_substr($raw, $span['start'], $span['length'], 'UTF-8'));
        }
    }

    public static function diagnostics(): iterable
    {
        $mysql = 'You have an error in your SQL syntax; check the manual that corresponds to your MariaDB server version for the right syntax to use';
        $query = 'item=%27sampletoken';
        $retained = "'sampletoken1234567890abcdefghijklmnopqrst";
        $fixedWidth = str_pad($retained.' ORDER BY sample_column', 80, ' ');
        yield 'MySQL retained part' => [$query, $mysql.' near &apos;sampletoken&apos; at line 1', true];
        yield 'MySQL fixed-width native excerpt' => [
            'item='.rawurlencode('++'.$retained), $mysql.' near &apos;'.htmlspecialchars($fixedWidth, ENT_QUOTES).'&apos; at line 1', true,
        ];
        yield 'mysqli syntax with entity' => [$query, 'Warning: mysqli_query(): '.$mysql.' near &apos;&apos;sampletoken&apos; at line 1 in /srv/public.php on line 17', true];
        yield 'PDO and ORM wrapper' => [$query, 'Uncaught Doctrine\\DBAL\\Exception\\SyntaxErrorException: SQLSTATE[42000]: Syntax error or access violation: 1064 '.$mysql.' near &apos;sampletoken&apos; at line 1', true];
        yield 'PostgreSQL syntax' => [$query, 'ERROR: syntax error at or near "sampletoken"', true];
        yield 'MSSQL syntax' => [$query, 'Incorrect syntax near &apos;sampletoken&apos;.', true];
        yield 'SQLite syntax' => [$query, 'near "sampletoken": syntax error', true];
        yield 'quote-only at native location' => ['item=%27', 'near "&apos;": syntax error', true];
        yield 'plain request' => ['item=sampletoken', 'near "sampletoken": syntax error', false];
        yield 'SQLSTATE numeric value' => [$query, 'SQLSTATE[2201X]: Invalid row count in result offset clause: 7 ERROR: OFFSET must not be negative', false];
        yield 'Oracle without retained value' => [$query, 'SQLSTATE[HY000]: ORA-01756: quoted string not properly terminated', false];
        yield 'duplicate parameter' => [$query.'&item=another', 'near "sampletoken": syntax error', false];
        yield 'unrelated near fragment' => [$query, $mysql.' near &apos;another_token&apos; at line 1', false];
        yield 'no fragment' => [$query, 'Unclosed quotation mark', false];
        yield 'non-syntax mysqli follow-on' => [$query, 'Warning: mysqli_fetch_assoc() expects parameter 1 to be mysqli_result, bool given in /srv/public.php on line 17', false];
        yield 'generic PHP undefined value' => [$query, 'Warning: Undefined array key "item" in /srv/public.php on line 17', false];
    }
}
