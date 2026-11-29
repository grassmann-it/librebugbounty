<?php

namespace App\Controller;

use App\Dto\FindingReadFilter;
use App\Repository\FindingReadRepository;
use App\Service\StudioExportProfileService;
use App\Service\FindingNavigation;
use App\Service\StudioErrorPage;
use App\Service\StudioView;
use App\Service\UiTranslator;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

final class StudioExportController
{
    public function __construct(
        private readonly StudioExportProfileService $profiles,
        private readonly UiTranslator $i18n,
        private readonly StudioErrorPage $errorPage,
        private readonly FindingReadRepository $findings,
        private readonly FindingNavigation $navigation,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {}

    #[Route(path: '/export', name: 'studio_export', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $query = $this->exportParameters($request);
        if ($query instanceof Response) {
            return $query;
        }
        try {
            $selectedIds = $this->selectedIds($query);
            $view = $this->profiles->get($query, $selectedIds);
        } catch (\InvalidArgumentException $exception) {
            return $this->errorPage->render($request, Response::HTTP_BAD_REQUEST, $exception->getMessage(), '/export', 'Filter zurücksetzen');
        }
        $isFirstStart = $this->findings->count(new FindingReadFilter(scope: 'all')) === 0;
        $cribrumPreview = $this->findings->findPage($view->filter, 5);
        $selectionReturn = $selectedIds === null ? null : ($this->navigation->listReturnPath($query['return_to'] ?? null) ?? '/findings');
        $languageReturnPath = $selectionReturn ?? $request->getRequestUri();
        $selectionToken = $selectedIds === null ? null : $this->csrf->getToken('inventory_export')->getValue();
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $locale = $this->i18n->locale();
        $t = fn (string $key, array $parameters = []): string => $this->i18n->trans($key, $parameters);
        $formatTime = fn (?\DateTimeInterface $at, bool $withSeconds = false): string => $this->i18n->formatDateTime($at, $withSeconds);
        $formatDate = fn (\DateTimeInterface|string $date): string => $this->i18n->formatDate($date);
        $formatNumber = fn (int|float $value, int $decimals = 0): string => $this->i18n->formatNumber($value, $decimals);
        $i18nJson = $this->i18n->browserCatalogJson();
        return StudioView::response('export', get_defined_vars());
    }

    #[Route(path: '/export/download', name: 'studio_export_download', methods: ['GET', 'POST'])]
    public function download(Request $request): Response
    {
        $query = $this->exportParameters($request);
        if ($query instanceof Response) {
            return $query;
        }
        try {
            $options = $this->profiles->parse($query, $this->selectedIds($query));
        } catch (\InvalidArgumentException $exception) {
            return $this->errorPage->render($request, Response::HTTP_BAD_REQUEST, $exception->getMessage(), '/export', 'Filter zurücksetzen');
        }

        if ($options->profile === 'report') {
            try {
                $path = $this->profiles->buildReportArchive($options);
            } catch (\InvalidArgumentException $exception) {
                return $this->errorPage->render($request, Response::HTTP_BAD_REQUEST, $exception->getMessage(), '/export', 'Filter zurücksetzen');
            }
            try {
                $response = new BinaryFileResponse($path, Response::HTTP_OK, [
                    'Content-Type' => 'application/zip',
                    'Content-Disposition' => 'attachment; filename="librebugbounty-report-'.(new \DateTimeImmutable())->format('Ymd-His').'.zip"',
                    'Cache-Control' => 'no-store',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
                $response->deleteFileAfterSend(true);
                register_shutdown_function(static function () use ($path): void { @unlink($path); });
            } catch (\Throwable $exception) {
                @unlink($path);
                throw $exception;
            }

            return $response;
        }

        $filename = $options->profile === 'urls' ? 'librebugbounty-urls-' : 'librebugbounty-findings-';

        return new StreamedResponse(
            fn () => $this->profiles->writeJson($options, static function (string $part): void { echo $part; }),
            Response::HTTP_OK,
            [
                'Content-Type' => 'application/json; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$filename.(new \DateTimeImmutable())->format('Ymd-His').'.json"',
                'Cache-Control' => 'no-store',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    /** @return array<string, mixed>|Response */
    private function exportParameters(Request $request): array|Response
    {
        if (!$request->isMethod('POST')) {
            $query = $request->query->all();
            return array_key_exists('ids', $query)
                ? $this->errorPage->render($request, Response::HTTP_BAD_REQUEST, 'Wähle gültige Fälle für den Export.', '/findings')
                : $query;
        }
        $query = $request->request->all();
        if (!array_key_exists('ids', $query)) {
            return new Response(null, Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'GET, HEAD']);
        }
        $token = $query['_token'] ?? null;
        if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken('inventory_export', $token))) {
            return $this->errorPage->render($request, Response::HTTP_FORBIDDEN, 'Ungültiges Formular. Bitte neu laden.', '/findings');
        }
        return $query;
    }

    /** @return list<string>|null */
    private function selectedIds(array $query): ?array
    {
        if (!array_key_exists('ids', $query)) {
            return null;
        }
        $ids = is_string($query['ids']) ? json_decode($query['ids'], true) : null;
        if (!is_array($ids) || !array_is_list($ids) || $ids === []) {
            throw new \InvalidArgumentException('Wähle gültige Fälle für den Export.');
        }
        foreach ($ids as $id) {
            if (!is_string($id) || !Uuid::isValid($id, Uuid::FORMAT_RFC_4122)) {
                throw new \InvalidArgumentException('Wähle gültige Fälle für den Export.');
            }
        }
        return array_values(array_unique(array_map(strtolower(...), $ids)));
    }
}
