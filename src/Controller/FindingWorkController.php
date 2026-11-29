<?php
namespace App\Controller;

use App\Entity\Finding;
use App\Repository\FindingRepository;
use App\Service\ContactDiscoveryService;
use App\Service\FindingFormException;
use App\Service\FindingNavigation;
use App\Service\FollowUpService;
use App\Service\StudioErrorPage;
use App\Service\UiTranslator;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

final class FindingWorkController
{
    public function __construct(private readonly FindingRepository $findings, private readonly FollowUpService $followUp,
        private readonly ContactDiscoveryService $contacts, private readonly CsrfTokenManagerInterface $csrf,
        private readonly FindingNavigation $navigation, private readonly StudioErrorPage $errorPage, private readonly UiTranslator $i18n,
        private readonly LoggerInterface $logger) {}

    #[Route('/findings/{id}/follow-up', name: 'finding_follow_up', methods: ['POST'])]
    public function followUp(string $id, Request $request): Response { return $this->change($id, $request, false); }
    #[Route('/findings/{id}/contact-discovery', name: 'finding_contact_discovery', methods: ['POST'])]
    public function discovery(string $id, Request $request): Response { return $this->change($id, $request, true); }

    private function change(string $id, Request $request, bool $discovery): Response
    {
        $input = $request->request->all();
        $token = $input['_token'] ?? null;
        if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken(($discovery ? 'finding_contact_discovery_' : 'finding_follow_up_').$id, $token))) return $this->errorPage->render($request, 403, 'Ungültiges Formular. Bitte lade die Seite neu.', '/findings', 'Zum Bestand');
        $finding = Uuid::isValid($id) ? $this->findings->find($id) : null;
        if (!$finding instanceof Finding) return $this->errorPage->render($request, 404, 'Fall nicht gefunden.', '/findings', 'Zum Bestand');
        $return = $this->navigation->findingReturnPath($id, $input, $discovery ? 'contacts' : 'disclosure');
        $kind = 'message';
        try {
            if ($discovery) {
                if (!is_string($input['provider'] ?? null)) throw new FindingFormException('Unbekannter Kontaktanbieter.');
                $this->contacts->discover($finding, $input['provider']);
                $message = 'Kontaktvorschläge aktualisiert. Wiederholte Anfragen innerhalb einer Minute werden zusammengefasst.';
            } else {
                if (!is_string($input['revision'] ?? null)) throw new FindingFormException('Ungültige Formularrevision. Bitte lade die Seite neu.');
                $this->followUp->save($finding, $input);
                $message = 'Nachverfolgung gespeichert. Die fachliche Bewertung bleibt unverändert.';
            }
        } catch (FindingFormException $exception) {
            $kind = 'error';
            $message = $exception->getMessage();
        } catch (\Throwable $exception) {
            $kind = 'error';
            $message = $discovery ? 'Die Diagnose konnte nicht abgeschlossen werden.' : 'Die Nachverfolgung konnte nicht gespeichert werden.';
            $this->logger->error('Finding work action failed: {exception}', ['exception' => $exception]);
        }
        return new RedirectResponse($return.(str_contains($return, '?') ? '&' : '?').http_build_query([$kind => $this->i18n->trans($message)], '', '&', PHP_QUERY_RFC3986).($discovery ? '#kontakte' : '#nachverfolgung'), 303, ['Cache-Control' => 'no-store']);
    }
}
