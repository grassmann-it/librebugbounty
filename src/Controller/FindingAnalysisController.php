<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Finding;
use App\Repository\FindingRepository;
use App\Service\ErrorLeadReview;
use App\Service\FindingAnalysisStore;
use App\Service\FindingAnalysisSuggestion;
use App\Service\FindingFormException;
use App\Service\FindingNavigation;
use App\Service\StudioErrorPage;
use App\Service\UiTranslator;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

final class FindingAnalysisController
{
    public function __construct(
        private readonly FindingRepository $findings,
        private readonly FindingAnalysisStore $analyses,
        private readonly FindingAnalysisSuggestion $suggestions,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly FindingNavigation $navigation,
        private readonly StudioErrorPage $errors,
        private readonly UiTranslator $i18n,
        private readonly ErrorLeadReview $errorLeads,
    ) {}

    #[Route('/findings/{id}/analysis', name: 'finding_analysis', methods: ['POST'])]
    public function change(string $id, Request $request): Response
    {
        $form = $request->request;
        $input = $form->all();
        $page = $this->navigation->findingReturnPath($id, $input, 'analysis').'#befundanalyse';
        $review = $this->navigation->listReturnPath($input['return_to'] ?? null);
        if (($input['return_review'] ?? null) === '1' && $review !== null && str_starts_with($review, '/review')) {
            $page = $review;
        }
        $token = $input['_token'] ?? null;
        if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken('finding_analysis_'.$id, $token))) {
            return $this->errors->render($request, 403, 'Formular abgelaufen.', $page, 'Zurück zum Fall');
        }
        $finding = Uuid::isValid($id) ? $this->findings->find($id) : null;
        if (!$finding instanceof Finding) {
            return $this->errors->render($request, 404, 'Fall nicht gefunden.');
        }

        try {
            $revision = $form->getString('revision');
            match ($form->getString('action')) {
                'accept-error-lead', 'reject-error-lead' => $this->errorLeads->decide($finding, $form->getString('proposal'),
                    $revision, $form->getString('action') === 'accept-error-lead'),
                'correct' => $this->analyses->correct($finding, $revision, $form->getString('field'), $form->getString('value')),
                'suggest' => $this->suggestions->run($finding, $this->i18n->locale(), $revision),
                'inventory-suggest' => $this->suggestions->run($finding, $this->i18n->locale()),
                'accept-suggestion', 'reject-suggestion' => $this->analyses->decideProposal($finding, $revision,
                    $form->getString('proposal', 'feature'), $form->getString('action') === 'accept-suggestion', $this->i18n),
                default => throw new FindingFormException('Ungültige Formularfelder.'),
            };
        } catch (BadRequestException) {
            return $this->errors->render($request, 400, 'Ungültige Formularfelder.', $page, 'Zurück zum Fall');
        } catch (FindingFormException $error) {
            return $this->errors->render($request, $error->conflict ? 409 : 422, $error->getMessage(), $page, 'Zurück zum Fall');
        } catch (\DomainException $error) {
            return $this->errors->render($request, 409, 'stages.'.$error->getMessage(), $page, 'Zurück zum Fall');
        }

        return new RedirectResponse($page, 303, ['Cache-Control' => 'no-store']);
    }
}
