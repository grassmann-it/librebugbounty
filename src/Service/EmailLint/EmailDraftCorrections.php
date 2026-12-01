<?php

declare(strict_types=1);

namespace App\Service\EmailLint;

use App\Service\EmailWritingBlocks;

final class EmailDraftCorrections
{
    public const MANAGED_FORWARDING = 'managedForwarding';

    public static function apply(array $rendered, array $basis, array $config): array
    {
        if ((empty($config[self::MANAGED_FORWARDING]) && empty($rendered['requireOperatorForwarding'])) || !isset($basis['emailContact'])
            || ($basis['outputKind'] ?? null) === 'form_text') return $rendered;

        $values = $config['blockValues'] ?? [];
        if (isset($values[EmailWritingBlocks::PERSON])) return $rendered;
        $thirdParty = !isset($basis['platformBundle']) && (isset($values[EmailWritingBlocks::THIRD_PARTY]) || !empty($basis['bundleExternal'])
            || (!$values && ($basis['emailContact']['relation'] ?? null) === 'third_party'));
        return self::applyForwarding($rendered, $basis['language'], $thirdParty);
    }

    public static function applyForwarding(array $rendered, string $language, bool $thirdParty = false): array
    {
        $expected = (int) ($rendered['expectedForwarding'] ?? 0);
        $operatorSentence = $rendered['operatorForwardingSentence'] ?? null;
        $requireOperatorForwarding = !empty($rendered['requireOperatorForwarding']);
        if ($expected <= 0 || EmailBlockLint::forwarding($rendered['body'], $rendered['technical'] ?? '', $expected, missingOnly: true,
            operatorSentence: $operatorSentence, requireOperatorForwarding: $requireOperatorForwarding) === null) return $rendered;

        $sentence = $requireOperatorForwarding ? $operatorSentence : EmailWritingBlocks::managedForwarding($thirdParty, $language, $operatorSentence);
        $opening = self::openingParagraph($rendered, $sentence);
        if ($opening === null) return $rendered;
        [$paragraph, $offset] = $opening;
        $text = $requireOperatorForwarding ? EmailWritingBlocks::replaceOperatorForwarding($paragraph, $language, $sentence) : $paragraph;
        if ($text === $paragraph) {
            $end = strlen(rtrim($paragraph));
            $text = substr_replace($paragraph, ' '.$sentence, $end, 0);
        }
        return self::replaceParagraph($rendered, $paragraph, $text, $offset);
    }

    private static function openingParagraph(array $rendered, string $forwarding): ?array
    {
        $body = $rendered['body'];
        $technical = $rendered['technical'] ?? '';
        $technicalOffset = $technical === '' ? false : strpos($body, $technical);
        // A bundle can record its forwarding sentence as part of the statement itself.
        $statement = rtrim(str_replace($forwarding, '', $rendered['intro']['statement'] ?? ''));
        $opening = $rendered['opening'] ?? '';
        $fallback = null;
        $paragraphs = preg_split('/\R[\t ]*\R/u', $body, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE);
        if ($statement === '') $statement = EmailBlockLint::intro(array_column($paragraphs, 0), $forwarding)['statement'];
        foreach ($paragraphs as [$paragraph, $offset]) {
            if ($technicalOffset !== false && $offset >= $technicalOffset) break;
            if ($statement !== '' && str_contains($paragraph, $statement)) return [$paragraph, $offset];
            if ($fallback === null && str_contains("\n\n$opening\n\n", "\n\n$paragraph\n\n")
                && !preg_match('/\A[^\r\n]*,\h*$/uD', $paragraph)) $fallback = [$paragraph, $offset];
        }
        return $fallback;
    }

    private static function replaceParagraph(array $rendered, string $before, string $after, int $offset): array
    {
        $rendered['body'] = substr_replace($rendered['body'], $after, $offset, strlen($before));
        foreach ($rendered['sharedBlocks'] as &$block) {
            $block = substr(str_replace("\n\n$before\n\n", "\n\n$after\n\n", "\n\n$block\n\n"), 2, -2);
        }
        unset($block);
        if (isset($rendered['slot_check']['anchors']['opening'])) {
            $original = hash('sha256', str_replace(["\r\n", "\r"], "\n", $before));
            $corrected = hash('sha256', str_replace(["\r\n", "\r"], "\n", $after));
            foreach ($rendered['slot_check']['anchors']['opening'] as &$anchor) {
                if ($anchor === $original) $anchor = $corrected;
            }
            unset($anchor);
            $rendered['slot_check'] = EmailWritingBlocks::checkTechnicalSlots($rendered['slot_check'], $rendered['body']);
        }
        return $rendered;
    }
}
