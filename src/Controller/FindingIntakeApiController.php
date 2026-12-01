<?php

namespace App\Controller;

use App\Doctrine\SqliteDriver;
use App\Dto\FindingCreateResult;
use App\Entity\Finding;
use App\Repository\FindingRepository;
use App\Service\FindingService;
use App\Service\IntakeReceiptConflict;
use App\Service\IntakeReceiptGone;
use App\Service\IntakeStatusService;
use App\Service\IntakeActivityService;
use App\Service\UiTranslator;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

#[Route(path: '/api/findings')]
final class FindingIntakeApiController
{
    private const MAX_STATUS_IDS = 50;
    private const MAX_BATCH_ENTRIES = 25;
    private const INVALID_URL = 'Die URL oder ihre Domain ist ungültig.';
    private const INVALID_KEY = 'Für die Erfassung ist eine gültige Anfrage-ID erforderlich.';
    private const RECEIPT_CONFLICT = 'Diese Anfrage-ID wurde bereits mit anderen Erfassungsdaten verwendet.';
    private const RECEIPT_GONE = 'Der bereits gespeicherte Fall wurde inzwischen entfernt.';

    public function __construct(
        private readonly FindingService $findingService,
        private readonly FindingRepository $findings,
        private readonly IntakeStatusService $intakeStatus,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly UiTranslator $i18n,
        private readonly IntakeActivityService $activity,
    ) {
    }

    #[Route(name: 'api_finding_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $parameters = $this->authorizedPayload($request);
        if ($parameters instanceof JsonResponse) return $parameters;

        try {
            $clientId = $this->clientId($request->headers->get('Idempotency-Key'));
            $input = $this->intakeInput($parameters);
        } catch (\InvalidArgumentException $error) {
            return $this->error($error->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $receipt = $this->store($request, $input, $clientId);
        } catch (IntakeReceiptConflict) {
            return $this->error(self::RECEIPT_CONFLICT, Response::HTTP_CONFLICT);
        } catch (IntakeReceiptGone) {
            return $this->error(self::RECEIPT_GONE, Response::HTTP_GONE);
        } catch (\InvalidArgumentException) {
            return $this->error(self::INVALID_URL, Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $error) {
            return $this->storageError($error);
        }

        $stored = $receipt['result']->created;
        return $this->json(['outcome' => $stored ? 'stored' : 'duplicate'] + $this->receiptBody($receipt),
            $stored ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    #[Route(path: '/{id}/intake-configuration', name: 'api_finding_intake_configuration', methods: ['GET', 'PATCH'])]
    public function intakeConfiguration(string $id, Request $request): JsonResponse
    {
        if ($request->isMethod('PATCH')) {
            $parameters = $this->authorizedPayload($request, 'finding_intake_configuration');
            if ($parameters instanceof JsonResponse) return $parameters;
        }
        $finding = Uuid::isValid($id) ? $this->findings->find(Uuid::fromString($id)->toRfc4122()) : null;
        if (!$finding instanceof Finding) {
            return $this->error('Fall nicht gefunden.', Response::HTTP_NOT_FOUND);
        }

        $link = ['detailUrl' => '/findings/'.$finding->getId()];
        try {
            if ($request->isMethod('PATCH')) {
                $changes = $expectedPrevious = [];
                $previous = $parameters['expectedPrevious'] ?? [];
                if (!is_array($previous)) throw new \InvalidArgumentException('Der Anfrageinhalt ist kein gültiges JSON-Objekt.');
                foreach (['annotate', 'declaredType', 'payload'] as $field) {
                    if (array_key_exists($field, $parameters)) {
                        $changes[$field] = $this->stringParameter($parameters, $field);
                        $expectedPrevious[$field] = $this->stringParameter($previous, $field, required: true);
                    }
                }
                $editable = $this->findingService->updateIntakeConfiguration($finding, $changes, $expectedPrevious);
            } else {
                $editable = $this->findingService->canUpdateIntakeConfiguration($finding);
            }
        } catch (\InvalidArgumentException $error) {
            return $this->error($error->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\UnexpectedValueException $error) {
            return $this->json($this->errorBody($error->getMessage()) + $link, Response::HTTP_CONFLICT);
        } catch (\Throwable $error) {
            return $this->storageError($error);
        }
        if ($editable === null) return $this->error('Fall nicht gefunden.', Response::HTTP_NOT_FOUND);
        if (!$editable) {
            return $this->json($this->errorBody('Der Fall wurde bereits bewertet oder gemeldet. Öffne den Fall, um die Angaben zu prüfen.') + $link, Response::HTTP_CONFLICT);
        }

        return $this->json(['id' => $finding->getId(), 'url' => $finding->getUrl()] + $link + $this->findingService->intakeConfiguration($finding));
    }

    #[Route(path: '/batch', name: 'api_finding_create_batch', methods: ['POST'])]
    public function createBatch(Request $request): JsonResponse
    {
        $parameters = $this->authorizedPayload($request);
        if ($parameters instanceof JsonResponse) return $parameters;

        $entries = $parameters['entries'] ?? null;
        if (!is_array($entries) || !array_is_list($entries) || $entries === [] || count($entries) > self::MAX_BATCH_ENTRIES) {
            return $this->error('Die Erfassungsliste muss 1 bis 25 Einträge enthalten.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $results = $valid = [];
        foreach ($entries as $index => $entry) {
            try {
                if (!is_array($entry)) throw new \InvalidArgumentException('Der Anfrageinhalt ist kein gültiges JSON-Objekt.');
                $valid[$index] = [$this->intakeInput($entry), $this->clientId($entry['idempotencyKey'] ?? null, required: true)];
            } catch (\InvalidArgumentException $error) {
                $results[$index] = $this->invalidEntry($error->getMessage());
            }
        }

        try {
            $receipts = $valid === [] ? [] : $this->findingService->storeFindingsAtomically(function () use ($request, $valid, &$results): array {
                $receipts = [];
                foreach ($valid as $index => [$input, $clientId]) {
                    try {
                        $receipts[$index] = $this->store($request, $input, $clientId);
                    } catch (IntakeReceiptConflict) {
                        $results[$index] = $this->invalidEntry(self::RECEIPT_CONFLICT) + ['status' => Response::HTTP_CONFLICT];
                    } catch (IntakeReceiptGone) {
                        $results[$index] = $this->invalidEntry(self::RECEIPT_GONE) + ['status' => Response::HTTP_GONE];
                    } catch (\InvalidArgumentException) {
                        $results[$index] = $this->invalidEntry(self::INVALID_URL);
                    }
                }
                return $receipts;
            });
        } catch (\Throwable $error) {
            return $this->storageError($error);
        }

        foreach ($receipts as $index => $receipt) {
            $result = $receipt['result'];
            $results[$index] = [
                'outcome' => $result->created && !$result->replayed ? 'created' : 'duplicate',
                'stored' => $result->created,
            ] + $this->receiptBody($receipt);
        }
        ksort($results);
        return $this->json(['results' => array_values($results)]);
    }

    private function authorizedPayload(Request $request, string $tokenId = 'finding_create'): array|JsonResponse
    {
        try {
            $parameters = $request->getPayload()->all();
        } catch (JsonException) {
            return $this->error('Der Anfrageinhalt ist kein gültiges JSON-Objekt.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $token = $parameters['_token'] ?? null;
        try {
            $valid = is_string($token) && $this->csrf->isTokenValid(new CsrfToken($tokenId, $token));
        } catch (\Throwable) {
            return $this->storageError();
        }

        return $valid ? $parameters : $this->error(
            'Das Formular ist abgelaufen oder ungültig. Bitte lade die Seite neu.', Response::HTTP_FORBIDDEN,
        );
    }

    private function clientId(mixed $key, bool $required = false): ?string
    {
        if ($key === null && !$required) return null;
        if (!is_string($key) || !Uuid::isValid($key)) throw new \InvalidArgumentException(self::INVALID_KEY);
        return Uuid::fromString($key)->toRfc4122();
    }

    private function intakeInput(array $parameters): array
    {
        $url = $this->stringParameter($parameters, 'url', required: true);
        $payload = trim($this->stringParameter($parameters, 'payload'));
        $notes = $this->stringParameter($parameters, 'annotate');
        $declaredType = $this->stringParameter($parameters, 'declaredType');
        $browserIntake = $parameters['browserIntake'] ?? false;
        if (!in_array($browserIntake, [false, true, '1'], true)) {
            throw new \InvalidArgumentException('Eingabefelder müssen Text enthalten.');
        }

        return [$url, $payload, $notes, $declaredType, (bool) $browserIntake];
    }

    private function store(Request $request, array $input, ?string $clientId): array
    {
        [$url, $payload, $notes, $declaredType, $browserIntake] = $input;
        $create = fn (?callable $recorder = null, ?callable $aroundCreate = null): FindingCreateResult => $this->findingService->createIntakeFinding(
            url: $url, expectedEvidence: $payload !== '' ? $payload : null,
            privateNotes: $notes !== '' ? $notes : null, onResult: $recorder,
            declaredType: $declaredType !== '' ? $declaredType : null, aroundCreate: $aroundCreate,
        );
        $scope = $browserIntake ? $this->activity->browserId($request, true) : null;
        if ($scope !== null || $clientId !== null) {
            $requestHash = $clientId === null ? null : hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
            return $this->activity->capture($scope, $create, clientId: $clientId, requestHash: $requestHash) + ['scope' => $scope];
        }

        return ['result' => $create()];
    }

    private function receiptBody(array $receipt): array
    {
        $finding = $receipt['result']->finding;
        $body = [
            'finding' => [
                'id' => $finding->getId(),
                'url' => $finding->getUrl(),
                'detailUrl' => '/findings/'.$finding->getId(),
            ] + $this->findingService->intakeConfiguration($finding),
        ];
        if (isset($receipt['sessionId'])) {
            $body += [
                'intakeSessionId' => $receipt['sessionId'],
                'intakeSessionGeneration' => $receipt['generation'],
                'intakeScopeId' => $receipt['scope'],
            ];
        }
        try {
            $body['status'] = $this->intakeStatus->status($finding);
        } catch (\Throwable) {
            // A status projection can be retried via GET after the durable receipt.
        }

        return $body;
    }

    private function invalidEntry(string $message): array
    {
        return ['outcome' => 'invalid'] + $this->errorBody($message);
    }

    #[Route(path: '/status', name: 'api_finding_status', methods: ['GET'])]
    public function status(Request $request): JsonResponse
    {
        try {
            $ids = $this->statusIds($request);
            if ($ids === []) {
                throw new \InvalidArgumentException('Mindestens eine Finding-ID ist erforderlich.');
            }
            if (count($ids) > self::MAX_STATUS_IDS) {
                return $this->error(
                    'Höchstens {count} Finding-IDs können gleichzeitig gelesen werden.',
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    ['count' => self::MAX_STATUS_IDS],
                );
            }
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $foundById = [];
            foreach ($this->findings->findBy(['id' => $ids]) as $finding) {
                $foundById[$finding->getId()] = $finding;
            }

            $statuses = [];
            $missingIds = [];
            foreach ($ids as $id) {
                $finding = $foundById[$id] ?? null;
                if (!$finding instanceof Finding) {
                    $missingIds[] = $id;
                    continue;
                }
                $statuses[] = $this->intakeStatus->status($finding);
            }

            return $this->json([
                'findings' => $statuses,
                'missingIds' => $missingIds,
            ]);
        } catch (\Throwable) {
            return $this->error(
                'Die Ergebnisstände konnten nicht gelesen werden.',
                Response::HTTP_INTERNAL_SERVER_ERROR,
            );
        }
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function stringParameter(array $parameters, string $name, bool $required = false): string
    {
        if (!array_key_exists($name, $parameters)) {
            if ($required) {
                throw new \InvalidArgumentException('Ein erforderliches Textfeld fehlt.');
            }

            return '';
        }
        if (!is_string($parameters[$name])) {
            throw new \InvalidArgumentException('Eingabefelder müssen Text enthalten.');
        }

        return $parameters[$name];
    }

    /** @return list<string> */
    private function statusIds(Request $request): array
    {
        $raw = $request->query->all()['ids'] ?? [];
        if (is_string($raw)) {
            $raw = [$raw];
        }
        if (!is_array($raw)) {
            throw new \InvalidArgumentException('Die Finding-IDs müssen als Liste übergeben werden.');
        }

        $ids = [];
        foreach ($raw as $id) {
            if (!is_string($id) || !Uuid::isValid($id)) {
                throw new \InvalidArgumentException('Alle Finding-IDs müssen gültige UUIDs sein.');
            }
            $canonical = Uuid::fromString($id)->toRfc4122();
            $ids[$canonical] = true;
        }

        return array_keys($ids);
    }

    private function json(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, [
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @param array<string, int|float|string> $parameters */
    private function error(string $message, int $status, array $parameters = []): JsonResponse
    {
        return $this->json($this->errorBody($message, $parameters), $status);
    }

    private function errorBody(string $message, array $parameters = []): array
    {
        return [
            'error' => $this->i18n->trans($message, $parameters),
            'errorKey' => $message,
            'errorParameters' => $parameters,
        ];
    }

    private function storageError(?\Throwable $error = null): JsonResponse
    {
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof LockWaitTimeoutException && SqliteDriver::isLockCode((int) $cause->getCode())) {
                $response = $this->error('Die Datenbank ist gerade belegt. Bitte versuche es in wenigen Sekunden erneut.', Response::HTTP_SERVICE_UNAVAILABLE);
                $response->headers->set('Retry-After', '5');
                return $response;
            }
        }
        return $this->error(
            'Die Speicherung konnte nicht bestätigt werden. Bitte prüfe den Bestand, bevor du die Eingabe erneut sendest.',
            Response::HTTP_INTERNAL_SERVER_ERROR,
        );
    }
}
