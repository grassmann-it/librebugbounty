<?php

namespace App\Controller;

use App\Service\FindingBatchService;
use App\Service\ReviewDispositionService;
use App\Service\SettingsService;
use App\Service\UiTranslator;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class FindingBatchController
{
    public const CSRF_TOKEN_ID = 'findings_batch';
    private const HEADERS = [
        'Content-Type' => 'application/json; charset=UTF-8',
        'Cache-Control' => 'no-store',
        'X-Content-Type-Options' => 'nosniff',
    ];

    public function __construct(
        private readonly FindingBatchService $batch,
        private readonly SettingsService $settings,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly UiTranslator $i18n,
    ) {}

    #[Route('/findings/batch', name: 'studio_findings_batch', methods: ['POST'])]
    public function run(Request $request): Response
    {
        try {
            $input = $request->getPayload()->all();
        } catch (JsonException) {
            return $this->error('invalid_request', Response::HTTP_BAD_REQUEST);
        }
        $token = $input['_token'] ?? null;
        if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $token))) {
            return $this->error('csrf', Response::HTTP_FORBIDDEN);
        }

        $action = $input['action'] ?? null;
        $ids = $input['ids'] ?? null;
        $reason = array_key_exists('reason', $input) ? $input['reason'] : 'other';
        if (!in_array($action, FindingBatchService::ACTIONS, true)
            || !is_array($ids) || !array_is_list($ids) || $ids === []
            || ($action === 'defer' && !in_array($reason, ReviewDispositionService::REASONS, true))) {
            return $this->error('invalid_request', Response::HTTP_BAD_REQUEST);
        }

        $limit = $this->settings->getInventoryBatchLimit();
        if (count($ids) > $limit) {
            return $this->error('limit_exceeded', Response::HTTP_UNPROCESSABLE_ENTITY, $limit);
        }
        if (array_filter($ids, 'is_string') !== $ids || !mb_check_encoding($ids, 'UTF-8')) {
            return $this->error('invalid_request', Response::HTTP_BAD_REQUEST);
        }
        if ($action === 'export') {
            // The request stack has been unwound by the time the stream runs.
            $translator = new UiTranslator($this->i18n->locale());

            return new StreamedResponse(function () use ($ids, $action, $limit, $translator): void {
                $this->batch->writeExport($ids, function (array $results) use ($action, $limit, $translator): void {
                    $prefix = json_encode($this->data($action, $limit, $results, $translator), JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_THROW_ON_ERROR);
                    echo substr($prefix, 0, -1).',"export":';
                }, static function (string $part): void {
                    echo $part;
                });
                echo '}';
            }, Response::HTTP_OK, self::HEADERS);
        }

        $results = $this->batch->apply($action, $ids, $action === 'defer' ? $reason : 'other');

        return new JsonResponse($this->data($action, $limit, $results, $this->i18n), Response::HTTP_OK, self::HEADERS);
    }

    private function data(string $action, int $limit, array $results, UiTranslator $translator): array
    {
        return [
            'action' => $action,
            'limit' => $limit,
            'results' => array_map(fn (array $result): array => $result + [
                'message' => $translator->trans('inventory.batch.'.$result['reason']),
            ], $results),
        ];
    }

    private function error(string $reason, int $status, ?int $limit = null): JsonResponse
    {
        return new JsonResponse([
            'error' => [
                'reason' => $reason,
                'message' => $this->i18n->trans('inventory.batch.'.$reason, ['limit' => $limit]),
            ],
        ] + ($limit === null ? [] : ['limit' => $limit]), $status, self::HEADERS);
    }
}
