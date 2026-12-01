<?php

declare(strict_types=1);

namespace App\Service;

use App\Doctrine\SqliteConnection;
use App\Entity\Finding;
use App\Pipeline\Operator\OperatorDirectory;
use Doctrine\DBAL\Connection;

/** The deterministic view is available immediately. Only operator edits and suggestions are persisted. */
final class FindingAnalysisStore
{
    public function __construct(
        private readonly Connection $db,
        private readonly FindingAnalysis $analyzer,
        private readonly CribrumClaimService $claims,
        private readonly ReportProjectionService $reports,
        private readonly OperatorDirectory $operators,
        private readonly ?FindingAnalysisObservation $observations = null,
        private readonly ?FindingService $findings = null,
    ) {}

    public function view(Finding $finding): ?array
    {
        if (!$this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'finding_analysis'")) {
            return null;
        }

        return SqliteConnection::readTransactional($this->db, function () use ($finding): ?array {
            $id = $finding->getId();
            $row = $this->db->fetchAssociative('SELECT url, poc_url, poc_revision, type, method, payload, expected_evidence, request_params FROM finding WHERE id = ?', [$id]);
            if (!$row) {
                return null;
            }

            $snapshot = $this->reports->current($id);
            $current = $this->reports->isCurrent($id);
            $claims = $this->claims->readClaims($finding);
            $badges = CribrumFindingSummary::derive($snapshot, $claims, $current)['badges'];
            $url = $row['poc_url'] ?? $row['url'];
            $requestNames = $this->db->fetchFirstColumn("SELECT param.key FROM finding f
                JOIN json_each(CASE WHEN json_valid(f.request_params) THEN f.request_params END) param
                WHERE f.id = ? AND typeof(param.key) = 'text' LIMIT 64", [$id]);
            $protectedValues = array_values(array_filter([$row['payload'], $row['expected_evidence']], is_string(...)));
            $analysis = $this->analyzer->analyze($url, $row['type'], $badges, $requestNames, $protectedValues);
            $analysis['scope']['method'] = $row['method'];
            $basis = $this->hash([$id, (int) $row['poc_revision'], $current, $snapshot['decisionRevision'] ?? null,
                array_column($claims, 'revision', 'claim'), $analysis]);
            $saved = $this->db->fetchAssociative('SELECT * FROM finding_analysis WHERE finding_id = ?', [$id]);
            $storedRevision = (int) ($saved['revision'] ?? 0);
            $matches = ($saved['basis_hash'] ?? null) === $basis;
            $corrections = $matches ? json_decode($saved['corrections_json'], true, flags: JSON_THROW_ON_ERROR) : [];
            if (isset($corrections['finding_type'])) {
                $corrected = $this->analyzer->analyze($url, $row['type'], $badges, $requestNames, $protectedValues, $corrections['finding_type']);
                $analysis['fields'] = $corrected['fields'];
                $analysis['evidenceChoices'] = $corrected['evidenceChoices'];
            }
            foreach ($corrections as $key => $value) {
                $analysis['fields'][$key] = FindingAnalysis::field($value, 'Manuelle Korrektur', 'Hoch');
            }
            $analysis['aiAvailable'] = (bool)$this->db->fetchOne("SELECT 1 FROM pragma_table_info('finding_analysis') WHERE name='ai_proposals'");
            $manualSql = $current ? (array_column($snapshot['claims'] ?? [], null, 'claim')['sqli_suspected'] ?? []) : [];
            $preferredObservation = isset($manualSql['artifactSha256']) ? $manualSql['observationId'] : null;
            $observationId = $analysis['aiAvailable'] && $this->observations !== null
                ? FindingAnalysisObservation::currentId($this->db, $id, $row, $preferredObservation) : null;
            $analysis['observationId'] = $observationId;
            $proposals = $matches ? json_decode($saved['ai_proposals'] ?? 'null', true, flags: JSON_THROW_ON_ERROR) : null;
            $suggestionCurrent = $matches && ($proposals === null || $proposals['observationId'] === $observationId);
            $analysis['proposals'] = $suggestionCurrent ? $proposals : null;
            $analysis['revision'] = $this->hash([$basis, $storedRevision, $observationId]);
            $analysis['basis'] = $basis;
            $analysis['storedRevision'] = $storedRevision;
            $analysis['correctionRevision'] = (int) ($saved['correction_revision'] ?? 0);
            $analysis['corrections'] = $corrections;
            $analysis['fixLink'] = FindingAnalysis::fixLink($analysis['fields']['finding_type']['value']);
            $analysis['suggestion'] = $suggestionCurrent ? $saved['feature_suggestion'] : null;
            $analysis['suggestionLanguage'] = $suggestionCurrent ? $saved['suggestion_language'] : null;
            return $analysis;
        });
    }

    public function requireRevision(Finding $finding, string $revision): array
    {
        $analysis = $this->view($finding);
        if ($analysis === null || !hash_equals($analysis['revision'], $revision)) {
            throw new FindingFormException('Die Befundanalyse hat sich geändert. Lade den Fall neu.', conflict: true);
        }
        return $analysis;
    }

    public function correct(Finding $finding, string $revision, string $field, string $value): void
    {
        $this->write($finding, $revision, function (array $analysis) use ($field, $value): array {
            if (!array_key_exists($field, FindingAnalysis::LABELS)) {
                throw new FindingFormException('Ungültiger Wert für die Befundanalyse.');
            }
            $corrections = $analysis['corrections'];
            $value = trim($value);
            if ($value === '') {
                unset($corrections[$field]);
            } else {
                $corrections[$field] = $this->validate($field, $value, $analysis);
            }
            if (($corrections['finding_type'] ?? null) !== ($analysis['corrections']['finding_type'] ?? null)) {
                // These overrides describe the previous type and require separate review for the new one.
                foreach (['status', 'impact', 'fix', 'evidence'] as $dependent) {
                    unset($corrections[$dependent]);
                }
            }
            return [$corrections, $analysis['suggestion'], $analysis['suggestionLanguage'], $analysis['proposals']];
        });
    }

    public function saveProposals(Finding $finding, string $revision, array $result, string $language): void
    {
        $this->write($finding, $revision, static function (array $analysis) use ($result, $language): array {
            if (!$analysis['aiAvailable']) throw new \DomainException('route_cribrum');
            return [$analysis['corrections'], $result['feature'], $language, [
                'observationId' => $analysis['observationId'],
                'parameters' => $result['parameters'],
                'suspicions' => $result['additionalSuspicions'],
            ]];
        });
    }

    public function decideProposal(Finding $finding, string $revision, string $item, bool $accept, UiTranslator $i18n): void
    {
        $this->write($finding, $revision, function (array $analysis) use ($finding, $item, $accept, $i18n): array {
            $corrections = $analysis['corrections'];
            $feature = $analysis['suggestion'];
            $language = $analysis['suggestionLanguage'];
            $proposals = $analysis['proposals'];
            if ($item === 'feature' && $feature !== null) {
                if ($accept) $corrections['feature'] = $feature;
                $feature = null;
            } elseif ($item === 'parameters' && !empty($proposals['parameters'])) {
                if ($accept) $corrections['parameter'] = $proposals['parameters'];
                $proposals['parameters'] = [];
            } elseif (ctype_digit($item) && isset($proposals['suspicions'][(int)$item])) {
                $suspicion = $proposals['suspicions'][(int)$item];
                if ($accept) $this->appendNote($finding, $proposals['observationId'], $suspicion, $i18n);
                array_splice($proposals['suspicions'], (int)$item, 1);
            } else {
                throw new FindingFormException('Die Befundanalyse hat sich geändert. Lade den Fall neu.', conflict: true);
            }
            return [$corrections, $feature, $language, $proposals];
        });
    }

    private function appendNote(Finding $finding, string $observationId, array $suspicion, UiTranslator $i18n): void
    {
        $previous = (string)$this->db->fetchOne('SELECT private_notes FROM finding WHERE id=?', [$finding->getId()]);
        $ref = $suspicion['evidenceRef'];
        $note = $i18n->trans('cribrum_ai.accepted_note', [
            'type' => $i18n->trans(FindingAnalysisOutput::TYPES[$suspicion['type']]),
            'rationale' => $i18n->trans(FindingAnalysisOutput::RATIONALES[$suspicion['type']][$suspicion['rationale']]),
            'observation' => $observationId,
            'representation' => FindingAnalysisOutput::evidenceLabel($ref, $i18n->trans(...)),
            'start' => $ref['startByte'],
            'end' => $ref['endByte'],
        ]);
        $this->findings->updateNotes($finding, $previous === '' ? $note : $previous."\n\n".$note);
    }

    private function write(Finding $finding, string $revision, callable $change): void
    {
        $this->db->transactional(function () use ($finding, $revision, $change): void {
            $id = $finding->getId();
            // Serialize the revision check with other finding and analysis writes.
            $this->db->executeStatement('UPDATE finding SET id = id WHERE 0');
            $analysis = $this->requireRevision($finding, $revision);
            [$corrections, $suggestion, $language, $proposals] = $change($analysis);
            ksort($corrections);
            if ($corrections === $analysis['corrections'] && $suggestion === $analysis['suggestion'] && $language === $analysis['suggestionLanguage']
                && $proposals === $analysis['proposals']) {
                return;
            }
            $correctionRevision = $analysis['correctionRevision'] + (int) ($corrections !== $analysis['corrections']);
            $this->db->executeStatement('INSERT INTO finding_analysis (finding_id, revision, correction_revision, basis_hash,
                corrections_json, feature_suggestion, suggestion_language) VALUES (?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT(finding_id) DO UPDATE SET revision = excluded.revision, correction_revision = excluded.correction_revision,
                basis_hash = excluded.basis_hash, corrections_json = excluded.corrections_json,
                feature_suggestion = excluded.feature_suggestion, suggestion_language = excluded.suggestion_language',
                [$id, $analysis['storedRevision'] + 1, $correctionRevision, $analysis['basis'],
                    ReportRoundCatalog::json($corrections), $suggestion, $language]);
            if ($analysis['aiAvailable']) {
                $this->db->update('finding_analysis', ['ai_proposals' => $proposals === null ? null : ReportRoundCatalog::json($proposals)],
                    ['finding_id' => $id]);
            }
        });
    }

    private function validate(string $field, string $value, array $analysis): string|array
    {
        $parameters = $field === 'parameter' ? array_map(trim(...), explode(',', $value)) : [];
        [$authority, $path] = array_pad(explode('/', $value, 2), 2, null);
        $valid = match ($field) {
            'feature' => FindingAnalysis::safeFeature($value),
            'endpoint' => $path !== null && FindingAnalysis::safeEndpoint($authority, '/'.$path),
            'parameter' => count($parameters) <= 32 && !array_filter($parameters, static fn (string $name): bool => !FindingAnalysis::safeParameter($name)),
            'finding_type' => isset(FindingAnalysis::TYPES[$value]),
            'status' => isset(FindingAnalysis::STATUSES[$value]),
            'impact', 'fix' => FindingAnalysis::safeProse($value),
            'evidence' => in_array($value, $analysis['evidenceChoices'], true),
        };
        if (!$valid) {
            throw new FindingFormException('Ungültiger Wert für die Befundanalyse.');
        }
        return $field === 'parameter' ? array_values(array_unique($parameters)) : $value;
    }

    /** Group proposals are keyed by proven operator, exact host, or an unresolved individual case. */
    public function group(array $findings): array
    {
        return SqliteConnection::readTransactional($this->db, function () use ($findings): array {
            $analyses = $owners = $resolved = [];
            $operatorDirectoryAvailable = (bool) $this->db->fetchOne("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'operator_host'");
            $now = new \DateTimeImmutable();
            foreach ($findings as $finding) {
                $analysis = $this->view($finding);
                if ($analysis === null) {
                    continue;
                }
                $id = $finding->getId();
                $analyses[$id] = $analysis;
                $host = $analysis['scope']['host'];
                if (!$operatorDirectoryAvailable || $host === null) {
                    continue;
                }
                if (!array_key_exists($host, $resolved)) {
                    try {
                        $owner = $this->operators->resolve($host, null, $now);
                        $resolved[$host] = $owner['operatorRef'] ?? null;
                        if ($owner['scopeState'] === 'hold_host_conflict') {
                            $resolved[$host] = false;
                        }
                    } catch (\InvalidArgumentException) {
                        $resolved[$host] = null;
                    }
                }
                if ($resolved[$host] === false) {
                    $analyses[$id]['scope']['host'] = null;
                } else {
                    $owners[$id] = $resolved[$host];
                }
            }
            return $this->analyzer->group($analyses, $owners);
        });
    }

    private function hash(array $data): string
    {
        return hash('sha256', ReportRoundCatalog::json($data));
    }
}
