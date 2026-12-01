<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;

final class EmailWritingProfileImport
{
    public const MAX_BYTES = 196608;
    public const GENERIC_PROFILE = __DIR__.'/../../resources/writing-profiles/generic-writing-profiles.json';

    public function __construct(private readonly Connection $db, private readonly EmailWritingProfileService $profiles) {}

    public function genericProfile(): string
    {
        $json = is_file(self::GENERIC_PROFILE) ? file_get_contents(self::GENERIC_PROFILE, length: self::MAX_BYTES + 1) : false;
        if (!is_string($json)) throw new EmailPreparationException('profile_import_file', 'The generic profile is unavailable.');
        return $json;
    }

    public function preview(string $json): array
    {
        $available = $this->profiles->available();
        $inputs = $this->inputs($json);
        return array_map(function (array $input) use ($available): array {
            $source = $this->sourceHash($input);
            $existing = $available ? $this->existingMetadata($source) : null;
            return $existing ?? ($this->profiles->validateInput($input) + ['reused' => false]);
        }, $inputs);
    }

    public function import(string $json): array
    {
        if (!$this->profiles->available()) {
            throw new EmailPreparationException('profile_migration_required', 'Apply the writing profile migration first.', 503);
        }

        $inputs = $this->inputs($json);
        return $this->db->transactional(function () use ($inputs): array {
            $this->db->executeStatement('UPDATE email_writing_profile_settings SET default_revision=default_revision WHERE id=1');
            $imported = [];
            foreach ($inputs as $input) {
                $source = $this->sourceHash($input);
                $existing = $this->existing($source);
                if ($existing !== null) {
                    $imported[] = $existing;
                    continue;
                }
                $profile = $this->profiles->save($input);
                $this->db->insert('email_writing_import', ['source_hash' => $source, 'profile_id' => $profile['id'], 'claimed' => 1]);
                $imported[] = $profile + ['reused' => false];
            }
            return $imported;
        });
    }

    public function export(string $id): string
    {
        $profile = $this->profiles->get($id, true);
        $bundle = array_intersect_key($profile, array_flip(['name', 'instructions', 'examples']));
        if (isset($profile['mode'])) $bundle['modus'] = $profile['mode'];
        if (isset($profile['blocks'])) $bundle['bausteine'] = $profile['blocks'];
        if (isset($profile['compactContext'])) $bundle['compactContext'] = $profile['compactContext'];
        if (isset($profile['phrasing'])) $bundle['phrasing'] = $profile['phrasing'];
        foreach ($profile['technicalSlots'] ?? [] as $language => $slots) {
            if (isset($slots[EmailWritingBlocks::OPERATOR_FORWARDING_SLOT])) {
                $bundle['technicalSlots'][$language][EmailWritingBlocks::OPERATOR_FORWARDING_SLOT] = $slots[EmailWritingBlocks::OPERATOR_FORWARDING_SLOT];
            }
        }
        // Compact encoding keeps an exported profile inside the existing import size limit.
        return json_encode($bundle, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    }

    private function sourceHash(array $input): string
    {
        // Match receipts from the old CLI, including bundles staged before the upgrade.
        try {
            return hash('sha256', 'bundle/'.json_encode($input, JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            throw new EmailPreparationException('profile_invalid', 'Check the profile field lengths and text format.');
        }
    }

    private function existingMetadata(string $source): ?array
    {
        $row = $this->db->fetchAssociative(
            "SELECT p.id, json_extract(r.payload_json, '$.name') AS name, p.current_revision, p.archived
             FROM email_writing_import i
             JOIN email_writing_profile p ON p.id=i.profile_id
             JOIN email_writing_profile_revision r ON r.profile_id=p.id AND r.revision=p.current_revision
             WHERE i.source_hash=?",
            [$source],
        );
        return $row === false ? null : ['id' => $row['id'], 'name' => $row['name'], 'revision' => (int) $row['current_revision'],
            'archived' => (bool) $row['archived'], 'reused' => true];
    }

    private function existing(string $source): ?array
    {
        $id = $this->db->fetchOne('SELECT profile_id FROM email_writing_import WHERE source_hash=?', [$source]);

        return $id === false ? null : $this->profiles->get($id, true) + ['reused' => true];
    }

    private function inputs(string $json): array
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new EmailPreparationException('profile_import_size', 'Provide a JSON bundle up to 192 KiB.', 413);
        }

        try {
            $bundle = json_decode($json, false, 12, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new EmailPreparationException('profile_import_json', 'Expected a JSON profile or a non-empty list of profiles.');
        }
        $profiles = is_array($bundle) ? $bundle : [$bundle];
        if ($profiles === [] || count($profiles) > 50) {
            throw new EmailPreparationException('profile_import_json', 'Expected a JSON profile or a list of up to 50 profiles.');
        }
        return array_map($this->input(...), $profiles);
    }

    private function input(mixed $bundle): array
    {
        if (!$bundle instanceof \stdClass) {
            throw new EmailPreparationException('profile_import_json', 'Expected a JSON profile with a list of examples.');
        }
        $extended = array_intersect_key(get_object_vars($bundle), array_flip(['modus', 'mode', 'bausteine', 'blocks', 'compactContext', 'phrasing', 'formulierungen', 'technicalSlots']));
        $examples = property_exists($bundle, 'examples') ? $bundle->examples : ($extended ? [] : null);
        if (!is_array($examples)) throw new EmailPreparationException('profile_import_json', 'Expected a list of examples.');
        $input = ['action' => 'create', 'name' => $bundle->name ?? '', 'instructions' => $bundle->instructions ?? '',
            'example_names' => [], 'example_texts' => []];
        foreach ($examples as $example) {
            if (!$example instanceof \stdClass) {
                throw new EmailPreparationException('profile_examples', 'Each example needs a name and email text.');
            }
            $input['example_names'][] = $example->name ?? null;
            $input['example_texts'][] = $example->text ?? null;
        }
        foreach (['modus' => 'mode', 'mode' => 'mode', 'compactContext' => 'compactContext'] as $key => $field) {
            if (property_exists($bundle, $key)) $input[$field] = $bundle->$key;
        }
        foreach (['bausteine', 'blocks'] as $key) {
            if (property_exists($bundle, $key)) $input['blocks'] = $this->blockInput($bundle->$key);
        }
        foreach (['formulierungen', 'phrasing'] as $key) {
            if (property_exists($bundle, $key)) $input['phrasing'] = is_array($bundle->$key)
                ? array_map(static fn ($entry) => $entry instanceof \stdClass ? get_object_vars($entry) : $entry, $bundle->$key) : $bundle->$key;
        }
        if (property_exists($bundle, 'technicalSlots')) {
            $slots = $bundle->technicalSlots;
            $input['technicalSlots'] = $slots instanceof \stdClass
                ? array_map(static fn ($entries) => $entries instanceof \stdClass ? get_object_vars($entries) : $entries, get_object_vars($slots))
                : $slots;
        }

        return $input;
    }

    private function blockInput(mixed $blocks): mixed
    {
        if ($blocks instanceof \stdClass) {
            $named = [];
            foreach (get_object_vars($blocks) as $name => $text) $named[] = ['name' => $name, 'text' => $text];
            return $named;
        }
        return is_array($blocks) ? array_map(static fn ($block) => $block instanceof \stdClass ? get_object_vars($block) : $block, $blocks) : $blocks;
    }
}
