<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Finding;
use App\Repository\FindingRepository;
use App\Service\FindingFormException;
use App\Service\GmailFollowUpService;
use App\Service\StudioErrorPage;
use App\Service\StudioView;
use App\Service\UiTranslator;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

final class GmailFollowUpController
{
    public function __construct(
        private readonly GmailFollowUpService $followUps,
        private readonly FindingRepository $findings,
        private readonly UiTranslator $i18n,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly StudioErrorPage $errors,
        private readonly StudioController $studio,
    ) {}

    #[Route('/ai/gmail-follow-up', name: 'gmail_follow_up', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $page = max(1, min(1000000, $request->query->getInt('page', 1)));

        return $this->renderQueue($request, $page);
    }

    private function renderQueue(Request $request, int $page, ?FindingFormException $error = null): Response
    {
        $queue = $this->followUps->queue($page);
        $gmailFormError = null;
        if ($error !== null) {
            if (!in_array($request->attributes->get('attempt'), array_column($queue['rows'], 'attempt_id'), true)) {
                return $this->studio->renderFindingFormError($request->attributes->get('id'), $request, 'gmail-follow-up', $error);
            }
            $gmailFormError = [
                'message' => $this->i18n->trans($error->getMessage()),
                'field' => $error->field,
                'draft' => array_filter($request->request->all(), is_string(...)),
            ];
        }
        $languageReturnPath = $error === null
            ? $request->getRequestUri() : '/ai/gmail-follow-up'.($page > 1 ? '?page='.$page : '');
        $locale = $this->i18n->locale();
        $t = $this->i18n->trans(...);
        $formatTime = $this->i18n->formatDateTime(...);
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $csrfField = fn (string $token): string => '<input type="hidden" name="_token" value="'.$escape($this->csrf->getToken($token)->getValue()).'">';
        return StudioView::response('gmail-follow-up', get_defined_vars(), $error === null
            ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    #[Route('/findings/{id}/gmail-follow-up/{attempt}', name: 'gmail_follow_up_resolve', methods: ['POST'])]
    public function resolve(string $id, string $attempt, Request $request): Response
    {
        $input = $request->request->all();
        $finding = Uuid::isValid($id) ? $this->findings->find($id) : null;
        if (!$finding instanceof Finding || !Uuid::isValid($attempt)) {
            return $this->errors->render($request, 404, 'Fall nicht gefunden.');
        }
        $casePath = '/findings/'.$id;
        $fromQueue = ($input['from_queue'] ?? null) === '1';
        $back = $fromQueue ? '/ai/gmail-follow-up' : $casePath.'?tab=disclosure#gmail-tracking';
        if (!is_string($input['_token'] ?? null) || !$this->csrf->isTokenValid(new CsrfToken('gmail_follow_up_'.$id.'_'.$attempt, $input['_token']))) {
            return $this->errors->render($request, 403, 'Ungültiges Formular. Bitte lade die Seite neu.', $back);
        }
        try {
            $round = $this->followUps->resolve($finding, $attempt, $input);
        } catch (FindingFormException $error) {
            if ($error->conflict) {
                return $this->errors->render($request, Response::HTTP_CONFLICT, $error->getMessage(), $back);
            }
            if (!$fromQueue) {
                return $this->studio->renderFindingFormError($id, $request, 'gmail-follow-up', $error);
            }
            $queuePage = $input['queue_page'] ?? null;
            $page = is_string($queuePage) ? max(1, min(1000000, (int) $queuePage)) : 1;
            return $this->renderQueue($request, $page, $error);
        } catch (\DomainException|\App\Service\EmailPreparationException $error) {
            return $this->errors->render($request, 409, 'Der Neuentwurf konnte mit der aktuellen Schreibkonfiguration nicht eingereiht werden.', $back);
        }
        if (($input['reason'] ?? null) === 'wrong_contact') $back = $casePath.'?tab=contacts';
        if ($round !== null) $back = $casePath.'/report-rounds?'.http_build_query(['round' => $round]);
        return new RedirectResponse($back, 303, ['Cache-Control' => 'no-store']);
    }
}
