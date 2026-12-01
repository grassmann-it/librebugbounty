<?php

namespace App\Service;

use App\Value\EvidenceKind;
use App\Value\FindingSeverity;
use App\Value\FindingStatus;
use App\Value\DomainVerificationMethod;
use App\Value\RetestMode;
use App\Value\RetestResult;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class ValidationService
{
    public const MAX_URL_LENGTH = 4096;
    public const FINDING_BROWSER_URL_ERROR = 'Bitte eine gültige HTTP(S)-PoC-URL auf der gespeicherten Falldomain hinterlegen.';
    public const HOSTNAME_PATTERN = '^(?=.{1,255}$)(?:(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$';

    public function __construct(private readonly ValidatorInterface $validator)
    {
    }

    public function normalizeHostname(string $hostname): string
    {
        $candidate = trim($hostname);

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $candidate)) {
            $parts = parse_url($candidate);
            $candidate = $parts['host'] ?? $candidate;
        } elseif (str_contains($candidate, '/')) {
            $candidate = explode('/', $candidate, 2)[0];
        }

        $candidate = strtolower(trim($candidate, ". \t\n\r\0\x0B"));

        if ($candidate === '') {
            throw new \InvalidArgumentException('Hostname must not be empty.');
        }

        if (function_exists('idn_to_ascii')) {
            $converted = idn_to_ascii($candidate, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($converted !== false) {
                $candidate = $converted;
            }
        }

        $this->assertHostname($candidate);

        return $candidate;
    }

    public function assertHostname(string $hostname): void
    {
        $this->assertNoViolation($this->validator->validate($hostname, [
            new Assert\NotBlank(),
            new Assert\Length(max: 255),
            new Assert\Regex(
                pattern: '/'.self::HOSTNAME_PATTERN.'/i',
                message: 'The hostname "{{ value }}" is not valid.',
            ),
        ]));

        if (preg_match('/\A[0-9.]+\z/', $hostname) === 1 && filter_var($hostname, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new \InvalidArgumentException(sprintf('The hostname "%s" is not valid.', $hostname));
        }
    }

    public function assertUrl(string $url): void
    {
        $this->assertNoViolation($this->validator->validate($url, [
            new Assert\NotBlank(),
            new Assert\Length(max: self::MAX_URL_LENGTH),
        ]));
    }

    /** @return array{scheme: string, hostname: string} */
    public function parseHttpUrl(string $url): array
    {
        if (preg_match('/[\x00-\x20\x7f]/', $url) || str_contains(strtok($url, '?#') ?: '', '\\')
            || !preg_match('~\A(https?)://([^:/?#@%]+)(?::([0-9]{1,5}))?(?=[/?#]|\z)~i', $url, $parts)
            || (isset($parts[3]) && ((int) $parts[3] < 1 || (int) $parts[3] > 65535))) {
            throw new \InvalidArgumentException('An absolute HTTP(S) URL without credentials and with a valid port is required.');
        }

        $host = str_ends_with($parts[2], '.') ? substr($parts[2], 0, -1) : $parts[2];
        if (str_starts_with($host, '.') || str_ends_with($host, '.')) {
            throw new \InvalidArgumentException('The URL hostname is not valid.');
        }
        $hostname = $this->normalizeHostname($host);
        // Chromium uses non-transitional IDNA. Reject labels that would bind to
        // a different host than the one already used by the domain policy.
        if (function_exists('idn_to_ascii')) {
            $compatibilityForm = \Normalizer::normalize($host, \Normalizer::FORM_KC);
            if ($compatibilityForm === false || preg_match('/[\x{00df}\x{03c2}\x{200c}\x{200d}]/u', $compatibilityForm)
                || idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46) !== $hostname) {
                throw new \InvalidArgumentException('Use an unambiguous URL hostname.');
            }
        }
        if (self::hasAmbiguousIpv4Hostname($hostname)) {
            throw new \InvalidArgumentException('The URL hostname is not valid.');
        }

        return ['scheme' => strtolower($parts[1]), 'hostname' => $hostname];
    }

    public static function hasAmbiguousIpv4Hostname(string $hostname): bool
    {
        // A special-scheme URL may interpret a numeric DNS label as IPv4.
        return preg_match('/(?:^|\.)(?:[0-9]+|0x[0-9a-f]*)\.?\z/i', $hostname)
            && filter_var($hostname, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false;
    }

    public function assertFindingBrowserUrl(string $url, string $storedHostname): void
    {
        if (strlen($url) > 8192) {
            throw new FindingFormException(self::FINDING_BROWSER_URL_ERROR, 'url');
        }
        try {
            ['hostname' => $hostname] = $this->parseHttpUrl($url);
        } catch (\InvalidArgumentException) {
            throw new FindingFormException(self::FINDING_BROWSER_URL_ERROR, 'url');
        }
        if (strcasecmp($hostname, $storedHostname) !== 0) {
            throw new FindingFormException(self::FINDING_BROWSER_URL_ERROR, 'url');
        }
    }

    public static function findingBrowserUrlMatches(?string $url, string $storedHostname): bool
    {
        if ($url === null || $url === '' || $storedHostname === '') {
            return false;
        }

        static $validation;
        $validation ??= new self(Validation::createValidator());
        try {
            $validation->assertFindingBrowserUrl($url, $storedHostname);
        } catch (FindingFormException) {
            return false;
        }

        return true;
    }

    public function assertScheme(string $scheme): void
    {
        $this->assertChoice(strtolower(trim($scheme)), ['http', 'https'], 'scheme');
    }

    public function assertHttpMethod(string $method): void
    {
        $this->assertChoice(strtoupper(trim($method)), ['GET', 'POST'], 'method');
    }

    public function assertStatus(string $status): void
    {
        $this->assertChoice($status, FindingStatus::values(), 'status');
    }

    public function assertSeverity(string $severity): void
    {
        $this->assertChoice($severity, FindingSeverity::values(), 'severity');
    }

    public function assertVerificationMethod(?string $method): void
    {
        if ($method === null) {
            return;
        }

        $this->assertChoice($method, DomainVerificationMethod::values(), 'verification-method');
    }

    public function assertEvidenceKind(string $kind): void
    {
        $this->assertChoice($kind, EvidenceKind::values(), 'kind');
    }

    public function assertRetestMode(string $mode): void
    {
        $this->assertChoice($mode, RetestMode::values(), 'mode');
    }

    public function assertRetestResult(string $result): void
    {
        $this->assertChoice($result, RetestResult::values(), 'result');
    }

    private function assertChoice(string $value, array $choices, string $label): void
    {
        $this->assertNoViolation($this->validator->validate($value, [
            new Assert\NotBlank(),
            new Assert\Choice(choices: $choices, message: sprintf('The %s "{{ value }}" is not valid.', $label)),
        ]));
    }

    private function assertNoViolation(iterable $violations): void
    {
        $messages = [];

        foreach ($violations as $violation) {
            $messages[] = $violation->getMessage();
        }

        if ($messages !== []) {
            throw new \InvalidArgumentException(implode(' ', $messages));
        }
    }
}
