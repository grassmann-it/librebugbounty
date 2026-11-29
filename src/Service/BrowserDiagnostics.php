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
