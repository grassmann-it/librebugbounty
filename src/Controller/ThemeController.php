<?php

namespace App\Controller;

use App\Service\SettingsService;
use App\Service\StudioRequestOrigin;
use App\Service\UiTranslator;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** One-click light/dark switch from the header; stores ui.theme like the settings form. */
final class ThemeController
{
    #[Route(path: '/theme/{theme}', name: 'ui_theme', requirements: ['theme' => 'light|dark'], methods: ['GET'])]
    public function switch(Request $request, string $theme, SettingsService $settings, UiTranslator $i18n): Response
    {
        if (!StudioRequestOrigin::isSameOrigin($request)) {
            return new Response($i18n->trans('Wechsle die Darstellung über den Schalter in der Anwendung.'), Response::HTTP_FORBIDDEN, [
                'Cache-Control' => 'no-store',
                'Content-Type' => 'text/plain; charset=UTF-8',
            ]);
        }
        $settings->save(['ui.theme' => $theme]);
        $return = $request->query->all()['return'] ?? '/';
        $path = is_string($return) && str_starts_with($return, '/') && !str_starts_with($return, '//')
            && !preg_match('/[\\\\\x00-\x1F\x7F]/', rawurldecode($return)) && !str_starts_with(rawurldecode($return), '//') ? $return : '/';
        $response = new RedirectResponse($path, RedirectResponse::HTTP_SEE_OTHER);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
