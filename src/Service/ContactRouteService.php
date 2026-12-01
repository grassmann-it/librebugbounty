<?php
namespace App\Service;

use App\Entity\Finding;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/** Local bookkeeping only. No network, messages, queue jobs or assessment changes. */
final class ContactRouteService
{
    public const OPERATOR_MANUAL = 'operator_manual';

    public function __construct(private readonly Connection $connection) {}

    public static function available(Connection $connection): bool
    {
        return (bool) $connection->fetchOne("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'finding_contact_route'");
    }

    public function state(Finding $finding): array
    {
        if (!self::available($this->connection)) return ['available' => false, 'selected' => null, 'revision' => 'none'];
        $row = $this->connection->fetchAssociative('SELECT * FROM finding_contact_route WHERE finding_id = ?', [$finding->getId()]);
        if ($row) {
            $row['provenance'] = json_decode($row['provenance'], true, 32, JSON_THROW_ON_ERROR);
            // RecipientEvidence reads supplemental citations separately from the route used to bind drafts.
            unset($row['provenance']['recipient_evidence']);
            if (isset($row['provenance']['case_binding']) || in_array($row['provenance']['provider'] ?? '', ['hunter','ai_web'], true)) {
                $row['provenance']['source_current'] = ContactDiscoveryService::bindingCurrent($this->connection, $finding, $row['provenance']);
            }
            $provenance = $row['provenance'];
            $webMailbox = $row['channel'] === 'email' && ($provenance['provider'] ?? '') === 'ai_web'
                && ($provenance['manual_confirmation'] ?? false) !== true;
            $result = [];
            if (isset($provenance['attempt_id'])) {
                $research = $this->connection->fetchOne("SELECT result FROM contact_discovery WHERE id=? AND finding_id=?
                    AND ((provider='ai_web' AND ?) OR json_type(result,'$.metadata.reused_from') IS NOT NULL)",
                    [$provenance['attempt_id'], $provenance['bundle_source'][0] ?? $finding->getId(), (int) $webMailbox]);
                if (is_string($research)) {
                    $result = json_decode($research, true, flags: JSON_THROW_ON_ERROR);
                }
                if (isset($result['metadata']['reused_from'])) {
                    $row['provenance']['source_current'] = ($provenance['source_current'] ?? true)
                        && (isset($provenance['bundle_source'])
                            ? isset($result['binding_domain']) && DisclosureGrouping::domainResearchSource($result,
                                \App\Value\RegistrableDomain::forHost($result['binding_domain']) ?? $result['binding_domain'])
                            : ContactDiscoveryService::bindingCurrent($this->connection, $finding, $result));
                }
            }
            if ($webMailbox && !self::hasWebMailboxProof($row, $result, $finding->getDomain()->getHostname())) {
                $row['provenance']['mailbox_verified'] = false;
            }
            if (isset($row['provenance']['bundle_source'])) {
                $source = $row['provenance']['bundle_source'];
                $row['provenance']['source_current'] = ($row['provenance']['source_current'] ?? true)
                    && (bool)$this->connection->fetchOne('SELECT 1 FROM finding_contact_route WHERE finding_id=? AND revision=?', $source);
            }
        }
        return ['available' => true, 'selected' => $row ?: null, 'revision' => $row['revision'] ?? 'none'];
    }

    public static function requireCurrentSelection(array $state): array
    {
        $contact = $state['selected'];
        if (!$contact || !in_array($contact['channel'], ['email', 'web'], true)) throw new EmailPreparationException('contact_missing', 'Choose a reporting contact or submission form in the case first.');
        if (($contact['provenance']['mailbox_verified'] ?? true) === false) {
            throw new EmailPreparationException('contact_missing', 'Check and confirm a reporting address published by the operator.');
        }
        if (($contact['provenance']['origin'] ?? '') === 'suggestion'
            && (($contact['provenance']['source_current'] ?? true) === false || !self::suggestionCurrent(['status' => 'found', 'expires' => $contact['provenance']['expires'] ?? null]))) {
            throw new EmailPreparationException('contact_expired', 'The selected contact source expired. Check and select a current reporting route.');
        }
        return $state;
    }

    /** Current contact candidates with a valid proof URL for a disclosure run. */
    public function stageEvidence(array $run, Finding $finding, bool $allCompleted = false): array
    {
        $research = $finding->getId() === $run['finding_id'] ? ($run['details']['research'] ?? []) : [];
        $attempts = $this->connection->fetchAllAssociativeIndexed('SELECT id, provider, result, fetched_at FROM contact_discovery
            WHERE finding_id=? ORDER BY fetched_at DESC,rowid DESC', [$finding->getId()]);
        $host = $finding->getDomain()->getHostname();
        $current = [];
        foreach ($attempts as $id => $attempt) {
            $provider = $attempt['provider'];
            // The chooser uses one completed lookup per provider, including misses.
            if (!$allCompleted && (isset($current[$provider]) || (isset($research[$provider]) && $research[$provider] !== $id))) continue;
            $result = json_decode($attempt['result'], true, flags: JSON_THROW_ON_ERROR);
            if (($result['status'] ?? '') === 'pending') continue;
            if (!$allCompleted && $provider === self::OPERATOR_MANUAL && ($result['metadata']['run_id'] ?? null) !== $run['id']) continue;
            $key = $allCompleted ? $id : $provider;
            $current[$key] = [];
            if (!self::suggestionCurrent($result)
                || ((isset($result['case_binding']) || in_array($provider, ['ai_web','hunter'], true))
                    && !ContactDiscoveryService::bindingCurrent($this->connection, $finding, $result))) continue;
            foreach ($result['contacts'] ?? [] as $index => $contact) {
                $evidence = ['provider' => $provider, 'source' => self::suggestionSource($provider, $result, $contact)] + $contact;
                $proofs = ContactSourceEvidence::proofs($evidence);
                $channel = $contact['channel'] ?? '';
                if (!$proofs || !in_array($channel, ['email','web'], true) || !is_string($contact['value'] ?? null)) continue;
                $address = preg_replace('/^mailto:/i', '', trim($contact['value']));
                if ($channel === 'email' && filter_var($address, FILTER_VALIDATE_EMAIL)
                    && ContactSourceEvidence::credited($contact, $address, $host)) continue;
                $current[$key][] = [
                    'attempt' => $id, 'index' => $index, 'channel' => $channel, 'value' => $contact['value'], 'proofs' => $proofs,
                    'date' => $attempt['fetched_at'],
                    'foreign' => ContactSourceEvidence::hasForeign($evidence, $host),
                    'foreignOwnContact' => $channel === 'email' && ContactSourceEvidence::ownForeignContactBlock(
                        $host, $address, $contact, $result, $provider),
                ];
            }
        }

        return array_merge(...array_values($current));
    }

    public function stageSelection(array $run, Finding $finding, array $selection): array
    {
        $route = $this->selection($finding, $selection);
        foreach ($this->stageEvidence($run, $finding) as $candidate) {
            if ($candidate['attempt'] === $selection['attempt_id'] && (string)$candidate['index'] === $selection['contact_index']) {
                return $route;
            }
        }
        throw new FindingFormException('Kontaktvorschlag nicht verfügbar.');
    }

    public function foreignSourceEvidence(array $run, Finding $owner, array $route): ?array
    {
        $provenance = $route['provenance'];
        if (($provenance['source_current'] ?? true) !== true || ($provenance['mailbox_verified'] ?? true) === false) {
            return null;
        }
        $hunter = ($provenance['provider'] ?? null) === 'hunter';
        $selectedSources = $hunter ? array_column(ContactSourceEvidence::proofs($provenance), 'url') : [$route['source']];
        $host = $owner->getDomain()->getHostname();
        if ($route['channel'] === 'email' && ContactSourceEvidence::credited($provenance, $route['destination'], $host)) return null;
        $revision = $provenance['bundle_source'][1] ?? $route['revision'];
        foreach ($this->stageEvidence($run, $owner) as $candidate) {
            if (($provenance['attempt_id'] ?? $candidate['attempt']) !== $candidate['attempt']
                || $candidate['channel'] !== $route['channel']
                || (!$candidate['foreign'] && !$candidate['foreignOwnContact'])) continue;
            $sources = array_column($candidate['proofs'], 'url');
            if ($hunter ? $selectedSources !== $sources : !in_array($route['source'], $sources, true)) continue;
            $selection = [
                'mode'=>'suggestion', 'revision'=>$revision, 'attempt_id'=>$candidate['attempt'],
                'contact_index'=>(string)$candidate['index'], 'confirm_foreign_source'=>'1',
            ];
            try {
                $selected = $this->stageSelection($run, $owner, $selection);
            } catch (FindingFormException) {
                continue;
            }
            $destination = $selected['destination'];
            // Exact local part (as the live contact choice binds it); only the domain is case-insensitive.
            $matches = $candidate['channel'] === 'email'
                ? self::sameMailbox($destination, $route['destination']) : $destination === $route['destination'];
            if (!$matches) continue;
            if (!$candidate['foreignOwnContact']) {
                $sources = array_values(array_filter($sources, static fn (string $url): bool => ContactSourceEvidence::isForeign($url, $host)));
            }
            return ['sources'=>$sources, 'contact'=>$selected, 'binding'=>hash('sha256', ReportRoundCatalog::json([
                $owner->getId(), $candidate['attempt'], $candidate['index'], $selected, $sources,
            ]))];
        }
        return null;
    }

    /** The destination and its binding to existing rounds stay the same. */
    public function confirmForeignSource(string $finding, string $revision, string $binding): void
    {
        if ($this->connection->executeStatement("UPDATE finding_contact_route
            SET provenance=json_set(provenance,'$.foreign_own_contact_confirmed',json('true'),'$.foreign_source_confirmation',?)
            WHERE finding_id=? AND revision=?", [$binding, $finding, $revision]) !== 1) {
            throw new \DomainException('run_changed');
        }
    }

    private static function hasWebMailboxProof(array $route, array $result, string $host): bool
    {
        if (!is_string($route['source']) || !self::suggestionCurrent($result)) return false;
        if (isset($route['provenance']['bundle_source'])) {
            $host = $result['queried_domain'] ?? $host;
        }
        foreach ($result['contacts'] ?? [] as $contact) {
            if (($contact['channel'] ?? '') !== 'email' || !is_string($contact['value'] ?? null)) continue;
            if (strcasecmp(preg_replace('/^mailto:/i', '', $contact['value']), $route['destination']) === 0
                && ContactSourceEvidence::webMailbox($contact, $route['destination'], $host, $route['source'])) return true;
        }
        return false;
    }

    /** Bind the inherited route to both the member case and the evidence selected for the lead. */
    public function inheritBundleContact(Finding $lead, Finding $member, array $route): void
    {
        $provenance = $route['provenance'];
        if (($provenance['source_current'] ?? true) !== true
            || ($provenance['mailbox_verified'] ?? true) === false
            || !self::suggestionCurrent(['status'=>'found','expires'=>$provenance['expires'] ?? null])) return;
        unset($provenance['source_current'], $provenance['mailbox_verified']);
        if (isset($provenance['case_binding'])) {
            $binding = ContactDiscoveryService::bindingFor($this->connection, $member);
            $provenance['case_binding'] = $binding['fingerprint'];
            $provenance['binding_domain'] = $binding['domain'];
        }
        $provenance['bundle_source'] = [$lead->getId(), $route['revision']];
        $this->connection->insert('finding_contact_route',
            array_intersect_key($route, array_flip(['channel','destination','person','source','notes'])) + [
                'finding_id'=>$member->getId(), 'provenance'=>ReportRoundCatalog::json($provenance),
                'revision'=>(string)Uuid::v7(), 'changed_at'=>(new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ]);
    }

    /** Removes a route the research chose itself; a manually entered route stays. Returns whether one was removed. */
    public function clearSuggestion(Finding $finding): bool
    {
        if (!self::available($this->connection)) return false;
        return (bool) $this->connection->executeStatement("DELETE FROM finding_contact_route WHERE finding_id=?
            AND json_extract(provenance,'$.origin')='suggestion'
            AND COALESCE(json_extract(provenance,'$.manual_confirmation'),0)<>1",
            [$finding->getId()]);
    }

    public function clearInheritedBundleContact(string $finding): void
    {
        $this->connection->executeStatement("DELETE FROM finding_contact_route WHERE finding_id=? AND json_type(provenance,'$.bundle_source')='array'", [$finding]);
    }

    public function save(Finding $finding, array $input, bool $automatic = false): void
    {
        $fields = $this->selectionInput($input);
        $this->connection->transactional(function () use ($finding, $input, $fields, $automatic): void {
            // Acquire the write lock even when no selected route exists yet.
            $this->connection->executeStatement('UPDATE finding SET id = id WHERE id = ?', [$finding->getId()]);
            $data = $this->resolveSelection($finding, $input, $fields, $automatic) + [
                'revision' => Uuid::v7()->toRfc4122(), 'changed_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ];
            $row = ['finding_id' => $finding->getId()] + $data;
            $columns = array_keys($row);
            $this->connection->executeStatement('INSERT INTO finding_contact_route ('.implode(', ', $columns).') VALUES ('.implode(', ', array_fill(0, count($columns), '?')).') ON CONFLICT(finding_id) DO UPDATE SET '.implode(', ', array_map(static fn ($key) => $key.' = excluded.'.$key, array_keys($data))), array_values($row));
        });
    }

    /** Resolve and validate the route without changing the current selection. */
    public function selection(Finding $finding, array $input): array
    {
        return $this->resolveSelection($finding, $input, $this->selectionInput($input));
    }

    private function selectionInput(array $input): array
    {
        if (!self::available($this->connection)) throw new FindingFormException('Bitte zuerst die Datenbankmigration für die Kontaktwahl ausführen.');
        foreach (['mode', 'revision', 'channel', 'destination', 'person', 'source', 'notes', 'attempt_id', 'contact_index', 'confirm_foreign_source'] as $field) {
            if (array_key_exists($field, $input) && !is_string($input[$field])) throw new FindingFormException('Ungültige Angaben zur Kontaktwahl.', $field);
        }
        if (!is_string($input['revision'] ?? null)) throw new FindingFormException('Ungültige Formularrevision. Bitte lade die Seite neu.');
        $mode = $input['mode'] ?? '';
        if (!in_array($mode, ['manual', 'suggestion'], true)) throw new FindingFormException('Ungültige Angaben zur Kontaktwahl.');
        return [$mode, $this->text($input['person'] ?? '', 255, 'person'), $this->text($input['source'] ?? '', 2048, 'source'),
            $this->text($input['notes'] ?? '', 4000, 'notes', true)];
    }

    private function resolveSelection(Finding $finding, array $input, array $fields, bool $automatic = false): array
    {
        [$mode, $person, $source, $notes] = $fields;
        $hostname = $this->connection->fetchOne('SELECT d.hostname FROM finding f JOIN domain d ON d.id=f.domain_id WHERE f.id=?', [$finding->getId()]);
        if ($hostname === false) throw new FindingFormException('Fall nicht gefunden.');
        $state = $this->state($finding);
        if (!hash_equals($state['revision'], $input['revision'])) {
            throw new FindingFormException('Der Meldeweg wurde inzwischen geändert. Prüfe den angezeigten Meldeweg, bevor du erneut speicherst.', conflict: true);
        }
        if ($mode === 'suggestion') {
            $id = $input['attempt_id'] ?? '';
            $index = $input['contact_index'] ?? '';
            if (!Uuid::isValid($id) || !preg_match('/^(0|[1-9][0-9]{0,3})$/D', $index)) throw new FindingFormException('Kontaktvorschlag nicht verfügbar.');
            $attempt = $this->connection->fetchAssociative('SELECT id, provider, result, fetched_at FROM contact_discovery WHERE id = ? AND finding_id = ?', [$id, $finding->getId()]);
            if (!$attempt) throw new FindingFormException('Kontaktvorschlag nicht verfügbar.');
            $result = json_decode($attempt['result'], true, 32, JSON_THROW_ON_ERROR);
            $contact = $result['contacts'][(int) $index] ?? null;
            $expires = $result['expires'] ?? null;
            if (!self::suggestionCurrent($result) || !is_array($contact)) throw new FindingFormException('Kontaktvorschlag nicht verfügbar.');
            if ((isset($result['case_binding']) || in_array($attempt['provider'], ['hunter','ai_web'], true))
                && !ContactDiscoveryService::bindingCurrent($this->connection, $finding, $result)) {
                throw new FindingFormException('Kontaktvorschlag nicht verfügbar.');
            }
            $sourceUrl = self::suggestionSource($attempt['provider'], $result, $contact);
            if (ContactSourceEvidence::hasForeign(['provider'=>$attempt['provider'], 'source'=>$sourceUrl] + $contact, $hostname)
                && ($input['confirm_foreign_source'] ?? '') !== '1') {
                throw new FindingFormException(ContactSourceEvidence::CONFIRM_REQUIRED);
            }
            [$channel, $destination] = $this->destination($contact['channel'] ?? '', $contact['value'] ?? '');
            if ($channel === 'email' && ContactSourceEvidence::credited($contact, $destination, $hostname)) {
                throw new FindingFormException('Kontaktvorschlag nicht verfügbar.');
            }
            $source = $this->text($sourceUrl, 2048);
            // The security.txt lookup also reads the site's own imprint or contact page; record what the address came from.
            $provider = $attempt['provider'] === self::OPERATOR_MANUAL || ($attempt['provider'] === 'security_txt' && isset($result['metadata']['local_page']))
                ? 'published_page' : $attempt['provider'];
            $provenance = ['origin' => 'suggestion', 'attempt_id' => $id, 'provider' => $provider, 'fetched_at' => $attempt['fetched_at'], 'expires' => $expires];
            if ($provider !== $attempt['provider']) $provenance['lookup'] = $attempt['provider'];
            if ($channel === 'email' && ContactSourceEvidence::ownForeignContactBlock($hostname, $destination, $contact, $result, $attempt['provider'])) {
                if ($automatic) throw new FindingFormException('Bestätige die Adresse auf der anderen Domain als Meldeweg.');
                $provenance['manual_confirmation'] = true;
                $provenance['foreign_own_contact_confirmed'] = true;
            }
            // Keep the discovery context and its separately verified visible excerpt with the route.
            if (is_string($contact['quote'] ?? null) && $contact['quote'] !== '') $provenance['quote'] = mb_substr($contact['quote'], 0, 240);
            $provenance += array_intersect_key($contact, ['literal_quote'=>true]);
            if (isset($result['case_binding'])) {
                $provenance['queried_domain'] = $result['queried_domain'];
                $provenance['case_binding'] = $result['case_binding'];
                if (isset($result['binding_domain'])) $provenance['binding_domain'] = $result['binding_domain'];
            }
            if ($attempt['provider'] === 'ai_web') {
                $provenance['ai_web'] = $contact['ai_web'] ?? [];
                $source = $this->text($provenance['ai_web']['source'] ?? '', 2048);
                if ($channel === 'email') {
                    if ($automatic && !ContactSourceEvidence::webMailbox($contact, $destination, $hostname)) {
                        throw new FindingFormException('Für diese E-Mail-Adresse fehlt ein Veröffentlichungsbeleg.');
                    }
                    if (!$automatic) {
                        $provenance['manual_confirmation'] = true;
                    }
                    if ($person === '' && ($provenance['ai_web']['person_verified'] ?? false) === true) {
                        $person = $this->text($provenance['ai_web']['person'] ?? '', 255);
                    }
                }
            }
            if ($attempt['provider'] === 'hunter') {
                $provenance['hunter'] = $contact['hunter'] ?? [];
                if ($person === '') $person = $this->text($provenance['hunter']['person'] ?? '', 255);
            }
        } else {
            [$channel, $destination] = $this->destination($input['channel'] ?? '', $input['destination'] ?? '');
            $provenance = ['origin' => 'manual'];
        }
        return ['channel' => $channel, 'destination' => $destination, 'person' => $person === '' ? null : $person,
            'source' => $source === '' ? null : $source, 'notes' => $notes === '' ? null : $notes,
            'provenance' => json_encode($provenance, JSON_THROW_ON_ERROR)];
    }

    private static function suggestionSource(string $provider, array $result, array $contact): mixed
    {
        return $provider === self::OPERATOR_MANUAL ? ($contact['source'] ?? '') : ($result['source'] ?? '');
    }

    public static function suggestionCurrent(array $result): bool
    {
        if (($result['status'] ?? '') !== 'found') return false;
        $expires = $result['expires'] ?? null;
        if ($expires === null) return true;
        if (!is_string($expires) || $expires === '') return false;
        try { return new \DateTimeImmutable($expires) > new \DateTimeImmutable(); }
        catch (\Exception) { return false; }
    }

    private function destination(mixed $channel, mixed $value): array
    {
        $value = $this->text($value, 2048, 'destination');
        if ($channel === 'email') {
            if (str_starts_with(strtolower($value), 'mailto:')) $value = substr($value, 7);
            if (!filter_var($value, FILTER_VALIDATE_EMAIL)) throw new FindingFormException('Gib eine gültige E-Mail-Adresse oder eine HTTP(S)-Formular-/Portal-URL an.', 'destination');
        } elseif ($channel === 'web') {
            $parts = parse_url($value);
            if (!filter_var($value, FILTER_VALIDATE_URL) || !is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || preg_match('/[\s\x00-\x1f\x7f]/u', $value)) throw new FindingFormException('Gib eine gültige E-Mail-Adresse oder eine HTTP(S)-Formular-/Portal-URL an.', 'destination');
        } else throw new FindingFormException('Ungültige Angaben zur Kontaktwahl.', 'channel');
        return [$channel, $value];
    }

    private function text(mixed $value, int $max, ?string $field = null, bool $multiline = false): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $max || preg_match($multiline ? '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u' : '/[\x00-\x1f\x7f]/u', $value)) throw new FindingFormException('Ungültige Angaben zur Kontaktwahl.', $field);
        return trim($value);
    }

    public static function sameMailbox(string $a, string $b): bool
    {
        return self::normalizeMailboxDomain($a) === self::normalizeMailboxDomain($b);
    }

    public static function normalizeMailboxDomain(string $address): string
    {
        $at = strrpos($address, '@');
        if ($at === false) return $address;
        return substr($address, 0, $at + 1).strtolower(substr($address, $at + 1));
    }
}
