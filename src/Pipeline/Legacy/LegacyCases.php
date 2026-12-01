<?php

declare(strict_types=1);

namespace App\Pipeline\Legacy;

final class LegacyCases
{
    public function read(string $root): array
    {
        $directory = LegacySource::path($root, 'cases');
        $names = $directory === null ? false : @scandir($directory);
        if ($names === false) {
            throw new \RuntimeException('source_unavailable');
        }

        $cases = [];
        $entries = [];
        foreach ($names as $name) {
            if (LegacySource::id($name) === null) {
                continue;
            }
            $ref = 'cases/'.$name;
            $path = LegacySource::path($root, $ref);
            if ($path === null) {
                $entries[] = LegacySource::entry('case', $ref, null, [LegacySource::scope()], 'legacy_case_unknown',
                    diagnostic: 'linked_case');
                continue;
            }
            if (!is_dir($path)) {
                continue;
            }
            $cases[$name] = $this->case($path);
        }

        $scopes = [];
        foreach ($cases as $name => $case) {
            $scopes[$name] = $case['scopes'];
            $ref = 'cases/'.$name;
            $entries[] = LegacySource::entry('case', $ref, $case['manifest'], $case['scopes'],
                $case['diagnostic'] === 'unreadable_case' ? 'legacy_case_unknown' : null, details: $case['manifest'],
                diagnostic: $case['diagnostic']);
            foreach ($case['artifacts'] as $file => $artifact) {
                $kind = $artifact['kind'];
                $details = $artifact['details'];
                $protection = $artifact['protection'];
                $artifactScopes = $case['scopes'];
                $diagnostic = $artifact['diagnostic'];
                if ($protection !== null) {
                    $details['case_id'] = (string) $name;
                    // A historical receipt covers only the members frozen with that version.
                    $version = $details['version'] ?? null;
                    $bundle = $case['versions'][$version] ?? null;
                    if ($bundle === null && $version !== null) {
                        $diagnostic ??= 'missing_receipt_version_snapshot';
                        if ($case['bundle'] || array_key_exists($version, $case['versions'])) {
                            $artifactScopes[] = LegacySource::scope();
                        }
                    }
                    foreach ($bundle ?? [] as $member) {
                        $candidate = $cases[$member['case_id']] ?? null;
                        if ($candidate === null || $member['original_hash'] === null
                            || $member['original_hash'] !== $candidate['manifest']['original_hash']) {
                            $artifactScopes[] = LegacySource::scope();
                            $diagnostic ??= 'unresolved_bundle_member';
                        } else {
                            array_push($artifactScopes, ...$candidate['scopes']);
                        }
                    }
                    $details['lead_scope_count'] = count($case['scopes']);
                }
                $entries[] = LegacySource::entry($kind, $ref.'/'.$file, $diagnostic, $artifactScopes, $protection, $details,
                    $diagnostic, $artifact['hash']);
            }
        }

        return ['entries' => $entries, 'scopes' => $scopes];
    }

    private function case(string $path): array
    {
        $files = @scandir($path);
        $files = $files === false ? [] : array_fill_keys($files, true);
        [$source, $sourceHash, $sourceError] = $this->object($path, $files, 'source.librebugbounty.json');
        [$finding, $findingHash, $findingError] = $this->object($path, $files, 'finding.json');
        [$integrity, $integrityHash, $integrityError] = $this->object($path, $files, 'integrity.json');
        [$bundle, $bundleHash, $bundleError] = $this->object($path, $files, 'bundle.json');

        $sourceHost = LegacySource::host($source['domain'] ?? null);
        $findingHost = LegacySource::host($finding['derived']['host'] ?? null);
        $id = LegacySource::id($source['finding_id'] ?? null);
        $originalHash = LegacySource::digest($integrity['poc_sha256'] ?? null);
        $sourceOriginalHash = LegacySource::digest($source['poc_sha256'] ?? null);
        $diagnostic = $sourceError ?? $findingError ?? $integrityError ?? $bundleError;
        $scopes = [LegacySource::scope($id, $sourceHost ?? $findingHost, $source['source_instance_id'] ?? null)];
        if (($sourceHost !== null && $findingHost !== null && $sourceHost !== $findingHost)
            || ($sourceOriginalHash !== null && $originalHash !== null && $sourceOriginalHash !== $originalHash)) {
            $scopes = [LegacySource::scope(host: $sourceHost), LegacySource::scope(host: $findingHost)];
            $diagnostic = 'conflicting_case_identity';
        } elseif ($sourceHash !== null && $id === null) {
            $diagnostic ??= 'invalid_source_id';
        }
        if (isset($files['pocs.json']) && $id === null && $findingHost === null) {
            $legacyBundle = $this->bytes($path.'/pocs.json');
            $legacyMembers = $legacyBundle === null ? null : json_decode($legacyBundle, true);
            if (is_array($legacyMembers) && array_is_list($legacyMembers) && $legacyMembers !== []) {
                $scopes = array_map(static fn (mixed $member): array => LegacySource::scope(host: $member['host'] ?? null), $legacyMembers);
            }
            $bundleHash ??= $legacyBundle === null ? null : hash('sha256', $legacyBundle);
        }

        $manifest = [
            'finding_hash' => $findingHash, 'source_hash' => $sourceHash, 'integrity_hash' => $integrityHash,
            'original_hash' => $originalHash ?? $sourceOriginalHash, 'input_hash' => LegacySource::digest($integrity['input_sha256'] ?? null),
            'report_snapshot_hash' => LegacySource::digest($source['snapshot_sha256'] ?? null),
            'bundle_hash' => $bundleHash, 'at' => $this->time($source['imported_at'] ?? null),
        ];
        $artifacts = [];
        $versions = [];
        foreach (array_keys($files) as $file) {
            $version = null;
            if (preg_match('/\A(email|review|content|snapshot)\.v([0-9]+)\.(txt|json)\z/', $file, $match)
                && ($match[1] === 'email' ? $match[3] === 'txt' : $match[3] === 'json')) {
                $kind = ['email' => 'mail', 'review' => 'review', 'content' => 'content', 'snapshot' => 'version_snapshot'][$match[1]];
                $version = (int) $match[2];
            } elseif (preg_match('/\Agmail\.v([0-9]+)\.[A-Za-z0-9_.-]+\.json\z/', $file, $match)) {
                $kind = 'draft_receipt';
                $version = (int) $match[1];
            } elseif (preg_match('/\Agmail-sent\.[A-Za-z0-9_.-]+\.json\z/', $file)) {
                $kind = 'sent_receipt';
            } else {
                continue;
            }

            if ($kind === 'version_snapshot') {
                [$snapshot, $hash, $error] = $this->object($path, $files, $file);
                $members = $snapshot['bundle']['members'] ?? [];
                if ($error !== null || !is_array($members) || !array_is_list($members) || array_key_exists($version, $versions)) {
                    $versions[$version] = null;
                    $error ??= 'ambiguous_version_snapshot';
                } else {
                    $versions[$version] = array_map(static fn (mixed $member): array => [
                        'case_id' => LegacySource::id($member['case'] ?? null), 'original_hash' => LegacySource::digest($member['poc_sha256'] ?? null),
                    ], $members);
                }
                $artifacts[$file] = ['kind' => $kind, 'hash' => $hash, 'details' => ['version' => $version],
                    'protection' => null, 'diagnostic' => $error];
            } elseif (in_array($kind, ['draft_receipt', 'sent_receipt'], true)) {
                $artifacts[$file] = $this->receipt($path, $files, $file, $kind, $version);
            } elseif ($kind === 'review') {
                [$review, $hash, $error] = $this->object($path, $files, $file);
                $sent = $review['sent'] ?? null;
                $sentAt = $this->time($sent['at'] ?? null);
                $mailHash = LegacySource::digest($sent['email_sha256'] ?? null);
                $manualSent = $sentAt !== null && $mailHash !== null && is_string($sent['user_statement'] ?? null)
                    && trim($sent['user_statement']) !== '';
                $artifacts[$file] = ['kind' => $kind, 'hash' => $hash, 'details' => [
                    'version' => $version, 'at' => $manualSent ? $sentAt : null, 'mail_hash' => $manualSent ? $mailHash : null,
                ], 'protection' => $manualSent ? 'legacy_manual_sent' : null, 'diagnostic' => $error];
            } else {
                $artifactPath = $path.'/'.$file;
                $hash = !is_link($artifactPath) && is_file($artifactPath) ? @hash_file('sha256', $artifactPath) : false;
                $artifacts[$file] = ['kind' => $kind, 'hash' => $hash ?: null, 'details' => ['version' => $version],
                    'protection' => null, 'diagnostic' => $hash === false ? 'unreadable_artifact' : null];
            }
        }

        return ['scopes' => $scopes, 'manifest' => $manifest, 'bundle' => isset($files['bundle.json']),
            'diagnostic' => $files === [] ? 'unreadable_case' : $diagnostic, 'versions' => $versions, 'artifacts' => $artifacts];
    }

    private function receipt(string $path, array $files, string $file, string $kind, ?int $version): array
    {
        [$data, $hash, $error] = $this->object($path, $files, $file);
        $state = LegacySource::id($data['state'] ?? null);
        $details = [
            'state' => $state, 'version' => $version ?? (is_int($data['version'] ?? null) ? $data['version'] : null),
            'draft_ref' => LegacySource::id($data['draft_id'] ?? null), 'message_ref' => LegacySource::id($data['message_id'] ?? null),
            'at' => $this->time($data['sent_at'] ?? $data['at'] ?? $data['created_at'] ?? null),
            'evidence_kind' => LegacySource::id($data['match'] ?? null),
            'draft_hash' => LegacySource::digest($data['draft_receipt_sha256'] ?? $data['sha256'] ?? null),
            'message_hash' => LegacySource::digest($data['message_sha256'] ?? null),
            'content_verified' => false,
        ];
        // Project recipient and account references without retaining personal addresses.
        foreach (['account' => 'account_ref', 'to' => 'recipient_key'] as $field => $key) {
            $value = $data[$field] ?? null;
            $details[$key] = is_string($value) && trim($value) !== '' ? hash('sha256', strtolower(trim($value))) : null;
        }

        if ($kind === 'draft_receipt') {
            $protection = match ($state) {
                'created', 'verified', 'superseded', 'cancelled_by_user' => $details['draft_ref'] === null
                    ? 'legacy_draft_unknown' : 'legacy_draft',
                default => 'legacy_draft_unknown',
            };
        } else {
            $protection = match (true) {
                $state === 'not_found' => null,
                $details['message_ref'] !== null && $details['evidence_kind'] === 'recipient_after_draft'
                    && $details['at'] !== null && $details['account_ref'] !== null && $details['recipient_key'] !== null => 'legacy_sent',
                default => 'legacy_sent_unknown',
            };
        }
        if ($version !== null && isset($data['version']) && $data['version'] !== $version) {
            $protection = 'legacy_draft_unknown';
            $error ??= 'receipt_version_mismatch';
        }

        return ['kind' => $kind, 'hash' => $hash, 'details' => $details, 'protection' => $protection, 'diagnostic' => $error];
    }

    private function object(string $path, array $files, string $file): array
    {
        if (!isset($files[$file])) {
            return [[], null, null];
        }
        $bytes = $this->bytes($path.'/'.$file);
        if ($bytes === null) {
            return [[], null, 'unreadable_artifact'];
        }
        $hash = hash('sha256', $bytes);

        try {
            return [LegacySource::object($bytes), $hash, null];
        } catch (\RuntimeException) {
            return [[], $hash, 'invalid_json'];
        }
    }

    private function bytes(string $path): ?string
    {
        $bytes = !is_link($path) && is_file($path) ? @file_get_contents($path) : false;

        return $bytes === false ? null : $bytes;
    }

    private function time(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A\d{4}-\d\d-\d\d[T ]\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)?\z/', $value)
            ? $value : null;
    }
}
