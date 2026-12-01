<?php

namespace App\Service;

use Psr\Log\LoggerInterface;

final class WorkerFailure
{
    private const TEXT = 'Interner Fehler (Ref {ref})';

    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function record(string $operation, \Throwable $error, ?string $reference = null, #[\SensitiveParameter] ?string $credential = null): string
    {
        $reference ??= bin2hex(random_bytes(6));
        // Do not pass the exception or its trace as PSR context.
        $this->logger->error('[worker] {operation} (Ref {reference}): {class} at {file}:{line}: {detail}', [
            'operation' => $operation,
            'reference' => $reference,
            'class' => $error::class,
            'file' => $error->getFile(),
            'line' => $error->getLine(),
            'detail' => self::redact($error->getMessage(), $credential),
        ]);

        return self::message($reference);
    }

    public static function message(string $reference): string
    {
        return str_replace('{ref}', $reference, self::TEXT);
    }

    public static function reference(?string $text): ?string
    {
        return $text !== null && preg_match('/^Interner Fehler \(Ref ([a-f0-9]{12})\)$/D', $text, $match) ? $match[1] : null;
    }

    public static function translate(callable $t, string $text): string
    {
        $ref = self::reference($text);

        return $ref === null ? $t($text) : $t(self::TEXT, ['ref' => $ref]);
    }

    public static function attemptReference(string $attemptId): string
    {
        return substr(hash('sha256', $attemptId), 0, 12);
    }

    public static function redact(string $message, #[\SensitiveParameter] ?string $credential): string
    {
        if ($credential !== null && $credential !== '') {
            $message = str_replace([$credential, rawurlencode($credential), urlencode($credential)], '[redacted]', $message);
        }
        $message = preg_replace_callback('~https?://[^\s<>"\']+~i',
            static fn (array $match): string => BrowserDiagnostics::displayUrl($match[0]), $message) ?? '';
        // Whole cookie headers carry several name=value pairs; drop everything up to the end of the line.
        $message = preg_replace('~\b(Set-Cookie|Cookie)\s*:[^\r\n]*~i', '$1: [redacted]', $message) ?? '';
        $message = preg_replace([
            '~[?&][A-Za-z0-9._%+-]+=[^\s<>"\']*~',
            '~\b(Bearer|Basic)(?:\s*:\s*|\s+)(?:"[^"\r\n]*"|\'[^\'\r\n]*\'|[^\s,;"\']+)~i',
            '~\b([a-z0-9_-]*(?:token|key|secret|password|credential|authorization|cookie|signature))(?:\s+provided)?["\']?\s*[:=]\s*(?:"[^"\r\n]*"|\'[^\'\r\n]*\'|[^\s,;]+)~i',
            '~\b(?:AIza|sk[-_]|gh[pousr]_|github_pat_|xox[baprs]-)[A-Za-z0-9_-]+\b|\beyJ[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+){1,2}\b~i',
            '~[\x00-\x20\x7f]+~',
        ], ['[redacted]', '$1 [redacted]', '$1=[redacted]', '[redacted]', ' '], $message) ?? '';

        return mb_strcut(mb_scrub($message, 'UTF-8'), 0, 500, 'UTF-8');
    }
}
