<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\HttpObservation;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

final class ContactEvidenceBackfill
{
    public function __construct(private readonly Connection $db, private readonly PublishedContactPage $pages,
        private readonly EntityManagerInterface $entities, private readonly CribrumObservationStore $observations) {}

    public function run(?string $host, bool $apply): array
    {
        $gmail = GmailDraftTracking::receiptsAvailable($this->db) ? "OR EXISTS (SELECT 1 FROM gmail_draft_attempt g
            WHERE g.finding_id=r.finding_id AND g.recipient=r.destination COLLATE NOCASE AND g.draft_id<>'')" : '';
        $rows = $this->db->fetchAllAssociative("SELECT r.*, lower(rtrim(d.hostname,'.')) AS host FROM finding_contact_route r
            JOIN finding f ON f.id=r.finding_id JOIN domain d ON d.id=f.domain_id
            WHERE r.channel='email' AND (:host IS NULL OR lower(rtrim(d.hostname,'.'))=:host)
            AND (EXISTS (SELECT 1 FROM disclosure_stage_run s WHERE s.finding_id=r.finding_id)
                OR EXISTS (SELECT 1 FROM disclosure_stage_run s JOIN json_each(s.details,'$.members') m ON m.key=r.finding_id)
                $gmail)
            ORDER BY d.hostname,r.finding_id", ['host'=>$host]);

        $results = $fetched = [];
        foreach ($rows as $route) {
            $provenance = json_decode($route['provenance'], true, flags: JSON_THROW_ON_ERROR);
            $address = $route['destination'];
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) continue;
            // The explicit backfill can materialize a quote that is currently only in discovery data.
            if (RecipientEvidence::backfilledExcerpt($provenance['recipient_evidence'] ?? [], $address) !== null
                || (!isset($provenance['recipient_evidence']) && !array_key_exists('literal_quote', $provenance)
                    && RecipientEvidence::excerpt($provenance['quote'] ?? null, $address) !== null)) continue;
            $evidence = RecipientEvidence::stored($this->db, $route, searchHistory: true);
            if ($evidence['quote'] === null && $evidence['url'] !== null) {
                $evidence = $this->artifact($route, $evidence)
                    ?? $this->fetch($route['host'], $address, $evidence['url'], $fetched)
                    ?? $evidence;
            }
            $evidence['status'] = $evidence['quote'] === null ? 'unbelegt' : 'belegt';
            $evidence['version'] = RecipientEvidence::BACKFILL_VERSION;
            if ($evidence['quote'] !== null) $evidence['literal_quote'] = true;
            $status = $evidence['status'];
            if ($apply && ($provenance['recipient_evidence'] ?? null) !== $evidence) {
                $provenance['recipient_evidence'] = $evidence;
                if (!$this->db->update('finding_contact_route', ['provenance'=>ReportRoundCatalog::json($provenance)],
                    array_intersect_key($route, array_flip(['finding_id','channel','destination','source','revision','provenance'])))) {
                    $status = 'changed';
                }
            }
            $results[] = ['host'=>$route['host'], 'finding_id'=>$route['finding_id'], 'address'=>$address, 'status'=>$status]
                + ($status === 'unbelegt' ? ['note'=>RecipientEvidence::MISSING_QUOTE] : []);
        }
        return $results;
    }

    private function artifact(array $route, array $evidence): ?array
    {
        $source = $evidence['url'];
        $repository = $this->entities->getRepository(HttpObservation::class);
        foreach ($repository->findBy(['finding'=>$route['finding_id'], 'finalUrl'=>$source, 'httpStatus'=>200], ['createdAt'=>'DESC']) as $observation) {
            if (($observation->getMetadata()['requestUrl'] ?? null) !== $source) continue;
            try {
                $page = $this->observations->load($observation);
            } catch (\RuntimeException | \JsonException | \InvalidArgumentException) {
                continue;
            }
            $address = $route['destination'];
            // The worker's body textContent can include text from hidden elements.
            if ($page['rawHtml'] === null) continue;
            $text = PublishedContactPage::visibleText($page['rawHtml']);
            $quote = PublishedContactPage::literalAddressExcerpt($text, $address, requireRightBoundary: $observation->getRawTruncated());
            if ($quote !== null) return RecipientEvidence::entry($source, $evidence['provider'], $observation->getCreatedAt()->format(DATE_ATOM), $quote);
        }
        return null;
    }

    private function fetch(string $host, string $address, string $source, array &$fetched): ?array
    {
        $url = PublishedContactPage::url($source, $host);
        if ($url === null || !HunterContactProvider::publicHostname($host)
            || !in_array(PublishedContactPage::sourceType($url), ['contact_page','imprint'], true)) return null;
        if (!array_key_exists($url, $fetched)) {
            $page = $this->pages->read($url, followRedirects: false);
            $fetched[$url] = [$page['text'] ?? null, (new \DateTimeImmutable())->format(DATE_ATOM)];
        }
        [$text, $at] = $fetched[$url];
        $quote = RecipientEvidence::excerpt($text, $address, stored: false);
        return $quote === null ? null : RecipientEvidence::entry($url, 'published_page', $at, $quote);
    }
}
