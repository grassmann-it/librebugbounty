<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Finding;
use App\Repository\FindingRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Symfony\Component\Uid\Uuid;

/** Dispatch explicitly selected, reviewed cases. Each finding commits independently. */
final class ContactBoardBatch
{
    public const LIMIT = 25;

    public function __construct(
        private readonly Connection $db,
        private readonly FindingRepository $findings,
        private readonly ContactResearchQueue $research,
        private readonly ReportRoundService $rounds,
        private readonly ?OpenAiWebContactProvider $webProvider = null,
    ) {}

    public function webSettings(bool $explicitRoute = false): ?array
    {
        return $this->webProvider?->configured() && (!$explicitRoute || $this->webProvider->selection() !== '')
            && ContactDiscoveryService::explicitLookupAvailable($this->db, 'ai_web')
            ? $this->webProvider->publicSettings() : null;
    }

    /**
     * @param list<string> $ids Selected members of the contact worklist.
     * @param array<string,array> $cases Displayed hostname, binding, report snapshot and contact revision keyed by finding ID.
     * @return array<string,array{ok:bool,message:string,round:?string}>
     */
    public function run(string $action, array $ids, array $cases, array $options): array
    {
        if (!array_is_list($ids) || !$ids || count($ids) > self::LIMIT) {
            throw new \DomainException('Bitte 1 bis 25 Fälle auswählen.');
        }
        foreach ($ids as $id) {
            if (!is_string($id) || !Uuid::isValid($id)) throw new \DomainException('Ungültige Fallauswahl.');
        }
        if (!in_array($action, ['research','drafts','prepare'], true)) throw new \DomainException('Unbekannte Stapelaktion.');
        if ($action !== 'drafts') {
            $mode = $options['mode'] ?? '';
            $sources = $action === 'prepare' ? ['security','fallback'] : ['security','fallback','hunter','web_fallback'];
            if (!in_array($mode, $sources, true)) throw new \DomainException('Bitte eine Recherchequelle wählen.');
            if (in_array($mode, ['fallback','hunter'], true) && ($options['hunter_consent'] ?? '') !== '1') {
                throw new \DomainException('Bestätige die ausgewählten Domains und den möglichen Hunter-Creditverbrauch.');
            }
            if ($mode === 'web_fallback') {
                if (($options['web_consent'] ?? '') !== '1') throw new \DomainException('Bestätige die ausgewählten Domains und die möglichen OpenAI-Kosten.');
                $settings = $this->webSettings();
                if (!$settings || !is_string($options['web_revision'] ?? null) || !hash_equals($settings['revision'], $options['web_revision'])) {
                    throw new \DomainException('Die Webrecherche-Konfiguration hat sich geändert. Bitte erneut bestätigen.');
                }
            }
        }
        if ($action !== 'research') {
            if (!in_array($options['language'] ?? null, ['de','en'], true)) throw new \DomainException('Bitte Deutsch oder Englisch wählen.');
            if (!is_string($options['profile'] ?? null) || $options['profile'] === ''
                || !is_string($options['catalog'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $options['catalog'])) {
                throw new \DomainException('Bitte ein Writer-Modell aus dem aktuellen Katalog wählen.');
            }
        }

        $results = [];
        foreach (array_unique($ids) as $id) {
            try {
                $finding = $this->findings->find($id);
                $writerPages = $action !== 'research' && $finding instanceof Finding
                    ? $this->rounds->prepareWriterPages($finding, $options['approvedWritingStyle'] ?? null) : [];
                $result = $this->db->transactional(function () use ($action, $id, $cases, $options, $finding, $writerPages): array {
                    // Take the SQLite writer before any reads. A second tab, worker or closing action cannot split these checks from dispatch.
                    $this->db->executeStatement('UPDATE contact_work_item SET added_at=added_at WHERE finding_id=?', [$id]);
                    $row = $this->db->fetchAssociative("SELECT p.snapshot_sha256, r.channel, COALESCE(r.revision, 'none') AS revision
                        FROM contact_work_item w JOIN finding f ON f.id=w.finding_id
                        JOIN finding_report_current p ON p.finding_id=f.id AND p.is_current=1 AND p.gate='eligible'
                        LEFT JOIN finding_contact_route r ON r.finding_id=f.id
                        WHERE w.finding_id=? AND ".ContactWorklist::boardVerifiedSql($this->db), [$id]);
                    if (!$row) throw new \DomainException('Der Fall muss in der Kontaktliste stehen, verifiziert und für einen aktuellen Bericht freigegeben sein.');
                    if (!$finding instanceof Finding) throw new \DomainException('Fall nicht gefunden.');
                    $binding = ContactDiscoveryService::bindingFor($this->db, $finding);
                    $shown = $cases[$id] ?? null;
                    if (!is_array($shown) || ($shown['hostname'] ?? null) !== $binding['domain']
                        || ($shown['binding'] ?? null) !== $binding['fingerprint']
                        || ($shown['snapshot'] ?? null) !== $row['snapshot_sha256'] || ($shown['revision'] ?? null) !== $row['revision']) {
                        throw new \DomainException('Fall, Kontakt oder Berichtsgrundlage haben sich geändert. Bitte die Auswahl aktualisieren.');
                    }
                    $needsResearch = $action === 'research' || ($action === 'prepare' && !$row['channel'] && !$this->hasSuggestionOrPendingResearch($id, $binding));
                    if ($needsResearch) {
                        if (!ContactWorklist::researchAllowed($this->db, $id)) throw new \DomainException('Dieser Fall ist für die Kontaktrecherche nicht verfügbar.');
                        $research = $this->research($finding, $binding, $options);
                        if ($action === 'research') return $research;
                    }
                    $draft = $this->draft($finding, $row['channel'] === 'email', $options, $writerPages);
                    if ($action === 'prepare') $draft['message'] = 'Kontaktrecherche und Writer-Auftrag vorbereitet.';
                    return $draft;
                });
                $results[$id] = ['ok'=>true] + $result;
            } catch (\LogicException|EmailPreparationException $e) {
                $results[$id] = ['ok'=>false, 'message'=>$e->getMessage(), 'round'=>null];
                if ($e instanceof ReportRoundBillingIssue) $results[$id]['billingIssue'] = $e->notice();
                if ($e instanceof ContactResearchCooldown) $results[$id]['retryAt'] = $e->retryAt->format(DATE_ATOM);
            } catch (RetryableException) {
                $results[$id] = ['ok'=>false, 'message'=>'Der Fall wird gerade bearbeitet. Bitte den Stapel erneut öffnen.', 'round'=>null];
            }
        }
        return $results;
    }

    private function hasSuggestionOrPendingResearch(string $id, array $binding): bool
    {
        if ($this->db->fetchOne("SELECT 1 FROM contact_research_job WHERE finding_id=? AND hostname=? AND case_binding=?
            AND (state='queued' OR (state='running' AND lease_until>?)) LIMIT 1", [$id, $binding['domain'], $binding['fingerprint'], time()])) return true;
        $source = 'https://'.$binding['domain'];
        $results = $this->db->fetchFirstColumn("SELECT result FROM contact_discovery WHERE finding_id=?
            AND json_extract(result,'$.status')='found' AND json_array_length(result,'$.contacts')>0
            AND ((json_extract(result,'$.case_binding')=? AND json_extract(result,'$.queried_domain')=?)
              OR (provider='security_txt' AND json_type(result,'$.case_binding') IS NULL AND json_extract(result,'$.source') IN (?,?)))",
            [$id, $binding['fingerprint'], $binding['domain'], $source.'/.well-known/security.txt', $source.'/security.txt']);
        foreach ($results as $raw) {
            if (ContactRouteService::suggestionCurrent(json_decode($raw, true, 32, JSON_THROW_ON_ERROR))) return true;
        }
        return false;
    }

    private function research(Finding $finding, array $binding, array $options): array
    {
        $id = $finding->getId();
        $mode = $options['mode'];
        $reused = ['message'=>'Für diese Fallgrundlage liegt bereits eine Recherche vor.', 'round'=>null];
        if ($mode === 'web_fallback') {
            $freshMiss = $this->db->fetchOne("SELECT 1 FROM contact_research_job j JOIN contact_discovery d ON d.id=j.id
                WHERE j.finding_id=? AND j.case_binding=? AND j.provider='ai_web' AND j.web_revision=? AND j.state='completed'
                AND json_extract(d.result,'$.status')='not_found' AND unixepoch(json_extract(d.result,'$.expires'))>unixepoch() LIMIT 1",
                [$id, $binding['fingerprint'], $options['web_revision']]);
            if ($freshMiss || $this->hasSuggestionOrPendingResearch($id, $binding)) return $reused;
            $job = $this->research->enqueueWorklistWeb($finding, $binding['domain'], $binding['fingerprint'], true, $options['web_revision']);
            return $this->research->activeForRequest($job) ? ['message'=>'Kontaktrecherche eingereiht.', 'round'=>null] : $reused;
        }
        // A second batch can reuse a result even after the single-case retry window has expired.
        $jobs = $this->db->fetchAllAssociative("SELECT j.provider,j.state,json_extract(d.result,'$.status') AS outcome
            FROM contact_research_job j LEFT JOIN contact_discovery d ON d.id=j.id
            WHERE j.finding_id=? AND j.hostname=? AND j.case_binding=? ORDER BY j.rowid ASC",
            [$id, $binding['domain'], $binding['fingerprint']]);
        $latest = array_column($jobs, null, 'provider');
        $security = $latest['security_txt'] ?? null;
        if ($mode !== 'security' && isset($latest['hunter'])) return $reused;
        if ($mode === 'hunter' || ($mode === 'fallback' && ($security['outcome'] ?? '') === 'not_found' && $security['state'] === 'completed')) {
            $job = $this->research->enqueueWorklistHunter($finding, $binding['domain'], $binding['fingerprint']);
        } elseif ($security && ($mode === 'security' || !in_array($security['state'], ['queued','running'], true))) {
            return $reused;
        } else {
            $job = $this->research->enqueueWorklist($finding, $binding['domain'], $mode === 'fallback' ? $binding['fingerprint'] : null);
        }
        return $this->research->activeForRequest($job) ? ['message'=>'Kontaktrecherche eingereiht.', 'round'=>null] : $reused;
    }

    private function draft(Finding $finding, bool $forEmail, array $options, array $writerPages): array
    {
        $language = $options['language'];
        $basis = $this->rounds->basis($finding, $language, $forEmail);
        $profileKey = ReportRoundCatalog::json($this->rounds->quotedWriter($options['catalog'], $options['profile']));
        $style = $options['approvedWritingStyle'] ?? null;
        $styleKey = $style === null ? '' : ReportRoundCatalog::json($style);
        $reportBasis = $basis['basis'];
        // A recipient can be chosen after the editorial pass. Reuse that existing text, including its review history.
        unset($reportBasis['emailContact']);
        $reportHash = hash('sha256', ReportRoundCatalog::json($reportBasis));
        $existing = $this->db->fetchOne("SELECT r.id FROM ai_text_round r JOIN ai_text_job j ON j.round_id=r.id
            WHERE r.finding_id=? AND r.basis_hash IN (?,?) AND j.kind='writer'
                AND json_extract(j.config,'$.profile')=? AND json_extract(j.config,'$.promptVersion')=?
                AND COALESCE(json_extract(j.config,'$.writingStyle'),'')=?
            ORDER BY (r.basis_hash=?) DESC,r.rowid DESC LIMIT 1",
            [$finding->getId(), $basis['hash'], $reportHash, $profileKey, ReportRoundAdapter::VERSION, $styleKey, $basis['hash']]);
        if ($existing !== false) return ['message'=>'Der Auftrag dieses Writers liegt bereits in einer Berichtsrunde.', 'round'=>$existing];
        if (!ContactWorklist::openForFirstContact($this->db, $finding->getId())) {
            throw new \DomainException('Dieser Fall ist für den Erstkontakt nicht mehr verfügbar.');
        }
        $id = Uuid::v5(Uuid::fromString($finding->getId()), 'board-draft/'.$basis['hash'].'/'.hash('sha256', ReportRoundCatalog::json([$profileKey, ReportRoundAdapter::VERSION, $styleKey])))->toRfc4122();
        $round = $this->rounds->start($finding, $id, $language, $basis['hash'], [$options['profile']], null, false,
            ($options['live'] ?? '') === '1', $options['catalog'], $forEmail, $style, writerPages: $writerPages);
        return ['message'=>'Writer-Entwurf eingereiht.', 'round'=>$round];
    }
}
