<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\{DisclosureStageOverview, DisclosureStageQueue, OperatorBundleDecision, StudioView, UiTranslator};
use Symfony\Component\HttpFoundation\{RedirectResponse, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};

final class OperatorBundleController
{
    public const PATH = '/ai/disclosure/operator-bundles/';

    public function __construct(
        private readonly OperatorBundleDecision $decisions,
        private readonly DisclosureStageQueue $stages,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly UiTranslator $i18n,
    ) {}

    #[Route(self::PATH.'{id}', name: 'operator_bundle_decision', requirements: ['id'=>'[a-f0-9]{64}'], methods: ['GET','POST'])]
    public function decision(string $id, Request $request): Response
    {
        $error = null;
        $submittedMembers = [];
        $status = 200;
        $path = self::PATH.$id;
        $back = DisclosureStageOverview::PATH.'?stage=decision';
        if ($request->isMethod('POST')) {
            $post = $request->request->all();
            if (!is_string($post['_token'] ?? null) || !$this->csrf->isTokenValid(new CsrfToken('operator_bundle_'.$id, $post['_token']))) {
                return new Response($this->i18n->trans('Formular abgelaufen.'), 403, ['Cache-Control'=>'no-store']);
            }
            $revision = $post['revision'] ?? null;
            $action = $post['decision'] ?? null;
            $selected = $post['members'] ?? [];
            if (is_array($selected)) $submittedMembers = array_filter($selected, 'is_string');
            try {
                if (!is_string($revision) || !ctype_digit($revision) || (string) (int) $revision !== $revision
                    || !is_string($action) || !is_array($selected)) throw new \DomainException('selection');
                $this->stages->decideOperatorBundle($id, (int) $revision, $action, $selected);
                return new RedirectResponse($path, 303, ['Cache-Control'=>'no-store']);
            } catch (\DomainException $exception) {
                $error = $exception->getMessage();
                $status = $error === 'selection' ? 400 : 409;
            }
        }
        $proposal = $this->decisions->get($id);
        $active = $proposal !== null && ($proposal['status'] === 'pending' || $proposal['status'] === 'assessed' || $proposal['decision'] === 'defer')
            && $proposal['status'] !== 'superseded';
        $current = $active ? $this->decisions->current($proposal) : null;
        $leadOptions = [];
        if ($proposal !== null) {
            try {
                $leadOptions = $this->stages->operatorBundleLeadOptions($proposal, !empty($current['ready']));
            } catch (\DomainException $exception) {
                $error ??= $exception->getMessage();
                $status = 409;
                $current = null;
            }
        }
        $token = $active ? $this->csrf->getToken('operator_bundle_'.$id)->getValue() : '';
        $t = $this->i18n->trans(...);
        $locale = $this->i18n->locale();
        $languageReturnPath = $path;
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return StudioView::response('operator-bundle-decision', get_defined_vars(), $proposal === null ? 404 : $status);
    }
}
