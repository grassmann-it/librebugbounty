<?php

namespace App\Controller;

use App\Service\FindingProblemService;
use App\Service\MissingImageRecoveryService;
use App\Service\StudioErrorPage;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

final class MissingImageRecoveryController
{
    public function __construct(private readonly MissingImageRecoveryService $recovery, private readonly FindingProblemService $problems,
        private readonly CsrfTokenManagerInterface $csrf, private readonly StudioErrorPage $errorPage) {}

    #[Route('/errors/missing-images/recover', name: 'missing_image_recovery', methods: ['POST'])]
    public function recover(Request $request): Response
    {
        $input = $request->request->all();
        $token = $input['_token'] ?? null;
        if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken('missing_image_recovery', $token))) {
            return $this->errorPage->render($request, 403, 'Ungültiges Formular. Bitte lade die Seite neu.', '/errors', 'Zur Fehlerübersicht');
        }
        try {
            $filter = $this->problems->parse($input);
            $id = $input['finding'] ?? null;
            $url = $input['pocUrl'] ?? null;
            $urlHash = $input['pocUrlHash'] ?? null;
            $revision = $input['pocRevision'] ?? null;
            if ($id !== null && (!is_string($id) || !Uuid::isValid($id)
                || ($urlHash === null ? !is_string($url) : !is_string($urlHash) || !preg_match('/^[a-f0-9]{64}$/D', $urlHash))
                || !is_string($revision) || !ctype_digit($revision))) {
                throw new \InvalidArgumentException('Ungültiges Formular. Bitte lade die Seite neu.');
            }
            $result = $this->recovery->recover(array_map(strval(...), $filter), $id, $id !== null && $urlHash === null ? $url : null,
                $id !== null ? (int) $revision : null, $id !== null ? $urlHash : null);
        } catch (\InvalidArgumentException $error) {
            return $this->errorPage->render($request, 400, $error->getMessage(), '/errors', 'Zur Fehlerübersicht');
        }
        $request->getSession()->getFlashBag()->add('missing_image_recovery', $result);
        return new RedirectResponse('/errors?'.http_build_query($filter, '', '&', PHP_QUERY_RFC3986), 303, ['Cache-Control' => 'no-store']);
    }
}
