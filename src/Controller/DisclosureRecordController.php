<?php
namespace App\Controller;

use App\Entity\Finding;
use App\Repository\FindingRepository;
use App\Service\DisclosureRecordService;
use App\Service\FindingNavigation;
use App\Service\FindingFormException;
use App\Service\StudioErrorPage;
use App\Service\UiTranslator;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

final class DisclosureRecordController
{
    public function __construct(private readonly FindingRepository $findings, private readonly DisclosureRecordService $records,
        private readonly CsrfTokenManagerInterface $csrf, private readonly FindingNavigation $navigation, private readonly UiTranslator $i18n,
        private readonly StudioErrorPage $errorPage, private readonly StudioController $studio) {}

    #[Route('/findings/{id}/disclosure-record', name: 'finding_disclosure_record', methods: ['POST'])]
    public function save(string $id, Request $request): Response
    {
        $input = $request->request->all();
        if (!is_string($input['_token'] ?? null) || !$this->csrf->isTokenValid(new CsrfToken('finding_disclosure_record_'.$id, $input['_token']))) {
            $backPath = Uuid::isValid($id) ? $this->navigation->findingReturnPath($id, $input).'#meldung' : '/findings';
            $backLabel = Uuid::isValid($id) ? 'Zurück zum Fall' : 'Zum Bestand';
            return $this->errorPage->render($request, 403, 'Ungültiges Formular. Bitte lade die Seite neu.', $backPath, $backLabel);
        }
        $finding = Uuid::isValid($id) ? $this->findings->find($id) : null;
        if (!$finding instanceof Finding) return $this->errorPage->render($request, 404, 'Fall nicht gefunden.');
        $return = $this->navigation->findingReturnPath($id, $input);
        try {
            if (($input['kind'] ?? null) === 'activity') $this->records->addActivity($finding, $input);
            elseif (($input['kind'] ?? null) === 'reminder') $this->records->reminder($finding, $input);
            else throw new FindingFormException('Ungültige Angaben zur Meldeakte.');
            $message = 'Meldeakte gespeichert. Historische Kontakt- und Versandmarkierungen bleiben unverändert.';
        }
        catch (\Throwable $exception) {
            $form = match ($input['kind'] ?? null) {
                'activity' => 'activity',
                'reminder' => ($input['action'] ?? null) === 'complete' ? 'reminder-complete' : 'reminder',
                default => 'disclosure',
            };
            return $this->studio->renderFindingFormError($id, $request, $form, $exception);
        }
        return new RedirectResponse($return.(str_contains($return, '?') ? '&' : '?').http_build_query(['message' => $this->i18n->trans($message)], '', '&', PHP_QUERY_RFC3986).'#meldung', 303, ['Cache-Control' => 'no-store']);
    }
}
