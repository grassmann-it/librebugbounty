<?php

namespace App\Controller;

use App\Entity\Finding;
use App\Entity\HttpObservation;
use App\Service\ObservationDiagnostics;
use App\Service\StudioErrorPage;
use App\Service\StudioView;
use App\Service\UiTranslator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

final class ObservationDiagnosticsController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ObservationDiagnostics $diagnostics,
        private readonly UiTranslator $i18n,
        private readonly StudioErrorPage $errorPage,
        private readonly \App\Service\FindingNavigation $navigation,
    ) {
    }

    #[Route('/findings/{id}/diagnostics', name: 'observation_diagnostics', methods: ['GET'])]
    public function show(string $id, Request $request): Response
    {
        $headers = ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'];
        $finding = Uuid::isValid($id) ? $this->entityManager->find(Finding::class, $id) : null;
        if (!$finding instanceof Finding) {
            return $this->errorPage->render($request, 404, 'Fall nicht gefunden.');
        }
        $observations = $this->entityManager->getRepository(HttpObservation::class)->findBy(
            ['finding' => $finding], ['createdAt' => 'DESC', 'id' => 'DESC'], 100,
        );
        $selected = null;
        $requested = $request->query->all()['observation'] ?? '';
        $returnTo = $this->navigation->listReturnPath($request->query->all()['return_to'] ?? null);
        $findingBack = $this->navigation->findingReturnPath($id, ['return_to' => $returnTo], 'technical');
        $backPath = '/findings/'.rawurlencode($id).'/diagnostics';
        if (!is_string($requested)) {
            return $this->errorPage->render($request, 400, 'Ungültige Auswahl.', $backPath, 'Zurück zur Diagnose');
        }
        if ($requested !== '') {
            $selected = Uuid::isValid($requested) ? $this->entityManager->find(HttpObservation::class, $requested) : null;
            if (!$selected instanceof HttpObservation || $selected->getFinding()->getId() !== $id) {
                return $this->errorPage->render($request, 404, 'Die gewählte Beobachtung gehört nicht zu diesem Fall.',
                    $backPath, 'Zurück zur Diagnose');
            }
        } else {
            $selected = $observations[0] ?? null;
        }
        $diagnostic = $selected === null ? null : $this->diagnostics->inspect($selected);
        $t = fn (string $key, array $parameters = []): string => $this->i18n->trans($key, $parameters);
        $formatTime = fn (\DateTimeInterface $value): string => $this->i18n->formatDateTime($value, true);
        $formatNumber = fn (int $value): string => $this->i18n->formatNumber($value);
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $json = static fn (mixed $value): string => json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '';
        $locale = $this->i18n->locale();
        return StudioView::response('observation-diagnostics', get_defined_vars(), 200, [...$headers, 'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => "default-src 'none'; style-src 'self'; font-src 'self'; script-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'",
        ]);
    }
}
