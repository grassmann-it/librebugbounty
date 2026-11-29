<?php

namespace App\Service;

use Symfony\Component\HttpFoundation\Response;

final class StudioView
{
    /**
     * @param string|list<string> $templates Studio page or fragment names
     * @param array<string, mixed> $context Local variables shared by the templates
     */
    public static function response(
        string|array $templates,
        array $context,
        int $status = Response::HTTP_OK,
        array $headers = ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store'],
    ): Response {
        $bufferLevel = ob_get_level();
        ob_start();
        try {
            self::render($templates, $context);

            return new Response(ob_get_contents(), $status, $headers);
        } finally {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }
        }
    }

    private static function render(string|array $templates, array $context): void
    {
        extract($context, EXTR_SKIP);
        foreach ((array) $templates as $studioTemplate) {
            require dirname(__DIR__, 2).'/templates/studio/'.$studioTemplate.'.php';
        }
    }
}
