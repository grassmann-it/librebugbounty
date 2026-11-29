<?php

namespace App\Service;

use Symfony\Component\HttpFoundation\Request;

final class StudioRequestOrigin
{
    public static function isSameOrigin(Request $request): bool
    {
        $site = $request->headers->get('Sec-Fetch-Site');
        if ($site !== null) {
            return $site === 'same-origin';
        }

        // Older browsers may send only Referer. Match the full origin and
        // its path boundary, including the port when present.
        return str_starts_with($request->headers->get('Referer', ''), $request->getSchemeAndHttpHost().'/');
    }
}
