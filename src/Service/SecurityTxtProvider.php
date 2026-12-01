<?php
namespace App\Service;

use App\Dto\ContactDiscoveryResult;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Local contact discovery on fixed HTTPS paths with bounded redirects. */
final class SecurityTxtProvider implements ContactDiscoveryProviderInterface
{
    private const REQUEST_SECONDS = 6;

    public function __construct(private readonly HttpClientInterface $client, private readonly ?PublishedContactPage $pages = null) {}
    public function id(): string { return 'security_txt'; }
    public function label(): string { return 'security.txt'; }

    public function discover(string $hostname, ?ContactResearchClaim $claim = null): ContactDiscoveryResult
    {
        $hostname = strtolower(rtrim($hostname, '.'));
        $result = $this->securityTxt($hostname, $claim);
        // A published but unusable security.txt is the operator's stated channel; it is not silently replaced by a page read.
        if (in_array($result->status, ['found', 'invalid', 'expired'], true) || $this->pages === null || !HunterContactProvider::publicHostname($hostname)) return $result;

        // The site's own imprint, contact or privacy page, in that order, then its home page. Each address keeps its page and a quote.
        $form = null;
        foreach ($this->pages->ownPages($hostname, $claim) as ['url'=>$source, 'type'=>$type, 'page'=>$page, 'siteNames'=>$siteNames]) {
            $contacts = [];
            foreach (array_slice(array_keys($page['emails']), 0, 10) as $email) {
                $evidence = $page['evidence'][$email] ?? [];
                $quote = $evidence['quote'] ?? '';
                if ($quote === '' || PublishedContactPage::credited($quote, $email, $hostname)) continue;
                // A privacy, about or home page also names data protection officers, authorities and partners; only the site's own domain counts there.
                if ($type === 'operator_page' && !self::sameDomain($email, $hostname)) continue;
                $contact = ['channel'=>'email','value'=>$email,'quote'=>$quote]
                    + array_intersect_key($evidence, ['literal_quote'=>true, 'masked_quote_address'=>true]);
                $contacts[] = CarrierMailbox::fromPage($hostname, $contact, $source, $type, $page);
            }
            if ($page['form']) $form ??= [$source, $type, $page, $siteNames];
            if (!$contacts) continue;
            if ($page['form']) $contacts[] = ['channel'=>'web','value'=>$source];
            return $this->localPage($source, $type, $page, $siteNames, $contacts);
        }
        if ($form !== null) return $this->localPage(...$form, contacts: [['channel'=>'web','value'=>$form[0]]]);
        return $result;
    }

    private static function sameDomain(string $email, string $hostname): bool
    {
        $site = static fn (string $name): string => \App\Value\RegistrableDomain::forHost($name) ?? $name;
        return $site(strtolower(substr(strrchr($email, '@'), 1))) === $site(preg_replace('/^www\./', '', $hostname));
    }

    private function localPage(string $source, string $type, array $page, array $siteNames, array $contacts): ContactDiscoveryResult
    {
        $metadata = ['local_page'=>$type];
        if ($siteNames !== []) $metadata['site_names'] = $siteNames;
        if (isset($page['language'])) $metadata['contact_language'] = $page['language'];
        if ($type === 'imprint') {
            if (isset($page['operator'])) $metadata['operator'] = $page['operator'];
            $country = ContactOrigin::seat($page['text'] ?? '', includeOtherCountries: true);
            if ($country !== null) $metadata['operator_country'] = $country;
        }
        return new ContactDiscoveryResult('found', $source, $contacts, expires:(new \DateTimeImmutable('+7 days'))->format(DATE_ATOM),
            metadata:$metadata);
    }

    private function securityTxt(string $hostname, ?ContactResearchClaim $claim): ContactDiscoveryResult
    {
        if (!HunterContactProvider::publicHostname($hostname)) {
            return new ContactDiscoveryResult('error', '', warnings: ['Nur öffentliche DNS-Hostnamen werden abgefragt.']);
        }
        $notes = [];
        foreach (['/.well-known/security.txt', '/security.txt'] as $path) {
            $target = 'https://'.$hostname.$path;
            $redirectedFrom = null;
            try {
                // Allow at most two redirects and at most one delegation to another domain.
                for ($hop = 0; ; ++$hop) {
                    [$status, $headers, $body, $warning] = ContactResearchClaim::request($claim, self::REQUEST_SECONDS, fn () => $this->fetch($target));
                    if ($status < 300 || $status >= 400) break;
                    $location = $headers['location'][0] ?? '';
                    $next = self::sameSiteRedirect($target, $location, $hostname);
                    // One redirect to the security.txt of another domain (e.g. the agency's) is that domain's published file for this site.
                    if ($next === null && $hop < 2 && ($referred = self::crossSiteSecurityTxt($location, $hostname)) !== null) {
                        $notes[] = 'Weiterleitung von '.$path.' auf die security.txt von '.parse_url($referred, PHP_URL_HOST).' gefolgt.';
                        $redirectedFrom = $target;
                        $target = $referred;
                        $hop = 2;
                        continue;
                    }
                    if ($next === null && self::sameSiteTarget($target, $location, $hostname) !== null) {
                        // A same-site redirect to an error or home page means there is no file at this path.
                        $notes[] = 'Weiterleitung von '.$path.' auf eine andere Seite derselben Website gefolgt; dort keine security.txt.';
                        continue 2;
                    }
                    if ($next === null || $hop >= 2) return new ContactDiscoveryResult('error', $target, warnings: ['Die Weiterleitung konnte nicht als security.txt-Quelle bestätigt werden.']);
                    $notes[] = 'Weiterleitung von '.$path.' innerhalb derselben Website gefolgt.';
                    $target = $next;
                }
                if (in_array($status, [404, 410], true)) continue;
                if ($status !== 200) return new ContactDiscoveryResult('error', $target, warnings: ['HTTP '.$status]);
                if ($warning !== null) return new ContactDiscoveryResult('error', $target, warnings: [$warning]);
                // Many sites answer every path with their HTML page; that is no security.txt at all.
                if ($body === null) {
                    $notes[] = 'Unter '.$path.' liefert die Website eine HTML-Seite statt einer security.txt.';
                    continue;
                }
                return $this->parse($body, $target, redirectedFrom: $redirectedFrom);
            } catch (ContactResearchInterrupted $interruption) {
                throw $interruption;
            } catch (TimeoutExceptionInterface) {
                return new ContactDiscoveryResult('error', $target, warnings: [ContactResearchError::TIMEOUT]);
            } catch (TransportExceptionInterface) {
                return new ContactDiscoveryResult('error', $target, warnings: [ContactResearchError::TRANSPORT]);
            } catch (\LengthException) {
                return new ContactDiscoveryResult('error', $target, warnings: [ContactResearchError::TOO_LARGE]);
            } catch (\Throwable) {
                return new ContactDiscoveryResult('error', $target, warnings: ['Kontaktdaten konnten nicht abgerufen werden.']);
            }
        }
        return new ContactDiscoveryResult('not_found', 'https://'.$hostname.'/.well-known/security.txt', warnings: array_values(array_unique($notes)));
    }

    private function fetch(string $target): array
    {
        $response = $this->client->request('GET', $target, ['timeout' => 4, 'max_duration' => self::REQUEST_SECONDS, 'max_redirects' => 0,
            'headers' => ['Accept' => 'text/plain', 'User-Agent' => 'LibreBugBounty security.txt contact discovery'], 'buffer' => false,
            'on_progress' => static function (int $downloaded, int $size): void { if (max($downloaded, $size) > 65536) throw new \LengthException(); }]);
        try {
            $status = $response->getStatusCode();
            $headers = $response->getHeaders(false);
            if ($status !== 200 || strtolower(explode(';', $headers['content-type'][0] ?? '')[0]) !== 'text/plain') {
                return [$status, $headers, null, null];
            }
            $body = '';
            foreach ($this->client->stream($response, 4) as $chunk) {
                if ($chunk->isTimeout()) return [$status, $headers, null, ContactResearchError::TIMEOUT];
                $body .= $chunk->getContent();
                if (strlen($body) > 65536) return [$status, $headers, null, ContactResearchError::TOO_LARGE];
            }
            return [$status, $headers, $body, null];
        } finally {
            $response->cancel();
        }
    }

    /** An https redirect straight to /.well-known/security.txt of another public domain, or null. */
    public static function crossSiteSecurityTxt(string $location, string $hostname): ?string
    {
        if (strlen($location) > 1000 || !str_starts_with($location, 'https://')) return null;
        $host = ContactSourceEvidence::host($location);
        $site = static fn (string $name): string => \App\Value\RegistrableDomain::forHost($name) ?? $name;
        if ($host === null || $site($host) === $site($hostname) || !HunterContactProvider::publicHostname($host)) return null;
        $parts = parse_url($location);
        if (($parts['path'] ?? '') !== '/.well-known/security.txt' || isset($parts['query']) || isset($parts['user']) || isset($parts['port'])) return null;
        return 'https://'.strtolower($host).'/.well-known/security.txt';
    }

    /** An https redirect to a security.txt path on the same registrable domain, or null. */
    public static function sameSiteRedirect(string $from, string $location, string $hostname): ?string
    {
        $target = self::sameSiteTarget($from, $location, $hostname);
        return $target !== null && preg_match('~^/(?:\.well-known/)?security\.txt$~', (string) parse_url($target, PHP_URL_PATH)) ? $target : null;
    }

    /** The absolute https target of a redirect on the same registrable domain, or null. */
    private static function sameSiteTarget(string $from, string $location, string $hostname): ?string
    {
        if ($location === '' || strlen($location) > 1000) return null;
        if (str_starts_with($location, '/') && !str_starts_with($location, '//')) {
            $location = 'https://'.parse_url($from, PHP_URL_HOST).$location;
        }
        $host = ContactSourceEvidence::host($location);
        $site = static fn (string $name): string => \App\Value\RegistrableDomain::forHost($name) ?? $name;
        if ($host === null || !str_starts_with($location, 'https://') || $site($host) !== $site($hostname)) return null;
        return strtok($location, '#');
    }

    public function parse(string $body, string $source, ?\DateTimeImmutable $now = null, ?string $redirectedFrom = null): ContactDiscoveryResult
    {
        $now ??= new \DateTimeImmutable();
        if (strlen($body) > 65536 || !mb_check_encoding($body, 'UTF-8') || str_contains($body, "\0")) return new ContactDiscoveryResult('invalid', $source, warnings: ['Die security.txt-Datei hat ein ungültiges Format.']);
        $contacts = $policies = $languages = $expiresValues = $canonicals = [];
        $warnings = [];
        // A cleartext-signed file is read for its content; the signature itself is not verified, and the result says so.
        if (str_contains($body, '-----BEGIN PGP')) {
            if (!preg_match('/-----BEGIN PGP SIGNED MESSAGE-----\R(?:[A-Za-z-]+:[^\r\n]*\R)*\R(.*?)\R-----BEGIN PGP SIGNATURE-----/s', $body, $signed)) {
                return new ContactDiscoveryResult('invalid', $source, warnings: ['Die signierte security.txt-Datei hat ein ungültiges Format.']);
            }
            $body = preg_replace('/^- /m', '', $signed[1]);
            $warnings[] = 'Signierte security.txt; Signatur nicht geprüft.';
        }
        foreach (preg_split('/\r\n|\n|\r/', preg_replace('/^\xEF\xBB\xBF/', '', $body)) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) continue;
            if (!preg_match('/^([A-Za-z-]+):\s*(.*?)\s*$/D', $line, $match)) continue;
            [$unused, $field, $value] = $match;
            if (preg_match('/[\x00-\x20\x7f]/', $value) && !in_array(strtolower($field), ['preferred-languages'], true)) continue;
            switch (strtolower($field)) {
                case 'contact':
                    if (str_starts_with(strtolower($value), 'mailto:') && filter_var(substr($value, 7), FILTER_VALIDATE_EMAIL)) $contacts[$value] = ['channel' => 'email', 'value' => $value];
                    elseif ($this->httpsUrl($value)) $contacts[$value] = ['channel' => 'web', 'value' => $value];
                    else $warnings[] = 'Nicht unterstützter Kontaktweg wurde ausgelassen.';
                    break;
                case 'policy': if ($this->httpsUrl($value)) $policies[$value] = $value; break;
                case 'canonical': $canonicals[] = $value; break;
                case 'expires': $expiresValues[] = $value; break;
                case 'preferred-languages':
                    foreach (explode(',', $value) as $language) {
                        $language = trim($language);
                        if (preg_match('/^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*$/D', $language)) $languages[$language] = $language;
                    }
                    break;
            }
        }
        $expiry = null;
        if (count($expiresValues) === 1 && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $expiresValues[0])) {
            try { $candidate = new \DateTimeImmutable($expiresValues[0]); $errors = \DateTimeImmutable::getLastErrors(); if ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) $expiry = $candidate; } catch (\Exception) {}
        }
        $status = 'found';
        // A canonical location on the same registrable domain (www., preview., the bare domain) names the same file.
        $site = static fn (?string $url): ?string => ($host = ContactSourceEvidence::host($url)) === null ? null : (\App\Value\RegistrableDomain::forHost($host) ?? $host);
        $canonicalOk = $canonicals === [] || in_array($source, $canonicals, true)
            || in_array($site($source), array_map($site, $canonicals), true);
        if ($canonicals !== [] && $canonicalOk && !in_array($source, $canonicals, true)) $warnings[] = 'Kanonische Adresse auf derselben Domain: '.$canonicals[0];
        if ($contacts === [] || $expiry === null || !$canonicalOk) {
            $status = 'invalid';
            $warnings[] = 'Kontakt, gültiges Ablaufdatum oder passende kanonische Quelle fehlen.';
        } elseif ($expiry <= $now) {
            $status = 'expired';
            $warnings[] = 'Die veröffentlichten Kontaktdaten sind abgelaufen.';
        }
        return new ContactDiscoveryResult($status, $source, array_values($contacts), array_values($policies), array_values($languages),
            $expiry?->format(DATE_ATOM), array_values(array_unique($warnings)), $redirectedFrom === null ? [] : ['redirected_from'=>$redirectedFrom]);
    }

    private function httpsUrl(string $value): bool
    {
        $parts = parse_url($value);
        return filter_var($value, FILTER_VALIDATE_URL) && $parts !== false && ($parts['scheme'] ?? '') === 'https' && !isset($parts['user']) && !isset($parts['pass']);
    }
}
