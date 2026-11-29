<?php

namespace App\Service;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class StudioErrorPage
{
    public function __construct(private readonly UiTranslator $i18n)
    {
    }

    public function render(
        Request $request,
        int $status,
        string $reason,
        string $backPath = '/findings',
        string $backLabel = 'Zum Bestand',
    ): Response {
        $locale = $this->i18n->locale();
        $t = $this->i18n->trans(...);
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $title = $t(match ($status) {
            400 => 'Ungültige Anfrage',
            403 => 'Aktion nicht erlaubt',
            404 => 'Seite nicht gefunden',
            409 => 'Die Anfrage steht im Konflikt mit dem aktuellen Stand',
            default => 'Anfrage fehlgeschlagen',
        });
        $languageReturnPath = $request->isMethodSafe() ? $request->getRequestUri() : $backPath;

        ob_start();
        require dirname(__DIR__, 2).'/templates/studio/error-page.php';

        return new Response(ob_get_clean(), $status, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
