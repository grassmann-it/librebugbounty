<?php

declare(strict_types=1);

namespace App\Service;

use App\Cribrum\Taxonomy;
use App\Entity\Finding;
use App\Entity\HttpObservation;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

final class FindingAnalysisObservation
{
    private const HEADERS = ['content-type', 'server', 'x-powered-by', 'x-generator', 'x-aspnet-version',
        'x-aspnetmvc-version', 'x-content-type-options', 'x-frame-options', 'referrer-policy'];

    public function __construct(
        private readonly EntityManagerInterface $entities,
        private readonly CribrumObservationStore $observations,
        private readonly CribrumClaimService $claims,
        private readonly ReportProjectionService $reports,
    ) {}

    public static function currentId(Connection $db, string $finding, array $request, ?string $preferredId = null): ?string
    {
        $params = json_decode($request['request_params'] ?? 'null', true);
        if ($request['request_params'] !== null && !is_array($params)) return null;
        $pin = WorkerProofResolver::requestContextHashFromValues($request['method'], $params, $request['payload'], $request['expected_evidence']);
        // Same ordering as CribrumObservationStore::latestStoredId(): an evidence-bound manual claim pins its observation.
        $id = $db->fetchOne("SELECT id FROM http_observation
            WHERE finding_id = ? AND poc_revision = ? AND artifact_sha256 IS NOT NULL
                AND CASE WHEN json_valid(metadata) THEN
                    COALESCE(json_extract(metadata, '$.requestUrl'), json_extract(metadata, '$.classificationContext.url')) = ?
                    AND json_extract(metadata, '$.requestContextSha256') = ?
                END
            ORDER BY id IS ? DESC, created_at DESC, id DESC LIMIT 1",
            [$finding, $request['poc_revision'], $request['poc_url'] ?? $request['url'], $pin, $preferredId]);

        return $id === false ? null : $id;
    }

    public function input(Finding $finding, array $analysis, string $language, int $limit): array
    {
        $protected = self::protectedValues($finding);
        $fields = $analysis['fields'];
        $endpoint = $fields['endpoint']['value'];
        if ($endpoint !== null && BrowserDiagnostics::redactObservationText($endpoint, $protected) !== $endpoint) $endpoint = null;

        $parameters = array_values(array_filter($fields['parameter']['value'] ?? [], static fn (string $name): bool =>
            !preg_match('/(?:token|secret|passw(?:or)?d|cookie|session|authorization|api[_-]?key|csrf|nonce)/i', $name)
            && BrowserDiagnostics::redactObservationText($name, $protected) === $name));
        $claims = [];
        $db = $this->entities->getConnection();
        foreach ($this->claims->readClaims($finding) as $claim) {
            if (!$claim['claimCurrent']) continue;
            $rules = $db->fetchOne('SELECT rule_ids FROM finding_claim_revision WHERE finding_id=? AND claim=? AND revision=?',
                [$finding->getId(), $claim['claim'], $claim['revision']]);
            $claims[] = ['claim' => $claim['claim'], 'status' => $claim['state'], 'source' => $claim['source'], 'ruleIds' => $this->codes(json_decode($rules ?: '[]', true) ?? [])];
        }
        $observation = $analysis['observationId'] === null ? null : $this->entities->find(HttpObservation::class, $analysis['observationId']);
        $cribrum = ['claims' => $claims, 'findings' => []];
        $evidence = null;
        if ($observation instanceof HttpObservation) {
            $body = $this->observations->load($observation);
            $spans = [];
            $cribrum['findings'] = $this->findings($finding, $observation, $body['domText'] !== null, $spans);
            $headers = array_intersect_key($observation->getMetadata()['headers'] ?? [], array_flip(self::HEADERS));
            $evidence = ['status' => $observation->getHttpStatus(), 'headers' => [], 'excerpts' => []];
            foreach ($headers as $name => $value) {
                if (!is_string($value)) continue;
                $evidence['headers'][$name] = mb_strcut(BrowserDiagnostics::redactObservationText($value, $protected), 0, 200, 'UTF-8');
                if (strlen(ReportRoundCatalog::json($evidence)) > $limit) unset($evidence['headers'][$name]);
            }
            if (strlen(ReportRoundCatalog::json($evidence)) > $limit) {
                $evidence = null;
            } else {
                $evidence['excerpts'] = $this->excerpts($body, $spans, $protected, $evidence, $limit);
            }
        }

        return ['language' => $language, 'findingType' => $fields['finding_type']['value'], 'endpoint' => $endpoint,
            'parameters' => $parameters, 'cribrum' => $cribrum, 'observation' => $evidence];
    }

    public function loadArtifact(?string $observationId): void
    {
        $observation = $observationId === null ? null : $this->entities->find(HttpObservation::class, $observationId);
        if ($observation instanceof HttpObservation) $this->observations->load($observation);
    }

    private function findings(Finding $finding, HttpObservation $observation, bool $hasDom, array &$spans): array
    {
        $classification = $observation->getClassification() ?? [];
        $findings = [];
        $snapshot = $this->reports->isCurrent($finding) ? $this->reports->current($finding) : null;
        foreach ($snapshot['claims'] ?? [] as $claim) {
            if ($claim['claim'] !== 'sqli_suspected' || ($claim['observationId'] ?? null) !== $observation->getId() || !isset($claim['evidenceSpan'])) continue;
            $span = $claim['evidenceSpan'] + ['description' => 'sqli_suspected'];
            $spans[] = $span;
            $findings[] = ['claim' => 'sqli_suspected', 'status' => 'suspected', 'source' => 'manual', 'spans' => [$span]];
        }
        foreach (array_slice($classification['suggestions'] ?? [], 0, 16) as $suggestion) {
            $claim = $suggestion['claim'] ?? '';
            $state = $suggestion['state'] ?? '';
            if (!is_string($claim) || !is_string($state) || !Taxonomy::isClaim($claim) || !Taxonomy::isState($state)) continue;
            $findings[] = ['claim' => $claim, 'status' => $state,
                'ruleIds' => $this->codes($suggestion['ruleIds'] ?? []),
                'spans' => $this->spans($suggestion['spans'] ?? [], $claim, $hasDom, $spans)];
        }
        $signals = array_filter($classification['signals'] ?? [], static fn (array $signal): bool => !empty($signal['spans']));
        if ($snapshot !== null) {
            foreach ($this->reports->evidence($finding) as $fact) {
                if (($fact['sourceRef']['id'] ?? null) === $observation->getId()) $signals[] = $fact;
            }
        }
        foreach (array_slice($signals, 0, 16) as $signal) {
            $code = $this->codes([$signal['code'] ?? null])[0] ?? null;
            if ($code === null) continue;
            $findings[] = ['description' => $code, 'ruleIds' => $this->codes([$signal['rule'] ?? null]),
                'spans' => $this->spans($signal['spans'] ?? [], $code, $hasDom, $spans)];
        }
        return $findings;
    }

    private function codes(array $values): array
    {
        return array_slice(array_values(array_filter($values, static fn (mixed $value): bool =>
            is_string($value) && preg_match('~^[a-z0-9_.:/-]{1,128}$~iD', $value))), 0, 12);
    }

    private function spans(array $items, string $description, bool $hasDom, array &$all): array
    {
        $spans = [];
        foreach (array_slice($items, 0, 4) as $item) {
            $representation = match ($item['representation'] ?? '') {
                'raw' => 'html',
                'text' => $hasDom ? 'dom' : 'derived_text',
                'dom_text' => 'dom',
                default => null,
            };
            if ($representation === null || !is_int($item['start'] ?? null) || $item['start'] < 0
                || !is_int($item['length'] ?? null) || $item['length'] < 1) continue;
            $spans[] = $all[] = ['representation' => $representation, 'startCodepoint' => $item['start'],
                'lengthCodepoints' => $item['length'], 'description' => $description];
        }
        return $spans;
    }

    private function excerpts(array $body, array $spans, array $protected, array $observation, int $limit): array
    {
        $original = array_filter(['html' => $body['rawHtml'], 'dom' => $body['domText']], static fn (?string $text): bool => $text !== null && $text !== '');
        $redacted = array_map(fn (string $text): string => BrowserDiagnostics::redactObservationText($text, $protected), $original);
        $offsets = [];
        // Put supported evidence windows first, alternating representations when both have evidence.
        foreach ($spans as $span) {
            $kind = $span['representation'];
            $source = $original[$kind] ?? '';
            $byte = $span['startByte'] ?? null;
            if ($byte === null) {
                if ($span['startCodepoint'] >= mb_strlen($source, 'UTF-8')) continue;
                $byte = strlen(mb_substr($source, 0, $span['startCodepoint'], 'UTF-8'));
            }
            if ($byte < 0 || $byte >= strlen($source)) continue;
            $offsets[$kind][] = max(0, $byte - 180);
        }
        foreach ($original as $kind => $_) $offsets[$kind][] = 0;

        $covered = [];
        $bytesPerWindow = max(96, min(4096, intdiv($limit, count($original) === 2 ? 3 : 2)));
        for ($index = 0; $index < 12; ++$index) {
            foreach ($offsets as $kind => $starts) {
                $start = $starts[$index] ?? null;
                if ($start === null) continue;
                // Align to a source UTF-8 boundary before slicing its byte-preserving redaction.
                while ($start > 0 && (ord($original[$kind][$start]) & 0xc0) === 0x80) --$start;
                foreach ($covered[$kind] ?? [] as [$from, $to]) {
                    if ($start >= $from && min(strlen($original[$kind]), $start + $bytesPerWindow) <= $to) continue 2;
                }
                $remaining = $limit - strlen(ReportRoundCatalog::json($observation));
                $length = min($bytesPerWindow, $remaining - 85);
                while ($length > 0) {
                    $text = mb_strcut($redacted[$kind], $start, $length, 'UTF-8');
                    $excerpt = ['representation' => $kind, 'startByte' => $start, 'text' => $text];
                    $observation['excerpts'][] = $excerpt;
                    $excess = strlen(ReportRoundCatalog::json($observation)) - $limit;
                    if ($text !== '' && $excess <= 0) {
                        $covered[$kind][] = [$start, $start + strlen($text)];
                        break;
                    }
                    array_pop($observation['excerpts']);
                    $length -= max(1, $excess);
                }
            }
        }
        return $observation['excerpts'];
    }

    public static function protectedValues(Finding $finding): array
    {
        $url = $finding->getPocUrl();
        $context = parse_url($url) ?: [];
        $values = [$finding->getPayload(), $finding->getExpectedEvidence(), $context['user'] ?? null, $context['pass'] ?? null];
        foreach (explode('&', $context['query'] ?? '') as $part) {
            $value = explode('=', $part, 2)[1] ?? '';
            array_push($values, $value, urldecode($value));
        }
        $params = $finding->getRequestParams() ?? [];
        array_walk_recursive($params, static function (mixed $value) use (&$values): void {
            if (is_scalar($value)) $values[] = (string)$value;
        });
        $protected = [];
        foreach (array_filter($values, static fn (?string $value): bool => $value !== null && $value !== '') as $value) {
            array_push($protected, $value, rawurlencode($value), urlencode($value), htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        return array_values(array_unique($protected));
    }
}
