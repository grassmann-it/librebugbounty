<?php

namespace App\Service;

use App\Cribrum\CribrumClassifier;
use App\Cribrum\ObservationInput;
use App\Entity\HttpObservation;
use Psr\Log\LoggerInterface;

/** Read-only evaluation of local evidence; never persists suggestions or calls a target. */
final class ObservationDiagnostics
{
    public function __construct(
        private readonly CribrumObservationStore $observations,
        private readonly CribrumClassifier $classifier,
        private readonly LoggerInterface $logger,
        private readonly UiTranslator $i18n,
    ) {
    }

    public function inspect(HttpObservation $observation): array
    {
        $view = [
            'id' => $observation->getId(),
            'pocRevision' => $observation->getPocRevision(),
            'stored' => $observation->getClassification(),
            'current' => null, 'rules' => [], 'errors' => [], 'warnings' => [],
            'active' => $this->classifier->configuration(),
            'rawBytes' => $observation->getRawBytes(), 'domBytes' => $observation->getDomBytes(),
            'truncated' => $observation->getRawTruncated() || $observation->getDomTruncated(),
        ];
        $transportError = $observation->getMetadata()['error'] ?? null;
        if (is_string($transportError)) {
            $view['errors'][] = $this->i18n->trans('Die technische Prüfung konnte nicht abgeschlossen werden.');
        }
        if (($view['stored']['classifierVersion'] ?? null) === 'cribrum-error') {
            $view['stored']['diagnostics'] = [$this->i18n->trans('Die Klassifikation konnte nicht abgeschlossen werden.')];
        }
        $context = $observation->getMetadata()['classificationContext'] ?? null;
        if (!is_array($context) || !is_string($context['url'] ?? null)
            || !array_key_exists('payload', $context) || !array_key_exists('expectedEvidence', $context)
            || !is_bool($context['dialogSeen'] ?? null) || !array_key_exists('dialogText', $context)) {
            $view['warnings'][] = $this->i18n->trans('Ältere Beobachtung ohne gespeicherten Klassifikationskontext. Die aktuelle Auswertung wurde übersprungen. Das gespeicherte Ergebnis bleibt erhalten.');
            return $view;
        }
        try {
            $contents = $this->observations->load($observation);
            $rules = [];
            $result = $this->classifier->classify(ObservationInput::fromArray([
                ...$context, ...$contents,
                'contentType' => $observation->getContentType(),
                'httpStatus' => $observation->getHttpStatus(), 'finalUrl' => $observation->getFinalUrl(),
            ]), $rules);
            $view['current'] = $result->toArray();
            $view['rules'] = $rules;
            $view['errors'] = [...$view['errors'], ...$result->diagnostics];
        } catch (\Throwable $error) {
            $this->logger->error('Local observation diagnostics failed: {exception}', ['exception' => $error]);
            $view['errors'][] = $this->i18n->trans('Die Diagnose konnte nicht abgeschlossen werden.');
        }

        return $view;
    }
}
