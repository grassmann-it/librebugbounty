<?php
namespace App\Controller;

use App\Entity\Finding;
use App\Repository\FindingRepository;
use App\Service\ContactResearchError;
use App\Service\ContactResearchQueue;
use App\Service\FindingFormException;
use App\Service\FindingNavigation;
use App\Service\FollowUpService;
use App\Service\ContactLookupRecovery;
use App\Service\ContactResearchCooldown;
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
        private readonly ContactResearchQueue $contacts, private readonly CsrfTokenManagerInterface $csrf,
        private readonly FindingNavigation $navigation, private readonly StudioErrorPage $errorPage, private readonly UiTranslator $i18n, private readonly LoggerInterface $logger) {}

    #[Route('/findings/{id}/follow-up', name: 'finding_follow_up', methods: ['POST'])]
    public function followUp(string $id, Request $request): Response { return $this->change($id, $request, false); }
    #[Route('/findings/{id}/contact-discovery', name: 'finding_contact_discovery', methods: ['POST'])]
    public function discovery(string $id, Request $request): Response { return $this->change($id, $request, true); }

    #[Route('/findings/{id}/hunter-recovery', name: 'finding_hunter_recovery', defaults: ['provider' => 'hunter'], methods: ['POST'])]
    #[Route('/findings/{id}/web-recovery', name: 'finding_web_recovery', defaults: ['provider' => 'ai_web'], methods: ['POST'])]
    public function recoverLookup(string $id, string $provider, Request $request, ContactLookupRecovery $recovery): Response
    {
        $headers = ['Cache-Control' => 'no-store'];
        $input = $request->request->all();
        $prefix = $provider === 'hunter' ? 'hunter' : 'web';
        $wizard = ($input['return_to_wizard'] ?? null) === '1' && Uuid::isValid($id);
        $wizardPath = '/findings/'.rawurlencode($id).'/contact-research?source='.$provider;
        $backPath = $wizard ? $wizardPath.'#lookup-results' : '/findings';
        $backLabel = $wizard ? 'Zur Kontaktrecherche' : 'Zum Bestand';
        $token = $input['_token'] ?? null;
        if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken('finding_'.$prefix.'_recovery_'.$id, $token))) {
            return $this->errorPage->render($request, 403, 'Ungültiges Formular. Bitte lade die Seite neu.', $backPath, $backLabel);
        }
        $finding = Uuid::isValid($id) ? $this->findings->find($id) : null;
        if (!$finding instanceof Finding) return $this->errorPage->render($request, 404, 'Fall nicht gefunden.', '/findings', 'Zum Bestand');
        $lookup = $input['lookup_id'] ?? null;
        $hostname = $input['hostname'] ?? null;
        if (!is_string($lookup) || !Uuid::isValid($lookup) || !is_string($hostname) || !$recovery->resolve($hostname, $lookup, $id, $provider)) {
            $reason = $provider === 'hunter' ? 'Diese Hunter-Abfrage kann nicht mehr aufgelöst werden.' : 'Diese Webrecherche kann nicht mehr aufgelöst werden.';
            return $this->errorPage->render($request, 409, $reason, $backPath, $backLabel);
        }
        if ($wizard) {
            return new RedirectResponse($wizardPath.'&'.$prefix.'_resolved=1#'.$prefix.'-recovery', 303, $headers);
        }
        $return = $this->navigation->findingReturnPath($id, $input);
        return new RedirectResponse($return.(str_contains($return, '?') ? '&' : '?').http_build_query([
            'message' => $this->i18n->trans(ContactLookupRecovery::failure($provider)),
        ], '', '&', PHP_QUERY_RFC3986).'#kontakte', 303, $headers);
    }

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
                $this->contacts->enqueue($finding, $input['provider'], $input);
                $message = 'Kontaktrecherche vorgemerkt. Vorschläge erscheinen nach dem Abruf in der Kontaktakte.';
            } else {
                if (!is_string($input['revision'] ?? null)) throw new FindingFormException('Ungültige Formularrevision. Bitte lade die Seite neu.');
                $this->followUp->save($finding, $input);
                $message = 'Nachverfolgung gespeichert. Die fachliche Bewertung bleibt unverändert.';
            }
        } catch (\Throwable $exception) {
            $kind = 'error';
            $message = match (true) {
                $exception instanceof FindingFormException => $exception->getMessage(),
                $exception instanceof ContactResearchCooldown => $exception->notice($this->i18n),
                default => null,
            };
            if ($message === null && $discovery && $exception instanceof \LogicException) {
                $message = ContactResearchError::safe($exception->getMessage());
            }
            if ($message === null) {
                $message = $discovery ? ContactResearchError::GENERIC : 'Die Nachverfolgung konnte nicht gespeichert werden.';
                $this->logger->error('Finding work action failed: {exception}', ['exception' => $exception]);
            }
        }
        return new RedirectResponse($return.(str_contains($return, '?') ? '&' : '?').http_build_query([$kind => $this->i18n->trans($message)], '', '&', PHP_QUERY_RFC3986).($discovery ? '#kontakte' : '#nachverfolgung'), 303, ['Cache-Control' => 'no-store']);
    }
}
