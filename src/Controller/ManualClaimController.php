<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\FindingClaim;
use App\Repository\FindingRepository;
use App\Service\CribrumReviewSelectionService;
use App\Service\FindingNavigation;
use App\Service\StudioErrorPage;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

final class ManualClaimController
{
    public function __construct(
        private readonly FindingRepository $findings,
        private readonly CribrumReviewSelectionService $selection,
        private readonly FindingNavigation $navigation,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly StudioErrorPage $errors,
    ) {}

    #[Route('/findings/{id}/manual-sql', name: 'finding_manual_sql_options', methods: ['GET'])]
    public function options(string $id): JsonResponse
    {
        $finding = Uuid::isValid($id) ? $this->findings->find($id) : null;
        if ($finding === null) return new JsonResponse([], 404, ['Cache-Control' => 'no-store']);
        $options = $this->selection->manualOptions($finding, FindingClaim::SQL_SUSPICION, includeUpgrade: false);
        return new JsonResponse([
            'canAdd' => $options['canAdd'] ?? false,
            'active' => $options['active'] ?? false,
            'observationId' => $options['observationId'] ?? null,
            'revision' => $options['revision'] ?? 0,
            'token' => $this->csrf->getToken('manual_sql_'.$id)->getValue(),
        ], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/findings/{id}/manual-sql', name: 'finding_manual_sql_change', methods: ['POST'])]
    public function change(string $id, Request $request): Response
    {
        $input = $request->request->all();
        $path = $this->navigation->listReturnPath($input['return_to'] ?? null);
        $surface = $input['surface'] ?? '';
        $expectedPath = match ($surface) { 'review' => '/review', 'inventory' => '/findings', default => null };
        $back = $path !== null && parse_url($path, PHP_URL_PATH) === ($expectedPath ?? '') ? $path
            : $this->navigation->findingReturnPath($id, $input, 'review').'#manual-sql';
        $token = $input['_token'] ?? null;
        if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken('manual_sql_'.$id, $token))) {
            return $this->errors->render($request, 403, 'Ungültiges Formular.', $back, 'Zurück');
        }
        $finding = Uuid::isValid($id) ? $this->findings->find($id) : null;
        if ($finding === null) return $this->errors->render($request, 404, 'Fall nicht gefunden.');

        $revision = filter_var($input['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $action = $input['action'] ?? '';
        $observation = $action === 'remove' ? null : ($action === 'promote' ? ($input['promote_observation'] ?? null) : ($input['observation_id'] ?? null));
        $excerpt = $input['excerpt'] ?? '';
        if ($revision === false || !in_array($action, ['add', 'promote', 'remove'], true)
            || ($action !== 'remove' && (!is_string($observation) || !Uuid::isValid($observation)))
            || !is_string($excerpt) || strlen($excerpt) > 2048 || !mb_check_encoding($excerpt, 'UTF-8') || mb_strlen($excerpt, 'UTF-8') > 512) {
            return $this->errors->render($request, 400, 'manual_claim.invalid', $back, 'Zurück');
        }
        try {
            $this->selection->changeManualClaim($finding, FindingClaim::SQL_SUSPICION, $revision, $observation, str_replace("\r\n", "\n", $excerpt), $action === 'promote');
        } catch (\InvalidArgumentException $error) {
            return $this->errors->render($request, 400, $error->getMessage(), $back, 'Zurück');
        } catch (\UnexpectedValueException $error) {
            return $this->errors->render($request, 409, $error->getMessage(), $back, 'Zurück');
        }
        return new RedirectResponse($back, 303);
    }
}
