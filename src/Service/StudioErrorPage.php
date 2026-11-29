<?php

namespace App\Service;

use Doctrine\DBAL\Exception as DatabaseException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class StudioErrorPage
{
    public function __construct(
        private readonly UiTranslator $i18n,
        private readonly SettingsService $settings,
    ) {
    }

    public function render(
        Request $request,
        int $status,
        string $reason,
        string $backPath = '/findings',
        string $backLabel = 'Zum Bestand',
    ): Response {
        if (!$request->attributes->has('studio_theme')) {
            try {
                $request->attributes->set('studio_theme', $this->settings->uiTheme());
            } catch (DatabaseException) {
                // Error pages can also render before the installation is initialized.
            }
        }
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

        return StudioView::response('error-page', get_defined_vars(), $status, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
