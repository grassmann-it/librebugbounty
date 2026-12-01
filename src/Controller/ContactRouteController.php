<?php
namespace App\Controller;

use App\Entity\Finding;
use App\Repository\FindingRepository;
use App\Service\DisclosureStageQueue;
use App\Service\FindingNavigation;
use App\Service\StudioErrorPage;
use App\Service\UiTranslator;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

final class ContactRouteController
{
    public function __construct(private readonly FindingRepository $findings,
        private readonly CsrfTokenManagerInterface $csrf, private readonly FindingNavigation $navigation, private readonly UiTranslator $i18n,
        private readonly StudioErrorPage $errorPage, private readonly StudioController $studio,
        private readonly DisclosureStageQueue $stages) {}

    #[Route('/findings/{id}/contact-route', name: 'finding_contact_route', methods: ['POST'])]
    public function save(string $id, Request $request): Response
    {
        $input = $request->request->all();
        if (!is_string($input['_token'] ?? null) || !$this->csrf->isTokenValid(new CsrfToken('finding_contact_route_'.$id, $input['_token']))) {
            $backPath = Uuid::isValid($id) ? $this->navigation->findingReturnPath($id, $input, 'contacts').'#kontakte' : '/findings';
            $backLabel = Uuid::isValid($id) ? 'Zurück zum Fall' : 'Zum Bestand';
            return $this->errorPage->render($request, 403, 'Ungültiges Formular. Bitte lade die Seite neu.', $backPath, $backLabel);
        }
        $finding = Uuid::isValid($id) ? $this->findings->find($id) : null;
        if (!$finding instanceof Finding) return $this->errorPage->render($request, 404, 'Fall nicht gefunden.');
        $return = $this->navigation->findingReturnPath($id, $input, 'contacts');
        try {
            $this->stages->saveContactRoute($finding, $input);
            $message = 'Meldeweg gespeichert. Es wurde keine Nachricht versendet.';
        }
        catch (\Throwable $exception) {
            $form = ($input['mode'] ?? null) === 'manual' ? 'contact-manual' : 'contact-suggestion';
            return $this->studio->renderFindingFormError($id, $request, $form, $exception);
        }
        return new RedirectResponse($return.(str_contains($return, '?') ? '&' : '?').http_build_query(['message' => $this->i18n->trans($message)], '', '&', PHP_QUERY_RFC3986).'#kontakte', 303, ['Cache-Control' => 'no-store']);
    }
}
