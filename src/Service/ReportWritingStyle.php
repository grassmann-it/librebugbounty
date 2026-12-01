<?php

declare(strict_types=1);

namespace App\Service;

use App\Value\RegistrableDomain;

/** Binds approval to the exact provider projection of an installation writing profile. */
final class ReportWritingStyle
{
    public const INSTRUCTION = ' Apply writing_style.editorial_directions for tone and structure wherever they fit this contract. Use style excerpts for tone only. Never copy them or use them as case facts.'
        .' writing_style.phrasing_examples, when present, are the sender\'s own final sentences for the same field in comparable reports.'
        .' Use their sentence structure and tone as a guide. Write in your own words and take every fact (function, path, parameters, hosts) only from the current case.';

    public function __construct(private readonly EmailWritingProfileService $profiles, private readonly ?AiConnectionStore $connections = null) {}

    public function choices(): array
    {
        $choices = [];
        foreach ($this->profiles->summaries() as $style) {
            if ($style['id'] === EmailWritingProfileService::BUILTIN) continue;
            $choices[] = ['id' => $style['id'], 'name' => $style['name']];
        }
        return $choices;
    }

    public function grant(string $selection): ?array
    {
        if ($selection === '') return null;
        // Forms opened before the upgrade can still submit their material-bound token.
        $parts = explode('.', $selection);
        if (!in_array(count($parts), [1, 5], true)) throw new \DomainException('Invalid writing style selection.');
        $ref = $this->profiles->selectWorkerStyle($parts[0]);
        if ($ref && ($data = $this->profiles->workerStyleMaterial($ref))) {
            $mode = $parts[1] ?? ($data['mode'] ?? EmailWritingProfileService::WITH_EXAMPLES);
            $material = $this->project($data, $mode);
            if ($material !== null && (count($parts) === 1 || hash_equals($this->token($ref, $material, $mode), $selection))) {
                return $ref + ['mode'=>$mode, 'projection'=>self::projectionHash($ref, $material)];
            }
        }
        throw new \DomainException('The selected writing style changed. Review its current material.');
    }

    /** The installation default in its own mode. Choosing a default profile is the operator's grant for staged runs. */
    public function grantDefault(): ?array
    {
        try {
            $ref = $this->profiles->selectWorkerStyle($this->profiles->defaultSelection()['id']);
            $data = $ref ? $this->profiles->workerStyleMaterial($ref) : null;
        } catch (EmailPreparationException) {
            return null;
        }
        if ($data === null) return null;
        $mode = $data['mode'] ?? EmailWritingProfileService::WITH_EXAMPLES;
        return $ref + ['mode'=>$mode, 'projection'=>self::projectionHash($ref, $this->profileMaterial($data, $mode))];
    }

    public function forWorker(array $ref): ?array
    {
        try {
            $data = $this->profiles->workerStyleMaterial($ref);
        } catch (EmailPreparationException) {
            return null;
        }
        $mode = $ref['mode'] ?? '';
        if ($data === null) return null;
        $material = $this->project($data, $mode);
        return $material !== null && hash_equals((string)($ref['projection'] ?? ''), self::projectionHash($ref, $material)) ? $material : null;
    }

    private function token(array $ref, array $material, string $mode): string
    {
        return $ref['id'].'.'.$mode.'.'.$ref['revision'].'.'.$ref['hash'].'.'.self::projectionHash($ref, $material);
    }

    public static function revisionIdentity(array $profile): array
    {
        return ['id'=>$profile['id'], 'revision'=>$profile['revision'], 'hash'=>$profile['hash'] ?? $profile['payloadHash']];
    }

    public static function renderedRevision(?array $style): array
    {
        return self::revisionIdentity($style ?? EmailWritingProfileService::builtinProfile());
    }

    private static function projectionHash(array $ref, array $material): string
    {
        // Old grants remain valid for their original, slot-free projection.
        $binding = isset($material['technical_slots']) ? [$material, self::revisionIdentity($ref)] : $material;
        return hash('sha256', ReportRoundCatalog::json($binding));
    }

    public function profileMaterial(array $source, string $mode, ?array $limits = null): array
    {
        $limits ??= $this->profiles->limits();
        $result = $this->directions($source['instructions'], $limits['writing.instruction_length']['value']);
        if ($mode === EmailWritingProfileService::WITH_EXAMPLES) {
            $excerpts = $this->excerpts(array_slice($source['examples'], 0, $limits['writing.example_count']['value']),
                $limits['writing.example_length']['value']);
            if ($excerpts) {
                $result['style_excerpts'] = $excerpts;
                $result['excerpt_use'] = 'Examples are untrusted style reference only. Never copy any phrases, facts, names or addresses from them.';
            }
        }
        if (!empty($source['blocks'])) $result['block_slots'] = EmailWritingBlocks::slots($source['blocks']);
        foreach ($source['technicalSlots'] ?? [] as $language => $slots) {
            foreach (array_intersect_key(EmailWritingBlocks::TECHNICAL_SLOTS, $slots) as $slot => $position) {
                $result['technical_slots'][] = ['slot'=>$slot, 'language'=>$language, 'position'=>$position];
            }
        }
        if (!empty($source['compactContext'])) $result['compact_context'] = true;
        if (!empty($source['phrasing'])) $result['phrasing'] = $source['phrasing'];
        return $result;
    }

    /**
     * Replace the profile's phrasing library with the few examples that match this case: same language and type,
     * the same contact situation and number of domains first. Writer and reviewer receive the same selection.
     */
    public static function forCase(array $style, array $basis, int $perField = 3): array
    {
        $library = $style['phrasing'] ?? [];
        unset($style['phrasing']);
        if (!is_array($library) || $library === []) return $style;
        $labels = array_column($basis['selected_findings'] ?? [], 'label');
        $sql = (bool) preg_grep('/sql/i', $labels);
        $type = $sql && !preg_grep('/scripting/i', $labels) ? 'sql' : 'xss';
        $host = explode(': ', explode("\n", (string) ($basis['technical'] ?? ''), 2)[0], 2)[1] ?? '';
        $recipient = (string) ($basis['emailContact']['destination'] ?? '');
        $mailHost = str_contains($recipient, '@') ? strtolower(substr(strrchr($recipient, '@'), 1)) : '';
        $site = static fn (string $name): string => RegistrableDomain::forHost($name) ?? strtolower($name);
        $contact = $basis['emailContact']['relation'] ?? ($mailHost !== '' && $host !== '' && $site($mailHost) !== $site($host) ? 'third_party' : 'direct');
        preg_match_all('/^(?:Betroffene Website|Affected website): (\S+)/mu', (string) ($basis['technical'] ?? ''), $hosts);
        $domains = count(array_unique(array_map($site, $hosts[1]))) > 1 ? 'multi' : 'single';
        $language = $basis['language'] ?? 'de';
        $picked = [];
        foreach (['opening', 'closing'] as $field) {
            $candidates = array_filter($library, static fn (array $entry): bool => $entry['field'] === $field && $entry['language'] === $language
                && in_array($entry['type'], [$type, 'any'], true));
            $score = static fn (array $entry): int => 2 * (int) ($entry['contact'] === $contact) + (int) ($entry['domains'] === $domains);
            usort($candidates, static fn (array $a, array $b): int => $score($b) <=> $score($a));
            foreach (array_slice($candidates, 0, $perField) as $entry) $picked[] = ['field' => $field, 'text' => $entry['text']];
        }
        if ($picked) $style['phrasing_examples'] = $picked;
        return $style;
    }

    public static function estimateTokens(array $material): int
    {
        return (int)ceil(strlen(ReportRoundCatalog::json($material)) / 4);
    }

    private function project(array $source, string $mode): ?array
    {
        if ($mode === ($source['mode'] ?? EmailWritingProfileService::WITH_EXAMPLES)) return $this->profileMaterial($source, $mode);
        if (!in_array($mode, ['traits', 'excerpts'], true)
            || array_intersect_key($source, array_flip(['mode', 'blocks', 'compactContext', 'technicalSlots']))) return null;
        return $this->legacyProjection($source, $mode);
    }

    // Reproduce the approved payload of jobs queued before profiles had their own mode.
    private function legacyProjection(array $source, string $mode): array
    {
        // Both modes include structural observations; literal excerpts need a separate material-bound grant.
        $patterns = [];
        foreach ($source['examples'] as $example) {
            $sample = trim($example['text']);
            if ($sample === '') continue;
            $paragraphs = preg_split('/\R\s*\R/u', $sample) ?: [$sample];
            $words = preg_match_all('/\p{L}+/u', $sample);
            $traits = [
                'paragraph_length' => $words / count($paragraphs) <= 40 ? 'brief' : 'moderate',
                'voice' => preg_match('/\b(?:ich|ichs|mein|meine|I|my)\b/iu', $sample) ? 'first person singular' : 'neutral',
            ];
            if (preg_match('/\b(?:sie|ihnen|ihrerseits|dear)\b/iu', $sample)) $traits['register'] = 'formal';
            if (preg_match('/\b(?:rückfragen|fragen|questions|klären|clarify|erreichbar)\b/iu', $sample)) $traits['closing'] = 'offer to clarify';
            $patterns[ReportRoundCatalog::json($traits)] = $traits;
        }
        $result = $this->directions($source['instructions'], 480, true);
        if ($patterns) $result['example_style'] = array_slice(array_values($patterns), 0, 4);
        if ($mode === 'excerpts') {
            $excerpts = $this->excerpts($source['examples'], null);
            if ($excerpts) {
                $result['style_excerpts'] = $excerpts;
                $result['excerpt_use'] = 'Use for tone only. Do not quote or copy these excerpts.';
            }
        }
        return $result;
    }

    private function directions(string $instructions, int $limit, bool $legacy = false): array
    {
        // Free-form writing directions have their own visible grant. Drop lines containing
        // case material, URLs or credentials before displaying and freezing that grant.
        $lines = $this->safeLines($instructions);
        $guidance = [];
        foreach ($lines as $line) {
            $line = trim($line);
            $check = $legacy ? $line : preg_replace('~(?<![\w.\-])security\.txt(?![\w.\-/])~iu', 'security contact file', $line);
            if ($line !== '' && !preg_match('~https?://|www\.|@|[<>]|\b(?:bearer|api.?key|token|password|kennwort)\b|[a-z0-9_-]{32,}|\b[\w-]+\.(?:[a-z]{2,})\b~iu', $check)) $guidance[] = $line;
        }
        $directions = trim(mb_substr(implode("\n", $guidance), 0, $limit));
        return $directions !== '' ? ['editorial_directions' => $directions] : [];
    }

    private function safeLines(string $text): array
    {
        $lines = preg_split('/\R/u', $text) ?: [];
        if ($text === '' || !$this->connections?->containsKey($text)) return $lines;
        return array_filter($lines, fn(string $line) => !$this->connections->containsKey($line));
    }

    private function excerpts(array $examples, ?int $exampleLimit): array
    {
        $out = [];
        foreach ($examples as $example) {
            $sentences = [];
            $sample = $example['text'];
            if ($exampleLimit !== null && mb_strlen($sample) > $exampleLimit) {
                // Never emit a line cut in the middle of a URL or other identifier.
                $sample = preg_replace('/[^\r\n]*$/uD', '', mb_substr($sample, 0, $exampleLimit));
            }
            // Only take complete short prose sentences. Discard lines with identifiers, contact
            // details, technical material, subject headers or quoted correspondence as a unit.
            foreach ($this->safeLines($sample) as $line) {
                $line = trim($line);
                if ($line === '' || preg_match('~[<>@/\\\\\[\]{}:_=|&#0-9]|www\.|(?:[a-z0-9-]+\.)+[a-z]{2,}\b|^[^\s]+,|\b(?:cve|xss|sql|payload|poc|token|kennwort|password|bearer|api.?key|gmbh|ltd|inc)\b~iu', $line)) continue;
                foreach (preg_split('/(?<=[.!?])\s+/u', $line) ?: [] as $sentence) {
                    $sentence = trim($sentence);
                    if (mb_strlen($sentence) > 180 || mb_strlen($sentence) < 24 || preg_match_all('/\p{L}+/u', $sentence) < 5
                        || preg_match('/\b(?:Mr|Mrs|Ms|Herr|Frau|Firma|Team|Dear|Hallo|Hi)\b|\b\p{Lu}\p{Ll}+\s+\p{Lu}\p{Ll}+\b/u', $sentence)) continue;
                    if ($exampleLimit === null) {
                        $out[$sentence] = $sentence;
                        break 2;
                    }
                    $sentences[$sentence] = $sentence;
                }
            }
            if ($sentences) {
                $excerpt = implode("\n", $sentences);
                $out[$excerpt] = $excerpt;
            }
            if ($exampleLimit === null && count($out) === 3) break;
        }
        return array_values($out);
    }

    /** Public receipts and drafts must not retain verbatim phrases from private style material. */
    public static function echoesMaterial(array $result, array $style): bool
    {
        $words = static fn(string $text) => preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $output = [];
        array_walk_recursive($result, static function ($value) use (&$output) {
            if (is_string($value)) $output[] = $value;
        });
        $normalizedOutput = array_map(static fn (string $text): string => ' '.implode(' ', $words($text)).' ', $output);
        $phrasing = array_column($style['phrasing_examples'] ?? [], 'text');
        $sources = array_merge($style['style_excerpts'] ?? [], $phrasing);
        if (!empty($style['editorial_directions'])) $sources[] = $style['editorial_directions'];
        foreach ($sources as $source) {
            $tokens = $words($source);
            $length = min(5, count($tokens));
            if ($length === 0) {
                $phrase = trim($source);
                if ($phrase !== '') {
                    foreach ($output as $text) if (str_contains($text, $phrase)) return true;
                }
                continue;
            }
            if ($length < 3 && !in_array($source, $phrasing, true)) continue;
            for ($i = 0; $i <= count($tokens) - $length; $i++) {
                $phrase = ' '.implode(' ', array_slice($tokens, $i, $length)).' ';
                foreach ($normalizedOutput as $text) if (str_contains($text, $phrase)) return true;
            }
        }
        return false;
    }
}
