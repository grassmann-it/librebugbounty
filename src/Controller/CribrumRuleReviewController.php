<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\CribrumRuleReviewService;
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

final class CribrumRuleReviewController
{
    public function __construct(
        private readonly CribrumRuleReviewService $rules,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly UiTranslator $i18n,
        private readonly StudioErrorPage $errorPage,
    ) {}

    #[Route('/settings/cribrum/rule-review', name: 'cribrum_rule_review', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $query = $request->query->all();
        $status = $query['status'] ?? 'pending';
        $page = $query['page'] ?? '1';
        if (!in_array($status, ['pending', 'reviewed'], true)
            || !is_string($page) || preg_match('/^[1-9][0-9]{0,5}$/D', $page) !== 1) {
            return $this->errorPage->render($request, 400, 'Ungültige Auswahl.', '/settings/cribrum/rule-review', 'Filter zurücksetzen');
        }
        return $this->render($request, $status, (int) $page, resolved: ($query['resolved'] ?? null) === '1');
    }

    #[Route('/settings/cribrum/rule-review/{id}', name: 'cribrum_rule_review_resolve', methods: ['POST'])]
    public function resolve(string $id, Request $request): Response
    {
        $input = $request->request->all();
        // Stay on the reviewed page and keep the typed note when the submission fails.
        $page = is_string($input['page'] ?? null) && preg_match('/^[1-9][0-9]{0,5}$/D', $input['page']) === 1 ? (int) $input['page'] : 1;
        $draft = ['id' => $id, 'note' => is_string($input['note'] ?? null) ? $input['note'] : ''];
        if (!Uuid::isValid($id) || !is_string($input['_token'] ?? null)
            || !is_string($input['revision'] ?? null) || preg_match('/^[1-9][0-9]{0,8}$/D', $input['revision']) !== 1
            || !is_string($input['note'] ?? null) || mb_strlen($input['note']) > 2000) {
            return $this->render($request, 'pending', $page, $this->i18n->trans('Ungültige Prüfnotiz.'), 400, $draft);
        }
        if (!$this->csrf->isTokenValid(new CsrfToken('cribrum_rule_review_'.$id, $input['_token']))) {
            return $this->render($request, 'pending', $page, $this->i18n->trans('Die Prüfung wurde nicht gespeichert. Formular bitte neu laden.'), 403, $draft);
        }
        try {
            // "0" is a valid note; only whitespace-only input means "no note".
            $note = trim($input['note']);
            $this->rules->resolve($id, (int) $input['revision'], $note === '' ? null : $note);
        } catch (\UnexpectedValueException) {
            return $this->render($request, 'pending', $page, $this->i18n->trans('Dieser Regelhinweis wurde inzwischen geändert. Bitte neu laden.'), 409, $draft);
        } catch (\InvalidArgumentException) {
            return $this->render($request, 'pending', $page, $this->i18n->trans('Ungültige Prüfnotiz.'), 400, $draft);
        }
        return new RedirectResponse('/settings/cribrum/rule-review?'.http_build_query(['status' => 'pending', 'page' => $page, 'resolved' => 1]).'#rule-review-list', 303);
    }

    /** @param array{id: string, note: string}|null $draft */
    private function render(Request $request, string $status, int $page, ?string $error = null, int $httpStatus = 200, ?array $draft = null, bool $resolved = false): Response
    {
        $available = $this->rules->available();
        $result = $available ? $this->rules->list($status, 25, ($page - 1) * 25) : ['rows' => [], 'total' => 0];
        // Resolving the last hint of the last page keeps the list position on the new last page.
        if ($available && $result['rows'] === [] && $result['total'] > 0 && $page > 1) {
            $page = intdiv($result['total'] - 1, 25) + 1;
            $result = $this->rules->list($status, 25, ($page - 1) * 25);
        }
        $locale = $this->i18n->locale();
        $t = fn (string $key, array $parameters = []): string => $this->i18n->trans($key, $parameters);
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $formatTime = fn (?\DateTimeInterface $at, bool $seconds = false): string => $this->i18n->formatDateTime($at, $seconds);
        $i18nJson = $this->i18n->browserCatalogJson();
        $ruleToken = fn (string $id): string => $this->csrf->getToken('cribrum_rule_review_'.$id)->getValue();
        // A failed POST renders here too; switching language must reopen the list, not the form target.
        $languageReturnPath = '/settings/cribrum/rule-review?'.http_build_query(['status' => $status, 'page' => $page]);
        return StudioView::response('rule-review', get_defined_vars(), $available ? $httpStatus : 503, ['Cache-Control' => 'no-store']);
    }
}
