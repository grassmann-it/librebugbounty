<?php

namespace App\Controller;

use App\Service\StudioView;
use App\Service\UiTranslator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ComponentCatalogController
{
    #[Route('/dev/components', name: 'studio_component_catalog', methods: ['GET'], env: ['dev', 'demo'])]
    public function show(Request $request, UiTranslator $i18n): Response
    {
        $locale = $i18n->locale();
        $t = $i18n->trans(...);
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $languageReturnPath = $request->getPathInfo();

        return StudioView::response('../dev/components', get_defined_vars());
    }
}
