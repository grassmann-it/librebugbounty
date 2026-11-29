<?php

namespace App\Controller;

use App\Repository\FindingReadRepository;
use App\Service\SettingsService;
use App\Service\UiTranslator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class FindingSearchController
{
    public function __construct(
        private readonly FindingReadRepository $findings,
        private readonly SettingsService $settings,
        private readonly UiTranslator $i18n,
    ) {
    }

    #[Route('/api/findings/search', name: 'api_finding_search', methods: ['GET'])]
    public function search(Request $request): JsonResponse
    {
        $input = $request->query->all();
        $query = $input['q'] ?? '';
        $page = $input['page'] ?? '1';
        $limits = $this->settings->paletteSearchLimits();
        $headers = ['Cache-Control' => 'no-store'];

        if (!is_string($query) || !mb_check_encoding($query, 'UTF-8')
            || !is_string($page) || !ctype_digit($page) || (int) $page < 1 || (int) $page > $limits['max_pages']) {
            return new JsonResponse(['error' => $this->i18n->trans('Ungültige Fallsuche.')], 400, $headers);
        }
        if (mb_strlen($query, 'UTF-8') > $limits['query_length']) {
            return new JsonResponse(['error' => $this->i18n->trans('Der Suchbegriff darf höchstens {max} Zeichen lang sein.', ['max' => $limits['query_length']])], 400, $headers);
        }

        $query = trim($query);
        $page = (int) $page;
        $size = $limits['page_size'];
        $items = $query === '' ? [] : $this->findings->searchPalette($query, $size + 1, ($page - 1) * $size);

        return new JsonResponse([
            'items' => array_slice($items, 0, $size),
            'nextPage' => count($items) > $size && $page < $limits['max_pages'] ? $page + 1 : null,
        ], 200, $headers);
    }
}
