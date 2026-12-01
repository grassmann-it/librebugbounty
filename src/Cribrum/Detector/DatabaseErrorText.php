<?php

declare(strict_types=1);

namespace App\Cribrum\Detector;

/** Recognizes database diagnostics in retained response text for manual writer review. */
final class DatabaseErrorText
{
    public const REVIEW_HINT_KIND = 'database_error_review_hint';

    private const DIAGNOSTIC = <<<'REGEX'
        ~(*UCP)(?:
            \b(?:you\s+have\s+an\s+error\s+in\s+your\s+SQL\s+syntax|SQL\s+syntax\s+error|error\s+in\s+(?:your\s+)?SQL\s+syntax)\b
          | \b(?:MySQL|MariaDB)(?:\s+(?:error\s*[:#]?\s*)?|\s*:\s*)1064\b
          | \b1064\s*[:\-]?\s*(?:syntax\s+error|you\s+have\s+an\s+error)\b
          | \bSQLSTATE\s*(?:\[\s*(?!(?:00|02))[0-9A-Z]{5}\s*\]|[:=]\s*(?!(?:00|02))[0-9A-Z]{5}\b)
          | \b(?:warning|fatal\s+error|error)\s*:\s*(?:mysqli?\b|mysqli?_[a-z_]\w*|mysqli::\w+|pg_query(?:_params)?\s*\()
          | \b(?:mysqli?_(?:query|fetch\w*|connect|real_connect)|mysqli::\w+|pg_query(?:_params)?)\s*\([^()\r\n]{0,100}\)\s*:\s*(?:query\s+failed|failed|unable\b|expects\b|supplied\b|access\s+denied|error\b)
          | \bsyntax\s+error\s+at\s+or\s+near\b
          | \bunclosed\s+quotation\s+mark\b
          | \bMicrosoft\s+OLE\s+DB\b[^\r\n]{0,100}\b(?:error|exception)\b
          | \bODBC\s+(?:SQL\s+Server\s+)?(?:driver\s+)?(?:error|exception|connection\s+failed)\b
          | \[(?:Microsoft|ODBC)\]\s*\[[^\]\r\n]{0,100}ODBC[^\]\r\n]{0,100}\]
          | \bORA-(?!00000)[0-9]{5}\b
          | \bSQLite3::\w+\s*\([^()\r\n]{0,100}\)\s*:\s*(?:unable\b|failed\b|error\b|near\b)
          | \b(?:warning|fatal\s+error|error)\s*:\s*SQLite3::\w+\b
          | \bnear\s+(?:"[^"\r\n]{1,120}"|'[^'\r\n]{1,120}')\s*:\s*syntax\s+error\b

          | \b(?:database\s+(?:(?:connection|query)\s+)?error
               | database\s+(?:connection|query)\s+(?:failed|failure)
               | (?:(?:failed|unable)\s+to|could\s+not)\s+connect\s+to\s+(?:the\s+)?database
               | error\s+(?:(?:while\s+)?connecting\s+to\s+(?:the\s+)?database|establishing\s+(?:a\s+)?database\s+connection))\b
          | \b(?:datenbankfehler|datenbank(?:verbindungs|abfrage)fehler
               | datenbank(?:verbindung|abfrage)\s+fehlgeschlagen
               | fehler\s+(?:bei\s+der\s+(?:datenbank(?:verbindung|abfrage)|verbindung\s+zur\s+datenbank)
                    | (?:beim\s+)?verbinden\s+mit\s+der\s+datenbank))\b
          | \b(?:erreur\s+(?:(?:de\s+)?conne(?:xion|ction)\s+(?:à|a)\s+(?:la\s+)?|de\s+la\s+)?base\s+de\s+donn[ée]es?
               | erreur\s+(?:de\s+requête|lors\s+de\s+l['’]exécution\s+de\s+la\s+requête)
               | impossible\s+de\s+se\s+connecter\s+à\s+la\s+base\s+de\s+données)\b
          | \b(?:databasefout|databankfout|databaseverbinding\s+mislukt|verbinding\s+met\s+de\s+database\s+mislukt
               | fout\s+bij\s+(?:de\s+)?(?:databaseverbinding|databasequery|verbinding\s+met\s+de\s+database))\b
          | \b(?:error\s+(?:(?:en\s+la|de)\s+consulta|(?:de|en\s+la|de\s+conexi[oó]n\s+(?:a|con)\s+la
                    | al\s+conectar\s+(?:a|con)\s+la)\s+base\s+de\s+datos)
               | no\s+se\s+pudo\s+conectar\s+(?:a|con)\s+la\s+base\s+de\s+datos)\b
          | \b(?:erro\s+(?:(?:de|no)\s+banco\s+de\s+dados|(?:na|de)\s+consulta
                    | (?:de\s+conex[ãa]o|ao\s+conectar)\s+(?:com|ao)\s+(?:o\s+)?banco\s+de\s+dados
                    | (?:na|de|de\s+ligaç[ãa]o\s+à)\s+base\s+de\s+dados)
               | falha\s+(?:na\s+conex[ãa]o\s+com\s+o|ao\s+conectar\s+ao)\s+banco\s+de\s+dados)\b
          | \b(?:databasfel|databasanslutning(?:en)?\s+misslyckades
               | fel\s+(?:vid\s+(?:databasfråga|anslutning\s+till\s+databasen)|i\s+(?:databasen|databasfrågan)))\b
        )~ixu
        REGEX;

    public static function representation(?string $rawHtml, ?string $domText): ?string
    {
        if ($domText !== null && self::matchesText($domText)) return 'text';
        if ($rawHtml === null) return null;

        // Some server error handlers put the exception header in an HTML comment.
        if (preg_match_all('~<!--\s*(?:Uncaught\s+)?PDOException\s*:\s*(SQLSTATE[^<>]{1,80})~i', $rawHtml, $headers, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($headers as $header) {
                if (self::matchesText($header[1][0]) && HtmlDiagnosticContext::eligible($rawHtml, $header[0][1], allowComment: true)) return 'raw';
            }
        }

        // Drop attributes and script/style text, and keep boundaries where HTML renders separate lines.
        $html = preg_replace('~<!--.*?(?:-->|$)|<(script|style|template)\b[^>]*>.*?(?:</\1\s*>|$)~is', ' ', $rawHtml) ?? '';
        $html = preg_replace('~</?(?:br|div|p|li|td|th|pre|h[1-6])\b[^>]*>~i', ' ', $html) ?? '';
        return self::matchesText(strip_tags($html)) ? 'raw' : null;
    }

    /** @param list<array> $observations Validated SQL diagnostics from the response. */
    public static function fromObservations(array $observations, string $response = ''): ?string
    {
        foreach ($observations as $observation) {
            $pattern = match ($observation['attributes']['diagnosticClass'] ?? null) {
                'database_result_type' => '~\A[^\r\n]*\b(?:mysqli?_[a-z_]+|PDOStatement|PDO::[a-z_]+)\b~i',
                'nonstructure' => '~\AERROR:\s*invalid input syntax for type\b~i',
                'syntax' => '~\A(?:Incorrect syntax near|Falsche Syntax in der Nähe von)\s+[\x27"‘“„]~iu',
                default => null,
            };
            if ($pattern === null) continue;
            if (($observation['attributes']['diagnosticClass'] ?? null) === 'syntax' && !self::sqlServerContext($observation, $response)) {
                // The English sentence alone also appears in form validators and WAF pages.
                $pattern = '~\AFalsche Syntax in der Nähe von\s+[\x27"‘“„]~iu';
            }
            foreach ($observation['spans'] as $span) {
                if ($span['role'] !== 'error') continue;
                $message = html_entity_decode(strip_tags($span['excerpt']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (preg_match($pattern, $message) === 1) {
                    return $span['representation'] === 'dom_text' ? 'text' : 'raw';
                }
            }
        }

        return null;
    }

    /** A driver, wrapper or error-code marker that ties a syntax sentence to a database. */
    private static function sqlServerContext(array $observation, string $response): bool
    {
        $text = html_entity_decode(strip_tags($response), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        foreach ($observation['spans'] as $span) $text .= ' '.html_entity_decode(strip_tags((string)($span['excerpt'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return preg_match('~\b(?:SQL\s?Server|ODBC|OLE\s?DB|SQLSTATE|sqlsrv|mssql|ADODB|Msg\s+\d+|SqlException|System\.Data)\b~i', $text) === 1;
    }

    private static function matchesText(string $text): bool
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return preg_match(self::DIAGNOSTIC, $text) === 1;
    }
}
