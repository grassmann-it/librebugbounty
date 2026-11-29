<?php

namespace App\Service;

use App\Value\FindingProblemCause;

final class FindingProblemCauseNormalizer
{
    public function normalize(?string $message, ?int $httpStatus = null): FindingProblemCause
    {
        $storedCause = $message === null ? null : FindingProblemCause::tryFrom($message);
        if ($storedCause !== null) {
            return $storedCause;
        }

        // Playwright appends request URLs and action history after the actual error.
        $summary = preg_split('/^\h*(?:Call log|Browser logs?):/mi', $message ?? '', 2)[0];
        $summary = preg_replace('~https?://\S+~i', '', $summary);

        return match (true) {
            preg_match('/\b(?:timeout(?:error)?|timed[ -]out|err_(?:connection_)?timed_out|etimedout|ns_error_net_timeout)\b/i', $summary) === 1
                => FindingProblemCause::TIMEOUT,
            preg_match('/\b(?: err_(?:cert|ssl|tls)_\w+ | (?:sec|ssl)_error_\w+
                | (?:ssl|tls)\s+(?:error|handshake|certificate|connect)
                | certificate\s+(?:verify\s+failed|has\s+expired|is\s+not\s+trusted) | self[- ]signed\s+certificate )\b/ix', $summary) === 1
                => FindingProblemCause::TLS,
            preg_match('/\b(?: err_(?:name_not_resolved|dns_\w+|connection_\w+|address_\w+|internet_disconnected|network_changed
                | proxy_connection_failed|tunnel_connection_failed) | ns_error_unknown_host | enotfound | eai_again
                | econn(?:refused|reset|aborted) | ehostunreach | enetunreach | getaddrinfo
                | could\s+not\s+resolve\s+host(?:name)? | connection\s+(?:refused|reset|closed|failed)
                | failed\s+to\s+connect | network\s+is\s+unreachable )\b/ix', $summary) === 1
                => FindingProblemCause::CONNECTION,
            preg_match('/\b(?: (?:browser|page|renderer|target)\s+(?:crashed|closed|disconnected|has\s+(?:been\s+closed|crashed))
                | browser\s+process\s+(?:exited|terminated) | sigsegv )\b/ix', $summary) === 1
                => FindingProblemCause::BROWSER_CRASH,
            preg_match('/\b(?: (?:blank|empty|black)\s+(?:screenshot|image|frame)
                | (?:screenshot(?:\s+buffer)?|image|frame)\s+(?:(?:is|was)\s+)?(?:blank|empty|black)
                | screenshot\s+capture\s+completed\s+without\s+an\s+image | did\s+not\s+return\s+a\s+screenshot )\b/ix', $summary) === 1
                => FindingProblemCause::EMPTY_SCREENSHOT,
            preg_match('~\b(?: http(?:/\d(?:\.\d)?|\s+(?:status(?:\s+code)?|error|response(?:\s+status)?))? | status\s+code )
                [\s:=]+[45]\d{2}\b | \berr_http_response_code_failure\b~ix', $summary) === 1,
            $httpStatus >= 400 && $httpStatus <= 599 => FindingProblemCause::HTTP_STATUS,
            default => FindingProblemCause::OTHER,
        };
    }

    public function safeMessage(string $message, string $fallback, ?int $httpStatus = null): string
    {
        $cause = $this->normalize($message, $httpStatus);

        return $cause === FindingProblemCause::OTHER ? $fallback : $cause->value;
    }
}
