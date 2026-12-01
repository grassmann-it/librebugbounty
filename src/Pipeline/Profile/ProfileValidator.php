<?php

declare(strict_types=1);

namespace App\Pipeline\Profile;

final class ProfileValidator
{
    private const CONTACT_STEPS = [
        'select', 'guard', 'cribrum.read', 'operator.resolve', 'bundle.claim', 'contact.research', 'contact.select',
    ];
    private const TEXT_STEPS = ['write', 'compose', 'review.full'];
    private const STEP_ORDER = [...self::CONTACT_STEPS, ...self::TEXT_STEPS, 'revise', 'export.text', 'dedupe', 'gmail.draft'];
    private const ROLE_STEPS = [
        'research' => ['operator.resolve', 'contact.research'],
        'author' => ['write', 'revise'],
        'reviewer' => ['review.full'],
        'gmailWriter' => ['gmail.draft'],
    ];

    /**
     * Validate a decoded JSON definition. Route references may still be unresolved.
     *
     * @param array<string, array{model?: string, family?: string}> $bindings Indexed by local route reference.
     * @return array{errors: list<array{code: string, path: string, step?: string}>, warnings: list<array{code: string, path: string}>}
     */
    public function validate(mixed $profile, ?\DateTimeInterface $cutoff = null, array $bindings = []): array
    {
        $errors = [];
        $warnings = [];
        $required = ['schemaVersion', 'key', 'name', 'mode', 'selection', 'steps', 'routes', 'style', 'limits'];
        $optional = ['language', 'hunter', 'mailKind'];
        if (!$this->objectFields($profile, '', $required, $optional, $errors)) {
            return ['errors' => $errors, 'warnings' => $warnings];
        }

        foreach ([
            'schemaVersion' => $profile->schemaVersion === 1,
            'key' => $this->isId($profile->key),
            'name' => is_string($profile->name) && preg_match('/\A.{1,100}\z/su', $profile->name) === 1,
            'mode' => in_array($profile->mode, ['simulation', 'live'], true),
            'style' => $profile->style === null || (is_string($profile->style) && mb_check_encoding($profile->style, 'UTF-8')),
        ] as $field => $valid) {
            if (!$valid) {
                $errors[] = ['code' => 'invalid_value', 'path' => '/'.$field];
            }
        }
        foreach ([
            'language' => ['policy_or_correspondence', 'de', 'en'],
            'hunter' => ['off', 'authorized_supplement'],
            'mailKind' => ['first_contact', 'forwarding', 'follow_up', 'reply', 'additional'],
        ] as $field => $values) {
            if (property_exists($profile, $field) && !in_array($profile->$field, $values, true)) {
                $errors[] = ['code' => 'invalid_value', 'path' => '/'.$field];
            }
        }

        $this->checkSelection($profile->selection, $profile->mode, $cutoff, $errors);
        $this->checkLimits($profile->limits, $errors);
        $this->checkSteps($profile->steps, $errors);
        if ($this->objectFields($profile->routes, '/routes', [], array_keys(self::ROLE_STEPS), $errors)) {
            foreach (get_object_vars($profile->routes) as $role => $reference) {
                if (!$this->isId($reference)) {
                    $errors[] = ['code' => 'invalid_value', 'path' => '/routes/'.$role];
                }
            }
            if (is_array($profile->steps)) {
                foreach ($this->requiredRoles($profile->steps) as $role) {
                    if (!property_exists($profile->routes, $role)) {
                        $errors[] = ['code' => 'missing_route', 'path' => '/routes/'.$role];
                    }
                }
            }
        }
        if ($errors === []) {
            $warnings = $this->reviewWarnings($profile, $bindings);
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * The caller supplies the frozen cutoff in its business timezone and the
     * usable bindings selected by the routing layer. Simulation needs no bindings.
     *
     * @param array<string, array{model?: string, family?: string}> $bindings
     */
    public function validateForRun(mixed $profile, \DateTimeInterface $cutoff, array $bindings): array
    {
        $result = $this->validate($profile, $cutoff, $bindings);
        if ($result['errors'] !== [] || $profile->mode !== 'live') {
            return $result;
        }
        foreach ($this->requiredRoles($profile->steps) as $role) {
            if (!isset($bindings[$profile->routes->$role])) {
                $result['errors'][] = ['code' => 'unresolved_route', 'path' => '/routes/'.$role];
            }
        }

        return $result;
    }

    private function checkSelection(mixed $selection, mixed $mode, ?\DateTimeInterface $cutoff, array &$errors): void
    {
        if (!$this->objectFields($selection, '/selection', ['source', 'from', 'until', 'geo', 'order', 'kind', 'chunk'], [], $errors)) {
            return;
        }
        foreach ([
            'source' => in_array($selection->source, ['selected', 'ledger', 'demo'], true),
            'until' => $selection->until === 'run_cutoff',
            'geo' => in_array($selection->geo, ['research_scope', 'epc_sepa'], true),
            'order' => $selection->order === 'source_date_desc_id_asc',
            'kind' => in_array($selection->kind, ['eligible', 'pure_xss'], true),
            'chunk' => $this->isInteger($selection->chunk, 1, 25),
        ] as $field => $valid) {
            if (!$valid) {
                $errors[] = ['code' => 'invalid_value', 'path' => '/selection/'.$field];
            }
        }
        if ($selection->source === 'demo' && $mode !== 'simulation') {
            $errors[] = ['code' => 'demo_requires_simulation', 'path' => '/selection/source'];
        }
        if ($selection->from === null) {
            return;
        }
        if (!is_string($selection->from) || !preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $selection->from, $date)
            || !checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
            $errors[] = ['code' => 'invalid_date', 'path' => '/selection/from'];
        } elseif ($cutoff !== null && $selection->from > $cutoff->format('Y-m-d')) {
            $errors[] = ['code' => 'date_after_cutoff', 'path' => '/selection/from'];
        }
    }

    private function checkLimits(mixed $limits, array &$errors): void
    {
        $ranges = [
            'parallel' => [1, 8],
            'runMicroUsd' => [0, PHP_INT_MAX],
            'itemMicroUsd' => [0, PHP_INT_MAX],
            'maxRevisions' => [0, 3],
            'quotaReservePct' => [0, 100],
        ];
        if (!$this->objectFields($limits, '/limits', array_keys($ranges), [], $errors)) {
            return;
        }
        foreach ($ranges as $field => [$min, $max]) {
            if (!$this->isInteger($limits->$field, $min, $max)) {
                $errors[] = ['code' => 'invalid_value', 'path' => '/limits/'.$field];
            }
        }
        if (is_int($limits->itemMicroUsd) && is_int($limits->runMicroUsd) && $limits->itemMicroUsd > $limits->runMicroUsd) {
            $errors[] = ['code' => 'item_budget_exceeds_run', 'path' => '/limits/itemMicroUsd'];
        }
    }

    private function checkSteps(mixed $steps, array &$errors): void
    {
        if (!is_array($steps) || !array_is_list($steps) || $steps === []) {
            $errors[] = ['code' => 'invalid_value', 'path' => '/steps'];

            return;
        }
        $seen = [];
        foreach ($steps as $index => $step) {
            if (!in_array($step, self::STEP_ORDER, true)) {
                $errors[] = ['code' => 'invalid_step', 'path' => '/steps/'.$index];
            } elseif (isset($seen[$step])) {
                $errors[] = ['code' => 'duplicate_step', 'path' => '/steps/'.$index];
            } else {
                $seen[$step] = true;
            }
        }
        if (count($seen) !== count($steps)) {
            return;
        }

        $ordered = array_values(array_intersect(self::STEP_ORDER, $steps));
        if ($steps !== $ordered || $steps[0] !== 'select') {
            $errors[] = ['code' => 'invalid_step_order', 'path' => '/steps'];
        }
        $lastContactStep = array_search($ordered[array_key_last($ordered)], self::CONTACT_STEPS, true);
        $required = $lastContactStep === false
            ? [...self::CONTACT_STEPS, ...self::TEXT_STEPS]
            : array_slice(self::CONTACT_STEPS, 0, $lastContactStep + 1);
        foreach (array_diff($required, $steps) as $step) {
            $errors[] = ['code' => 'missing_step', 'path' => '/steps', 'step' => $step];
        }
        if (isset($seen['gmail.draft']) !== isset($seen['dedupe'])) {
            $errors[] = ['code' => 'incomplete_gmail_branch', 'path' => '/steps'];
        }
        if (isset($seen['gmail.draft']) && !isset($seen['export.text'])) {
            $errors[] = ['code' => 'missing_form_branch', 'path' => '/steps'];
        }
    }

    private function requiredRoles(array $steps): array
    {
        // Only strings can match step names. Invalid entries are reported by checkSteps().
        $steps = array_filter($steps, is_string(...));

        return array_keys(array_filter(self::ROLE_STEPS, static fn (array $uses): bool => array_intersect($uses, $steps) !== []));
    }

    private function reviewWarnings(\stdClass $profile, array $bindings): array
    {
        if (!in_array('review.full', $profile->steps, true)) {
            return [];
        }
        $author = $bindings[$profile->routes->author] ?? [];
        $reviewer = $bindings[$profile->routes->reviewer] ?? [];
        foreach (['model' => 'same_model', 'family' => 'same_model_family'] as $field => $code) {
            if (($author[$field] ?? '') !== '' && strcasecmp($author[$field], $reviewer[$field] ?? '') === 0) {
                return [['code' => $code, 'path' => '/routes/reviewer']];
            }
        }

        return [];
    }

    private function objectFields(mixed $value, string $path, array $required, array $optional, array &$errors): bool
    {
        if (!$value instanceof \stdClass) {
            $errors[] = ['code' => 'expected_object', 'path' => $path];

            return false;
        }
        $fields = array_keys(get_object_vars($value));
        $missing = array_diff($required, $fields);
        $unknown = array_diff($fields, $required, $optional);
        foreach ($missing as $field) {
            $errors[] = ['code' => 'missing_field', 'path' => $path.'/'.$field];
        }
        foreach ($unknown as $field) {
            $errors[] = ['code' => 'unknown_field', 'path' => $path.'/'.str_replace(['~', '/'], ['~0', '~1'], (string) $field)];
        }

        return $missing === [] && $unknown === [];
    }

    private function isId(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-z][a-z0-9._-]{0,79}\z/', $value) === 1;
    }

    private function isInteger(mixed $value, int $min, int $max): bool
    {
        return is_int($value) && $value >= $min && $value <= $max;
    }
}
