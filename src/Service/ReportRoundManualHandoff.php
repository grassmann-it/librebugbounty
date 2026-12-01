<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Finding;

final class ReportRoundManualHandoff
{
    public const MAX_ANSWER_BYTES = 65536;

    public function __construct(private readonly ReportRoundService $rounds) {}

    public static function choices(array $connections, string $role, ?string $default = null): array
    {
        $choices = [];
        $suggested = '';
        $kind = $role === 'reviewer' ? 'review' : 'writer';
        foreach ($connections as $program => $connection) {
            $preset = AiConnectionStore::PRESETS[$program] ?? null;
            if (($preset['kind'] ?? null) !== 'cli') continue;
            $preferred = $connection['preferred'][$role] ?? null;
            $assigned = AiConnectionStore::modelRoles($connection, 'cli');
            foreach ($connection['models'] as $model) {
                $choice = hash('sha256', ReportRoundCatalog::json([$program, $model]));
                $forRole = in_array($role, $assigned[$model] ?? [], true);
                if ($forRole && $default === AiConnectionStore::profileId($program, $model)) $suggested = $choice;
                $instruction = ReportRoundAdapter::profileInstruction(
                    ['prompts'=>[$role=>self::rolePrompt($connection, $model, $role)]], $kind);
                $choices[$choice] = [
                    'program' => $program, 'name' => $preset['name'], 'model' => $model,
                    'preferred' => $preferred === $model, 'assigned' => $forRole,
                    'roleModel' => $preferred,
                    'generation' => $connection['generation'],
                    'included' => AiConnectionStore::modelBilling($program, $connection, $model) === 'subscription',
                    'instruction' => $instruction,
                    'promptSource' => $connection['promptSources'][$model][$role] ?? null,
                ];
            }
        }
        return compact('choices', 'suggested');
    }

    public static function rolePrompt(array $connection, string $model, string $role): string
    {
        return $connection['modelPrompts'][$model][$role]
            ?? (($connection['preferred'][$role] ?? null) === $model ? ($connection['prompt'][$role] ?? '') : '');
    }

    public static function text(string $instruction, array $input): string
    {
        return $instruction."\n\n".ReportRoundCatalog::json($input);
    }

    public function submit(Finding $finding, string $round, string $language, string $basis, ?string $target,
        array $choice, string $fingerprint, string $answer, string $locale): string
    {
        return $this->rounds->importManual($finding, $round, $language, $basis, $target, $choice, $fingerprint,
            self::decode($answer, $target === null ? 'writer' : 'review', $locale));
    }

    public static function decode(string $answer, string $kind, string $locale = 'en'): mixed
    {
        if (strlen($answer) > self::MAX_ANSWER_BYTES) {
            throw new \LengthException('The response is too large.');
        }
        $value = json_decode($answer, true, 16, JSON_THROW_ON_ERROR);
        if ($kind !== 'review' && $value === ['status'=>'missing_context']) {
            throw new \DomainException($locale === 'de'
                ? 'Das Modell meldet fehlenden Kontext. Ergänze die Fallgrundlage und bereite den Prompt neu vor.'
                : 'The model reported missing context. Update the report basis and prepare the prompt again.');
        }
        return $value;
    }

    public static function validate(string $kind, mixed $response, ?array $draft, array $basis, int $members = 0,
        ?bool $allowLeadingGreeting = null): array
    {
        $validated = ReportRoundAdapter::validate($kind, $response, $draft, $members);
        $allowLeadingGreeting ??= ($basis['outputKind'] ?? null) !== 'form_text';
        if ($kind !== 'review' && ($problem = WriterProse::problem($validated, $basis['language'], $allowLeadingGreeting)) !== null) {
            throw new ReportOutputException($problem, 'The imported text contains a greeting, sign-off or sentence that does not fit the draft.');
        }
        ksort($validated);
        if (isset($validated['citation'])) ksort($validated['citation']);
        return $validated;
    }
}
