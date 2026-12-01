<?php

namespace App\Service;

final class BrowserDiagnostics
{
    private const ERRORS = [
        'error', 'errorMessage', 'navigationError', 'screenshotCaptureError',
        'challengeInspectionError', 'initialChallengeInspectionError', 'currentChallengeInspectionError',
    ];

    /** Only structured metadata and classified errors belong in the history UI. */
    public static function details(array $record): array
    {
        $details = [];
        foreach (['timeoutMs', 'settleMs', 'challengeWaitMs', 'challengeWaitedMs', 'pocRevision', 'queuedPocRevision', 'httpStatus'] as $key) {
            if (is_int($record[$key] ?? null)) $details[$key] = $record[$key];
        }
        foreach (['challengeDetected', 'challengeCleared', 'screenshotCapturedFromDialog', 'stalePoc', 'staleFindingContext', 'recovery', 'screenshotRequested'] as $key) {
            if (is_bool($record[$key] ?? null)) $details[$key] = $record[$key];
        }
        foreach (['browser', 'browserName'] as $key) {
            if (in_array($record[$key] ?? null, ['chromium', 'firefox', 'webkit'], true)) $details[$key] = $record[$key];
        }
        foreach (['screenshotCaptureMethod', 'captureMethod'] as $key) {
            if (in_array($record[$key] ?? null, ['desktop', 'desktop-dialog', 'desktop-page', 'interactive-desktop-page', 'playwright'], true)) $details[$key] = $record[$key];
        }
        return self::safeErrors($record) + $details;
    }

    public static function captureMetadata(array $record): array
    {
        $record = array_replace($record, self::safeErrors($record));
        unset($record['consoleLogs'], $record['pageErrors'], $record['callLog']);
        foreach (['challengeSnapshot', 'initialChallengeSnapshot', 'snapshot'] as $key) {
            if (is_array($record[$key] ?? null)) {
                $snapshot = $record[$key];
                $record[$key] = self::safeErrors($snapshot);
                if (is_bool($snapshot['selectorMatched'] ?? null)) $record[$key]['selectorMatched'] = $snapshot['selectorMatched'];
            }
        }
        foreach (['challenge', 'initialChallenge', 'currentChallenge', 'workerMetadata'] as $key) {
            if (is_array($record[$key] ?? null)) $record[$key] = self::captureMetadata($record[$key]);
        }
        return $record;
    }

    public static function displayUrl(string $url): string
    {
        return preg_replace('~^(https?://)[^/]*@~i', '$1', preg_split('/[?#]/', $url, 2)[0]);
    }

    /** Mask observation credentials while preserving byte references into the stored artifact. */
    public static function redactObservationText(string $text, array $protected): string
    {
        $mask = static fn (array $match): string => str_repeat('*', strlen($match[0]));
        // Preserve the stored byte coordinates while masking executable markup and common credential forms.
        $patterns = [
            '~<(?:script|style|textarea)\b[^>]*>.*?(?:</(?:script|style|textarea)\s*>|\z)~is',
            '~<(?:input|meta)\b[^>]*>~is',
            '~\b(?:cookie|set-cookie|authorization)\s*:\s*[^\r\n<]+~i',
            '~\b(?:bearer|basic)\s+[a-z0-9._\~+/-]+=*~i',
            '~["\x27]?[\w.-]*(?:token|secret|password|passwd|cookie|auth(?:orization)?|credential|session(?:id)?|api[_-]?key|csrf|nonce)[\w.-]*["\x27]?\s*[:=]\s*(?:"[^"]*"|\x27[^\x27]*\x27|[^\s"\x27<>&,;]+)~i',
            '~https?://[^/\s<>"\x27]+@~i',
            '~[?&](?:amp;)?[\w.%-]+=[^\s"\x27<>&#]+~i',
            '~\b(?:eyJ[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+){1,2}|(?:sk|ghp|gho|github_pat|xox[baprs])[-_][a-zA-Z0-9_-]{8,})\b~',
        ];
        $text = preg_replace_callback($patterns, $mask, $text) ?? str_repeat('*', strlen($text));
        $longValues = $shortValues = [];
        foreach ($protected as $value) {
            if (strlen($value) > 2) {
                $longValues[$value] = str_repeat('*', strlen($value));
            } else {
                $shortValues[] = $value;
            }
        }
        $text = strtr($text, $longValues);
        foreach ($shortValues as $value) {
            $text = preg_replace_callback('~(?<![\p{L}\p{N}])'.preg_quote($value, '~').'(?![\p{L}\p{N}])~u', $mask, $text)
                ?? str_repeat('*', strlen($text));
        }
        return $text;
    }

    private static function safeErrors(array $record): array
    {
        $errors = [];
        $normalizer = new FindingProblemCauseNormalizer();
        foreach (self::ERRORS as $key) {
            $message = $record[$key] ?? null;
            if ($message !== null && $message !== false && $message !== '') {
                $errors[$key] = $normalizer->normalize(is_string($message) ? $message : null)->value;
            }
        }
        return $errors;
    }
}
