<?php

declare(strict_types=1);

namespace App\Tests\Cribrum;

use App\Cribrum\Detector\DatabaseErrorText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseErrorTextTest extends TestCase
{
    #[DataProvider('diagnostics')]
    public function testDetectsRetainedResponseDiagnostics(string $diagnostic): void
    {
        self::assertSame('text', DatabaseErrorText::representation(null, $diagnostic));
        self::assertSame('raw', DatabaseErrorText::representation('<div>'.htmlspecialchars($diagnostic, ENT_QUOTES | ENT_HTML5, 'UTF-8').'</div>', ''));
    }

    public static function diagnostics(): iterable
    {
        yield 'MySQL' => ['1064: You have an error in your SQL syntax'];
        yield 'MariaDB' => ['MariaDB error 1064'];
        yield 'SQL syntax' => ['SQL syntax error'];
        yield 'MySQL warning' => ['Warning: mysql'];
        yield 'mysqli warning' => ['Warning: mysqli_query(): Query failed'];
        yield 'mysql result' => ['mysql_fetch_array(): expects a result object'];
        yield 'SQLSTATE' => ['SQLSTATE[42000]: 1064'];
        yield 'SQLSTATE ODBC' => ['SQLSTATE = HY000'];
        yield 'PostgreSQL function' => ['pg_query(): Query failed'];
        yield 'PostgreSQL syntax' => ['syntax error at or near "fixture"'];
        yield 'MSSQL' => ['Unclosed quotation mark after the character string'];
        yield 'OLE DB' => ['Microsoft OLE DB Provider for SQL Server error'];
        yield 'ODBC' => ['ODBC driver error'];
        yield 'ODBC driver bracket' => ['[Microsoft][ODBC Driver 18 for SQL Server]'];
        yield 'Oracle' => ['ORA-00933: SQL command not properly ended'];
        yield 'SQLite function' => ['SQLite3::query(): Unable to prepare statement'];
        yield 'SQLite double quotes' => ['near "fixture": syntax error'];
        yield 'SQLite single quotes' => ["near 'fixture': syntax error"];
        yield 'English database' => ['database error'];
        yield 'English connection' => ['Error establishing a database connection'];
        yield 'English query' => ['Database query failed'];
        yield 'English failed connection' => ['Could not connect to the database'];
        yield 'German database' => ['Datenbankfehler'];
        yield 'German connection' => ['Fehler beim Verbinden mit der Datenbank'];
        yield 'German query' => ['Datenbankabfrage fehlgeschlagen'];
        yield 'French legacy spelling' => ['Erreur de connection a la base de donnée'];
        yield 'French connection' => ['Erreur de connexion à la base de données'];
        yield 'French query' => ["Erreur lors de l’exécution de la requête"];
        yield 'Dutch database' => ['Databasefout'];
        yield 'Dutch connection' => ['Verbinding met de database mislukt'];
        yield 'Dutch query' => ['Fout bij databasequery'];
        yield 'Spanish database' => ['Error en la base de datos'];
        yield 'Spanish connection' => ['Error de conexión a la base de datos'];
        yield 'Spanish query' => ['Error en la consulta'];
        yield 'Portuguese database' => ['Erro no banco de dados'];
        yield 'Portuguese connection' => ['Erro de conexão com o banco de dados'];
        yield 'Portuguese connection Portugal' => ['Erro de ligação à base de dados'];
        yield 'Portuguese query' => ['Erro na consulta'];
        yield 'Swedish database' => ['Databasfel'];
        yield 'Swedish connection' => ['Databasanslutningen misslyckades'];
        yield 'Swedish query' => ['Fel i databasfrågan'];
    }

    public function testHandlesEntitiesAndRetainedTextOutsideTheFirstExcerpt(): void
    {
        $raw = str_repeat(' ', 70000).'<p>Erreur&nbsp;de <b>connexion</b> &#xE0; la base de donn&eacute;e</p>';
        self::assertSame('raw', DatabaseErrorText::representation($raw, 'Unrelated DOM text'));
        self::assertSame('text', DatabaseErrorText::representation(null, 'SQLSTATE&#91;42000&#93;'));
    }

    public function testRecognizesACommentThatStartsWithADatabaseException(): void
    {
        $raw = '<main>Request failed.</main><!-- PDOException: SQLSTATE&#91;42000&#93;: Syntax error -->';
        self::assertSame('raw', DatabaseErrorText::representation($raw, 'Request failed.'));
        self::assertNull(DatabaseErrorText::representation('<!-- Documentation example: PDOException: SQLSTATE[42000] -->', ''));
        self::assertNull(DatabaseErrorText::representation('<!-- PDOException: SQLSTATE[00000] -->', ''));
    }

    #[DataProvider('ordinaryResponses')]
    public function testIgnoresAmbiguousMentions(?string $raw, ?string $dom = null): void
    {
        self::assertNull(DatabaseErrorText::representation($raw, $dom));
    }

    public static function ordinaryResponses(): iterable
    {
        yield 'missing' => [null];
        yield 'bare words' => ['Documentation for the database, Datenbank, base de données'];
        yield 'number' => ['Catalog reference 1064'];
        yield 'SQL syntax documentation' => ['SQL syntax reference'];
        yield 'driver names' => ['Microsoft OLE DB and ODBC support'];
        yield 'API names' => ['Call mysqli_query(), mysql_fetch_array(), pg_query() or SQLite3::query()'];
        yield 'Oracle name' => ['ora-example'];
        yield 'Oracle success' => ['ORA-00000: normal, successful completion'];
        yield 'SQLSTATE documentation' => ['Use SQLSTATE to read database diagnostics'];
        yield 'SQLSTATE success' => ['SQLSTATE[00000]: Successful completion'];
        yield 'unrelated client error' => ['Warning: unable to contact the service'];
        yield 'unrelated syntax error' => ['PHP syntax error, unexpected token'];
        yield 'hidden markup' => ['<script>const label = "Database error";</script><template>Database error</template>'
            .'<p title="Database error">Open the database settings.</p><!-- Database error -->'];
    }
}
