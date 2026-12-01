<?php

declare(strict_types=1);
namespace App\Service;

use Doctrine\DBAL\{Connection, Driver, ParameterType};
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/** Local writing preferences. Never reads mailboxes, files or model providers. */
final class EmailWritingProfileService
{
    public const BUILTIN = 'builtin';
    public const WITH_EXAMPLES = 'examples';
    public const STRUCTURE_ONLY = 'structure';
    public const MAX_BLOCKS = 32;
    public const BLOCK_LENGTH = 16000;
    public const BLOCK_NAME = '/^[a-zA-Z][a-zA-Z0-9_-]{0,39}$/D';
    private const PROFILE_FIELDS = ['name', 'instructions', 'examples', 'mode', 'blocks', 'compactContext', 'phrasing', 'technicalSlots'];
    /** Situations a phrasing example can be bound to; "any" matches every case. */
    public const PHRASING_KEYS = ['field'=>['opening','closing'], 'language'=>['de','en'], 'type'=>['xss','sql','any'],
        'contact'=>['direct','third_party','any'], 'domains'=>['single','multi','any']];
    private const MAX_PHRASING = 60;

    public function __construct(private readonly Connection $connection, private readonly ?SettingsService $settings = null,
        private readonly ?LegacyEmailTemplateSentences $legacyTemplate = null) {}

    public function legacyTemplateSentences(string $language): array
    {
        return $this->legacyTemplate?->load($language) ?? [];
    }

    public function limits(): array
    {
        return SettingsService::writingLimits($this->settings);
    }

    public function available(): bool
    {
        return (bool)$this->connection->fetchOne("SELECT 1 FROM pragma_table_info('email_writing_profile_settings') WHERE name='legacy_default_pending'");
    }

    public function defaultSelection(): array
    {
        if (!$this->available()) return ['id' => self::BUILTIN, 'revision' => 1];
        $row = $this->connection->fetchAssociative('SELECT default_profile_id,default_revision FROM email_writing_profile_settings WHERE id=1');
        if (!$row) return ['id' => self::BUILTIN, 'revision' => 1];
        return ['id' => $row['default_profile_id'], 'revision' => (int)$row['default_revision']];
    }

    private const LEGACY_DEFAULT_MATCH = "s.id=1 AND s.legacy_default_pending=1 AND s.default_profile_id='builtin'
        AND s.default_revision=1 AND w.owner_key=? AND (w.default_profile_id='builtin' OR EXISTS (
            SELECT 1 FROM email_writing_profile p WHERE p.id=w.default_profile_id AND p.reference_owner_key=w.owner_key AND p.archived=0
        ))";

    public static function legacyOwner(Request $request): ?string
    {
        $name = $request->isSecure() ? '__Host-lbb_writing_workspace' : 'lbb_writing_workspace';
        $token = $request->cookies->all()[$name] ?? null;
        return is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)
            ? hash('sha256', 'lbb-writing/1/'.$token) : null;
    }

    public function canAdoptLegacyDefault(?string $owner): bool
    {
        return $owner !== null && $this->available() && (bool) $this->connection->fetchOne(
            'SELECT 1 FROM email_writing_profile_settings s CROSS JOIN email_writing_workspace w WHERE '.self::LEGACY_DEFAULT_MATCH,
            [$owner],
        );
    }

    public function adoptLegacyDefault(?string $owner): bool
    {
        if (!$this->canAdoptLegacyDefault($owner)) return false;

        return $this->connection->executeStatement(
            'UPDATE email_writing_profile_settings AS s
             SET default_profile_id=w.default_profile_id, default_revision=MAX(s.default_revision,w.default_revision)+1, legacy_default_pending=0
             FROM email_writing_workspace w WHERE '.self::LEGACY_DEFAULT_MATCH, [$owner],
        ) > 0;
    }

    public function all(bool $includeArchived = true): array
    {
        $profiles = [$this->get(self::BUILTIN)];
        if (!$this->available()) return $profiles;
        $rows = $this->connection->fetchAllAssociative(
            'SELECT r.*, w.default_profile_id=p.id AS is_default
             FROM email_writing_profile p
             JOIN email_writing_profile_revision r ON r.profile_id=p.id AND r.revision=p.current_revision
             CROSS JOIN email_writing_profile_settings w
             WHERE w.id=1'.($includeArchived ? '' : ' AND p.archived=0').' ORDER BY p.created_at,p.id');
        foreach ($rows as $row) $profiles[] = $this->decode($row) + ['isDefault' => (bool)$row['is_default']];
        return $profiles;
    }

    public function summaries(bool $includeArchived = false): array
    {
        $builtin = $this->get(self::BUILTIN);
        $profiles = [array_intersect_key($builtin, array_flip(['id', 'name', 'revision', 'archived', 'exampleCount', 'isDefault']))];
        if (!$this->available()) return $profiles;
        $rows = $this->connection->fetchAllAssociative(
            "SELECT p.id, json_extract(r.payload_json, '$.name') AS name, r.revision, p.archived,
                json_array_length(r.payload_json, '$.examples') AS example_count, w.default_profile_id=p.id AS is_default
             FROM email_writing_profile p
             JOIN email_writing_profile_revision r ON r.profile_id=p.id AND r.revision=p.current_revision
             CROSS JOIN email_writing_profile_settings w
             WHERE w.id=1".($includeArchived ? '' : ' AND p.archived=0').' ORDER BY p.created_at,p.id');
        foreach ($rows as $row) {
            $profiles[] = ['id' => $row['id'], 'name' => $row['name'], 'revision' => (int)$row['revision'],
                'archived' => (bool)$row['archived'], 'exampleCount' => (int)$row['example_count'], 'isDefault' => (bool)$row['is_default']];
        }
        return $profiles;
    }

    public function get(string $id, bool $allowArchived = false): array
    {
        if ($id === self::BUILTIN) {
            return self::builtinProfile() + ['isDefault' => $this->defaultSelection()['id'] === self::BUILTIN];
        }
        if (!Uuid::isValid($id) || !$this->available()) throw new EmailPreparationException('profile_missing', 'The selected writing profile is unavailable. Select a profile and preview again.', 409);
        $row = $this->connection->fetchAssociative('SELECT r.*,p.archived AS profile_archived FROM email_writing_profile p JOIN email_writing_profile_revision r ON r.profile_id=p.id AND r.revision=p.current_revision WHERE p.id=?', [$id]);
        if (!$row || (!$allowArchived && (bool)$row['profile_archived'])) throw new EmailPreparationException('profile_missing', 'The selected writing profile is unavailable or archived. Select a profile and preview again.', 409);
        return $this->decode($row) + ['isDefault' => $this->defaultSelection()['id'] === $id];
    }

    public static function builtinProfile(): array
    {
        $data = ['name' => 'Built-in neutral style', 'instructions' => '', 'examples' => []];
        return $data + ['id' => self::BUILTIN, 'revision' => 1, 'archived' => false, 'builtin' => true,
            'payloadHash' => hash('sha256', self::json($data)), 'exampleCount' => 0];
    }

    public function history(string $id, int $limit = 20): array
    {
        if ($id === self::BUILTIN) return [$this->get($id)];
        $this->get($id, true);
        return array_map(fn (array $row): array => $this->decode($row), $this->connection->fetchAllAssociative('SELECT * FROM email_writing_profile_revision WHERE profile_id=? ORDER BY revision DESC LIMIT '.max(1, min(100, $limit)), [$id]));
    }

    public function save(array $input): array
    {
        $this->assertAvailable();
        $action = $input['action'] ?? '';
        if (!in_array($action, ['create', 'update'], true)) throw new EmailPreparationException('profile_invalid', 'Choose a writing profile action.', 400);
        $id = $action === 'create' ? Uuid::v7()->toRfc4122() : ($input['profileId'] ?? '');
        if (!is_string($id) || $id === self::BUILTIN || !Uuid::isValid($id)) throw new EmailPreparationException('profile_read_only', 'The built-in profile is read-only. Create your own profile.', 422);
        $expected = $action === 'create' ? 0 : $this->revision($input['revision'] ?? null);
        $this->connection->transactional(function () use ($id, $input, $expected, $action): void {
            $this->lock();
            if ($action === 'create') {
                $data = $this->validateInput($input);
                if ((int)$this->connection->fetchOne('SELECT COUNT(*) FROM email_writing_profile WHERE archived=0') >= 50) throw new EmailPreparationException('profile_limit', 'Archive an unused profile before creating another one. Up to 50 active profiles are supported.');
                $this->connection->insert('email_writing_profile', ['id' => $id, 'current_revision' => 1, 'archived' => 0, 'created_at' => (new \DateTimeImmutable())->format(DATE_ATOM)]);
            } else {
                $old = $this->get($id);
                if ($old['revision'] !== $expected) throw $this->stale();
                // Clients using the original form fields can still update a profile.
                $data = $this->validateInput($input + array_intersect_key($old, array_flip(['mode', 'blocks', 'compactContext', 'phrasing'])), $old);
                $this->connection->update('email_writing_profile', ['current_revision' => $expected + 1], ['id' => $id]);
            }
            $this->append($id, $expected + 1, $data, false);
        });
        return $this->get($id);
    }

    public function setTechnicalSlot(string $id, string $slot, string $language, #[\SensitiveParameter] string $text, bool $dryRun): string
    {
        if ($id === self::BUILTIN) {
            throw new EmailPreparationException('profile_slot_invalid', 'Choose a custom profile, a technical slot, a supported language and nonempty text.');
        }
        $text = $this->technicalSlotText($slot, $language, $text);
        $this->assertAvailable();
        return $this->connection->transactional(function () use ($id, $slot, $language, $text, $dryRun): string {
            if (!$dryRun) $this->lock();
            $profile = $this->get($id);
            $data = array_intersect_key($profile, array_flip(self::PROFILE_FIELDS));
            $data['technicalSlots'][$language][$slot] = $text;
            $json = self::boundedJson($data);
            $hash = hash('sha256', $json);
            if (!$dryRun) {
                $revision = $profile['revision'] + 1;
                $this->append($id, $revision, $data, false);
                $this->connection->update('email_writing_profile', ['current_revision'=>$revision], ['id'=>$id]);
            }
            return $hash;
        });
    }

    public function archive(string $id, int $revision): void
    {
        $this->setArchived($id, $revision, true);
    }

    public function unarchive(string $id, int $revision): void
    {
        $this->setArchived($id, $revision, false);
    }

    private function setArchived(string $id, int $revision, bool $archived): void
    {
        $this->assertAvailable();
        if ($id === self::BUILTIN) throw new EmailPreparationException('profile_read_only', 'The built-in profile is read-only.');
        $this->connection->transactional(function () use ($id, $revision, $archived): void {
            $this->lock();
            $old = $this->get($id, true);
            if ($old['revision'] !== $revision || $old['archived'] === $archived) throw $this->stale();
            if ($archived && $this->defaultSelection()['id'] === $id) throw new EmailPreparationException('profile_is_default', 'Choose another default profile before archiving this one.');
            if (!$archived && (int)$this->connection->fetchOne('SELECT COUNT(*) FROM email_writing_profile WHERE archived=0') >= 50) {
                throw new EmailPreparationException('profile_restore_limit', 'Archive an unused profile before restoring this one. Up to 50 active profiles are supported.', 409);
            }
            $this->append($id, $revision + 1, array_intersect_key($old, array_flip(self::PROFILE_FIELDS)), $archived);
            $this->connection->update('email_writing_profile', ['current_revision' => $revision + 1, 'archived' => (int) $archived], ['id' => $id]);
        });
    }

    public function setDefault(string $id, int $revision, int $defaultRevision): void
    {
        $this->assertAvailable();
        $this->connection->transactional(function () use ($id, $revision, $defaultRevision): void {
            $this->lock();
            $profile = $this->get($id);
            $selection = $this->defaultSelection();
            if ($profile['revision'] !== $revision || $selection['revision'] !== $defaultRevision) throw $this->stale();
            $this->connection->update('email_writing_profile_settings', [
                'default_profile_id' => $id, 'default_revision' => $defaultRevision + 1, 'legacy_default_pending' => 0,
            ], ['id' => 1]);
        });
    }

    public function selectWorkerStyle(string $id): ?array
    {
        if ($id === '' || $id === self::BUILTIN) return null;
        $profile = $this->get($id);
        // Keep the reference stable for queued jobs and batch deduplication across the upgrade.
        $owner = $this->connection->fetchOne('SELECT reference_owner_key FROM email_writing_profile WHERE id=?', [$id]);
        return ['owner' => $owner, 'id' => $id, 'revision' => $profile['revision'], 'hash' => $profile['payloadHash']];
    }

    /** Resolve a server-recorded job reference. This method does not authorize browser input. */
    public function workerStyleMaterial(array $ref): ?array
    {
        if (!$this->available() || !is_string($ref['id'] ?? null) || !is_string($ref['owner'] ?? null)
            || !is_int($ref['revision'] ?? null) || !is_string($ref['hash'] ?? null)) return null;
        $row = $this->connection->fetchAssociative(
            'SELECT r.* FROM email_writing_profile p JOIN email_writing_profile_revision r ON r.profile_id=p.id AND r.revision=p.current_revision WHERE p.id=? AND p.reference_owner_key=? AND p.archived=0 AND r.revision=? AND r.payload_sha256=?',
            [$ref['id'], $ref['owner'], $ref['revision'], $ref['hash']]);
        return $row ? array_intersect_key($this->decode($row), array_flip(self::PROFILE_FIELDS)) : null;
    }

    public function revisionBlocks(array $ref): array
    {
        return $this->revisionMaterial($ref)['blocks'] ?? [];
    }

    /** The job owns this server-recorded reference. Archived and superseded revisions remain readable. */
    public function revisionMaterial(array $ref): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT r.* FROM email_writing_profile_revision r JOIN email_writing_profile p ON p.id=r.profile_id
             WHERE r.profile_id=? AND r.revision=? AND r.payload_sha256=? AND p.reference_owner_key=?',
            [$ref['id'], $ref['revision'], $ref['hash'], $ref['owner']]);
        if (!$row) throw new EmailPreparationException('profile_storage', 'The draft writing profile revision could not be verified.', 409);
        return $this->decode($row);
    }

    public function isActiveRevision(array $ref, bool $usesDefault = false): bool
    {
        if ($usesDefault && $this->defaultSelection()['id'] !== $ref['id']) return false;
        if ($ref['id'] === self::BUILTIN) return $ref === ReportWritingStyle::revisionIdentity(self::builtinProfile());
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM email_writing_profile p JOIN email_writing_profile_revision r ON r.profile_id=p.id AND r.revision=p.current_revision
             WHERE p.id=? AND p.archived=0 AND r.revision=? AND r.payload_sha256=?',
            [$ref['id'], $ref['revision'], $ref['hash']],
        );
    }

    public function validateInput(array $input, array $previous = []): array
    {
        $name = trim($this->text($input['name'] ?? null, 80, false));
        $limits = $this->limits();
        $instructions = $this->profileText($input['instructions'] ?? '', $limits['writing.instruction_length']['value'], $previous['instructions'] ?? null);
        if ($name === '') throw new EmailPreparationException('profile_name', 'Give the writing profile a name.');
        $names = $input['example_names'] ?? []; $texts = $input['example_texts'] ?? [];
        if (!is_array($names) || !is_array($texts) || !array_is_list($names) || !array_is_list($texts) || count($names) !== count($texts)
            || count($names) > SettingsService::WRITING_LIMITS['writing.example_count'][1]) {
            throw new EmailPreparationException('profile_examples', 'Use named example emails within the configured limit.');
        }
        $examples = [];
        foreach ($names as $index => $value) {
            $label = trim($this->text($value, 80, false));
            $oldExample = $previous['examples'][count($examples)] ?? null;
            $text = $this->profileText($texts[$index], $limits['writing.example_length']['value'], $oldExample['text'] ?? null);
            if ($label === '' && trim($text) === '') continue;
            if ($label === '' || trim($text) === '') throw new EmailPreparationException('profile_examples', 'Each example needs a name and email text.');
            $examples[] = ['name' => $label, 'text' => $text];
        }
        if (count($examples) > $limits['writing.example_count']['value'] && $examples !== ($previous['examples'] ?? [])) {
            throw new EmailPreparationException('profile_examples', 'Use named example emails within the configured limit.');
        }
        $data = ['name' => $name, 'instructions' => $instructions, 'examples' => $examples];
        if (array_key_exists('mode', $input)) {
            $mode = $input['mode'];
            if (!in_array($mode, [self::WITH_EXAMPLES, self::STRUCTURE_ONLY], true)) throw new EmailPreparationException('profile_mode', 'Choose a supported writing mode.');
            $data['mode'] = $mode;
        }
        if (array_key_exists('compactContext', $input)) {
            $compact = $input['compactContext'];
            if (!in_array($compact, [true, false, '0', '1'], true)) throw new EmailPreparationException('profile_mode', 'Choose a supported context setting.');
            $data['compactContext'] = (bool)$compact;
        }
        if (array_key_exists('blocks', $input)) $data['blocks'] = $this->blocks($input['blocks'], array_column($previous['blocks'] ?? [], 'text', 'name'));
        if (array_key_exists('phrasing', $input)) $data['phrasing'] = $this->phrasing($input['phrasing']);
        // Existing XSS slots are editable via the local command. Forwarding also supports save and import.
        $data += array_intersect_key($previous, ['technicalSlots'=>true]);
        if (array_key_exists('technicalSlots', $input)) {
            $slots = $input['technicalSlots'];
            if (!is_array($slots)) throw new EmailPreparationException('profile_slot_invalid', 'Use a language map for technical slots.');
            foreach ($slots as $language => $entries) {
                if (!is_array($entries)) throw new EmailPreparationException('profile_slot_invalid', 'Use a language map for technical slots.');
                $slot = EmailWritingBlocks::OPERATOR_FORWARDING_SLOT;
                if (array_key_exists($slot, $entries)) {
                    $data['technicalSlots'][$language][$slot] = $this->technicalSlotText($slot, (string) $language, $entries[$slot]);
                }
            }
        }
        self::boundedJson($data);
        return $data;
    }

    private function technicalSlotText(string $slot, string $language, #[\SensitiveParameter] mixed $text): string
    {
        $multiline = $slot !== EmailWritingBlocks::OPERATOR_FORWARDING_SLOT;
        if (!$multiline && is_string($text)) $text = trim($text, " \t\r\n");
        if (!isset(EmailWritingBlocks::TECHNICAL_SLOTS[$slot]) || !in_array($language, ['de', 'en'], true)
            || trim($this->text($text, self::BLOCK_LENGTH, $multiline)) === '') {
            throw new EmailPreparationException('profile_slot_invalid', 'Choose a technical slot, a supported language and nonempty text.');
        }
        return $text;
    }

    private function blocks(mixed $input, array $previous): array
    {
        if (!is_array($input) || !array_is_list($input) || count($input) > self::MAX_BLOCKS) {
            throw new EmailPreparationException('profile_blocks', 'Check the fixed block names, positions and lengths.');
        }
        $blocks = [];
        foreach ($input as $block) {
            if (!is_array($block)) throw new EmailPreparationException('profile_blocks', 'Check the fixed block names, positions and lengths.');
            $name = is_string($block['name'] ?? null) ? trim($block['name']) : null;
            $text = $block['text'] ?? null;
            if ($name === '' && is_string($text) && trim($text) === '') continue;
            $position = $block['position'] ?? ($name === 'intro' ? 'opening' : 'closing');
            if ($name === null || !preg_match(self::BLOCK_NAME, $name) || isset($blocks[$name])
                || !is_string($text) || trim($text) === '' || !in_array($position, EmailWritingBlocks::POSITIONS, true)) {
                throw new EmailPreparationException('profile_blocks', 'Check the fixed block names, positions and lengths.');
            }
            $blocks[$name] = ['name' => $name, 'text' => $this->profileText($text, self::BLOCK_LENGTH, $previous[$name] ?? null), 'position' => $position];
        }
        return array_values($blocks);
    }

    /** Sentences in the sender's own words for the fields the writer composes, each bound to a kind of case. */
    private function phrasing(mixed $input): array
    {
        $invalid = new EmailPreparationException('profile_phrasing', 'Check the phrasing examples: field, language, type, contact, domains and a text of up to 600 characters.');
        if (!is_array($input) || !array_is_list($input) || count($input) > self::MAX_PHRASING) throw $invalid;
        $out = [];
        foreach ($input as $entry) {
            if (!is_array($entry) || !is_string($entry['text'] ?? null) || trim($entry['text']) === '') throw $invalid;
            $item = [];
            foreach (self::PHRASING_KEYS as $key => $allowed) {
                $value = $entry[$key] ?? ($key === 'field' || $key === 'language' ? null : 'any');
                if (!in_array($value, $allowed, true)) throw $invalid;
                $item[$key] = $value;
            }
            $item['text'] = $this->text(trim($entry['text']), 600, false);
            $out[] = $item;
        }
        return $out;
    }

    private function profileText(mixed $value, int $limit, ?string $previous): string
    {
        // Browser textareas normalize line endings. Preserve unchanged text and existing revisions above a lowered limit.
        if ($previous !== null && is_string($value)
            && str_replace(["\r\n", "\r"], "\n", $value) === str_replace(["\r\n", "\r"], "\n", $previous)) return $previous;
        return $this->text($value, $limit, true);
    }

    private function text(#[\SensitiveParameter] mixed $value, int $limit, bool $multiline): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $limit
            || preg_match($multiline ? '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u' : '/[\x00-\x1f\x7f]/u', $value)) throw new EmailPreparationException('profile_invalid', 'Check the profile field lengths and text format.');
        return $value;
    }
    private function revision(mixed $revision): int
    {
        if ((is_int($revision) && $revision > 0) || (is_string($revision) && preg_match('/^[1-9][0-9]{0,8}$/D', $revision))) return (int)$revision;
        throw $this->stale();
    }
    private function append(string $id, int $revision, #[\SensitiveParameter] array $data, bool $archived): void
    {
        $json = self::json($data);
        $row = ['profile_id' => $id, 'revision' => $revision, 'payload_json' => $json, 'payload_sha256' => hash('sha256', $json),
            'archived' => (int)$archived, 'created_at' => (new \DateTimeImmutable())->format(DATE_ATOM)];
        if (empty($data['technicalSlots'])) {
            $this->connection->insert('email_writing_profile_revision', $row);
            return;
        }
        // Keep the same SQLite transaction while bypassing DBAL's parameter logger and profiler.
        try {
            $native = $this->connection->getNativeConnection();
            $driver = $native instanceof \SQLite3 ? new Driver\SQLite3\Connection($native) : new Driver\PDO\Connection($native);
            $statement = $driver->prepare('INSERT INTO email_writing_profile_revision (profile_id, revision, payload_json, payload_sha256, archived, created_at) VALUES (?, ?, ?, ?, ?, ?)');
            foreach (array_values($row) as $index => $value) {
                $statement->bindValue($index + 1, $value, is_int($value) ? ParameterType::INTEGER : ParameterType::STRING);
            }
            $statement->execute();
        } catch (Driver\Exception) {
            throw new EmailPreparationException('profile_storage', 'Could not save the profile revision.', 503);
        }
    }
    private function decode(array $row): array
    {
        if (!hash_equals($row['payload_sha256'], hash('sha256', $row['payload_json']))) throw new EmailPreparationException('profile_storage', 'The saved writing profile could not be verified.', 503);
        $data = json_decode($row['payload_json'], true, 16, JSON_THROW_ON_ERROR);
        return $data + ['id' => $row['profile_id'], 'revision' => (int)$row['revision'], 'archived' => (bool)$row['archived'], 'builtin' => false, 'payloadHash' => $row['payload_sha256'], 'exampleCount' => count($data['examples']), 'createdAt' => $row['created_at']];
    }
    private function lock(): void { $this->connection->executeStatement('UPDATE email_writing_profile_settings SET default_revision=default_revision WHERE id=1'); }
    private function assertAvailable(): void { if (!$this->available()) throw new EmailPreparationException('profile_migration_required', 'Apply the writing profile migration before saving profiles.', 503); }
    private function stale(): EmailPreparationException { return new EmailPreparationException('profile_stale', 'This writing profile or default choice changed. Reload its current version before saving.', 409); }
    private static function json(#[\SensitiveParameter] array $data): string { return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }

    private static function boundedJson(#[\SensitiveParameter] array $data): string
    {
        $json = self::json($data);
        if (strlen($json) > 131072) throw new EmailPreparationException('profile_limit', 'The writing profile exceeds the 128 KiB size limit.');
        return $json;
    }
}
