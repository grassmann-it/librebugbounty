<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{Finding, FindingClaim, HttpObservation};
use Doctrine\ORM\EntityManagerInterface;

final class ErrorLeadReview
{
    public const ACCEPTED_PROPOSAL_REASON_PREFIX = 'Accepted error-lead proposal ';

    public function __construct(
        private readonly EntityManagerInterface $entities,
        private readonly CribrumObservationStore $observations,
        private readonly CribrumClaimService $claims,
        private readonly ReportProjectionService $reports,
    ) {}

    public function open(Finding $finding): array
    {
        $db = $this->entities->getConnection();
        if ($finding->isDiscarded() || !$db->fetchOne("SELECT 1 FROM sqlite_master WHERE name='error_lead_proposal'")) return [];
        $rows = $db->fetchAllAssociative("SELECT p.*,COALESCE(c.revision,0) AS revision,o.created_at,
                (o.artifact_sha256=p.artifact_sha256 AND o.poc_revision=?
                 AND COALESCE(json_extract(o.metadata,'$.requestUrl'),json_extract(o.metadata,'$.classificationContext.url'))=?
                 AND json_extract(o.metadata,'$.requestContextSha256')=?) AS can_accept
            FROM error_lead_proposal p
            JOIN http_observation o ON o.id=p.observation_id
            LEFT JOIN finding_claim c ON c.finding_id=o.finding_id
                AND c.claim=CASE p.category WHEN 'sql_injection' THEN 'sqli_suspected' ELSE 'information_disclosure' END
            WHERE p.decision IS NULL AND o.finding_id=?
            ORDER BY can_accept DESC,o.created_at DESC,p.id", [$finding->getPocRevision(), $finding->getPocUrl(),
                WorkerProofResolver::requestContextSha256($finding), $finding->getId()]);
        foreach ($rows as &$row) $row['evidence_span'] = json_decode($row['evidence_span'], true, flags: JSON_THROW_ON_ERROR);
        return $rows;
    }

    public function decide(Finding $finding, string $id, string $revision, bool $accept): void
    {
        $db = $this->entities->getConnection();
        $db->transactional(function () use ($db, $finding, $id, $revision, $accept): void {
            $db->executeStatement('UPDATE finding SET id=id WHERE id=?', [$finding->getId()]);
            $this->entities->refresh($finding);
            $row = array_column($this->open($finding), null, 'id')[$id] ?? null;
            if ($row === null || ($accept && (!$row['can_accept'] || (string)$row['revision'] !== $revision))) throw new FindingFormException('manual_claim.changed', conflict:true);
            $db->update('error_lead_proposal', ['decision'=>$accept ? 'accepted' : 'rejected'], ['id'=>$id]);
            if (!$accept) return;

            $observation = $this->entities->find(HttpObservation::class, $row['observation_id']);
            $this->entities->refresh($observation);
            $ref = $row['evidence_span'];
            try {
                $body = $this->observations->load($observation);
                $text = ErrorLeadEvidence::original($observation, $body, $ref['field']);
                if (!ErrorLeadEvidence::matches($text, $ref)) {
                    throw new \RuntimeException();
                }
            } catch (\RuntimeException|\JsonException|\InvalidArgumentException) {
                throw new FindingFormException('manual_claim.evidence_unavailable', conflict:true);
            }
            $sql = $row['category'] === 'sql_injection';
            $claim = $sql ? FindingClaim::SQL_SUSPICION : 'information_disclosure';
            // A rule or earlier review can already supply the component. Preserve its evidence and certainty.
            if ($this->reports->isCurrent($finding)
                && in_array($claim, array_column($this->reports->current($finding)['components'] ?? [], 'code'), true)) return;
            $span = ['representation'=>str_starts_with($ref['field'], 'header.') ? 'header' : $ref['field'],
                'startByte'=>$ref['startByte'], 'endByte'=>$ref['endByte'], 'artifactSha256'=>$row['artifact_sha256']];
            if ($span['representation'] === 'header') {
                $span['header'] = substr($ref['field'], 7);
                $span['headerSha256'] = hash('sha256', $text);
            }
            $this->claims->apply($finding, $claim, $sql ? 'suspected' : 'observed', true, 'manual',
                reason:self::ACCEPTED_PROPOSAL_REASON_PREFIX.$id, observationId:$observation->getId(),
                expectedRevision:(int)$revision, evidenceSpan:$span);
            $this->reports->refresh($finding);
        });
    }
}
