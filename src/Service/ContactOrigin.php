<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;

/**
 * Where the selected reporting address was published, as far as the contact research can prove it:
 * the page (URL and kind), the mailbox's role and the operator named there. Nothing is inferred.
 *
 * @phpstan-type Origin array{url:?string, type:?string, role:string, operator:string, provider:string}
 */
final class ContactOrigin
{
    /** Kinds of published pages, derived from the source URL. */
    public const TYPES = ['security_txt', 'imprint', 'contact_page', 'privacy', 'disclosure', 'operator_page'];

    /** The optional reader supplies parsed pages for a URL and any site names attested by the contact evidence. */
    public static function forFinding(Connection $db, string $findingId, PublishedContactPage|\Closure|null $pages = null, ?array $selection = null,
        bool $selectedPublicationOnly = false, bool $guardOperatorNames = false, ?string $pageTitle = null): ?array
    {
        $route = $selection ?? $db->fetchAssociative('SELECT destination, source, provenance FROM finding_contact_route WHERE finding_id=?', [$findingId]);
        if ($route === false) return null;
        $provenance = json_decode((string) $route['provenance'], true) ?: [];
        $provider = (string) ($provenance['provider'] ?? $provenance['origin'] ?? '');
        $evidence = [];
        $result = [];
        if (is_string($provenance['attempt_id'] ?? null)) {
            $result = json_decode((string) $db->fetchOne('SELECT result FROM contact_discovery WHERE id=? AND finding_id=?',
                [$provenance['attempt_id'], $provenance['bundle_source'][0] ?? $findingId]), true) ?: [];
            foreach ($result['contacts'] ?? [] as $contact) {
                $value = is_string($contact['value'] ?? null) ? preg_replace('/^mailto:/i', '', $contact['value']) : '';
                if (strcasecmp($value, (string) $route['destination']) === 0) { $evidence = $contact; break; }
            }
        }
        $siteNames = [...(array) ($result['metadata']['site_names'] ?? []), $pageTitle];
        $readPage = match (true) {
            $pages instanceof PublishedContactPage => static fn (string $url): ?array => $pages->read($url,
                includeSalutationOperator: $guardOperatorNames, salutationSiteNames: $siteNames),
            $pages !== null => static fn (string $url): ?array => $pages($url, $siteNames),
            default => null,
        };
        $origin = self::from(is_string($route['source']) ? $route['source'] : null, $provider, $evidence);
        $redirectedFrom = $result['metadata']['redirected_from'] ?? null;
        if ($provider === 'security_txt' && $evidence && $origin['type'] === 'security_txt'
            && ($result['source'] ?? null) === $origin['url'] && is_string($redirectedFrom) && EmailWritingBlocks::isSecurityTxt($redirectedFrom)) {
            $origin['securityTxtRedirectedFrom'] = $redirectedFrom;
        }
        if ($provider === 'ai_web' && ($evidence['channel'] ?? null) !== 'web'
            && !ContactSourceEvidence::webMailbox($evidence, (string) $route['destination'],
                (string) ($result['queried_domain'] ?? ContactSourceEvidence::host($origin['url'])), $route['source'])) {
            return ['role'=>'', 'operator'=>''] + $origin;
        }
        $carrier = [];
        if ($evidence && $origin['url'] !== null && ($evidence['channel'] ?? null) === 'email') {
            $host = $result['queried_domain'] ?? ContactSourceEvidence::host($origin['url']);
            $carrier = CarrierMailbox::stored($host, $route['destination'], $evidence, $result, $provider)['origin'] ?? [];
            $origin = $carrier + $origin;
        }
        $quote = $evidence['quote'] ?? $evidence['ai_web']['quote'] ?? null;
        $operatorPage = in_array($origin['type'], ['imprint', 'contact_page', 'operator_page', 'privacy'], true);
        // A company with legal form right at the mailbox on the cited page is the operator ("Nimbus Parcel Sweden AB Org. nr. …").
        if ($origin['operator'] === '' && $operatorPage && is_string($evidence['quote'] ?? null)) {
            $origin['operator'] = self::clean(PublishedContactPage::legalName($evidence['quote']) ?? self::registeredName($evidence['quote']) ?? '');
            if ($origin['operator'] !== '') $origin['legalName'] = $origin['operator'];
        }
        if ($guardOperatorNames && $operatorPage && is_string($quote)) {
            $host = ContactSourceEvidence::host($origin['url']);
            $site = $host === null ? '' : (\App\Value\RegistrableDomain::forHost($host) ?? preg_replace('/^www\./i', '', $host));
            $name = self::clean(PublishedContactPage::legalName($quote, true, $siteNames, $unclear, storedQuote: true,
                sourceHostLabel: explode('.', $site)[0]));
            if ($unclear) {
                unset($origin['legalName']);
                $origin['operatorNameUnclear'] = true;
            } elseif ($name !== '') {
                $origin['legalName'] = $name;
            }
        }
        if ($guardOperatorNames && isset($origin['legalName']) && SalutationName::distinctiveLegalName($origin['legalName']) === null) {
            unset($origin['legalName']);
            $origin['operatorNameUnclear'] = true;
        }
        $operatorDeclarations = is_string($quote) && $operatorPage
            ? PublishedContactPage::operatorDeclarations($quote) : [];
        if ($origin['operator'] === '' && !$selectedPublicationOnly) {
            // Another lookup for the same case may have named the operator, e.g. the web research when the route came from a page read.
            foreach ($db->fetchFirstColumn("SELECT result FROM contact_discovery WHERE finding_id=? AND provider='ai_web' ORDER BY fetched_at DESC", [$findingId]) as $other) {
                $named = json_decode((string) $other, true)['metadata']['operators'][0]['name'] ?? null;
                if (is_string($named) && ($named = self::clean($named)) !== '') { $origin['operator'] = $named; break; }
            }
        }
        if ($origin['operator'] === '' && $origin['type'] === 'imprint') {
            // Read the imprint again when possible: an operator stored by an older lookup may predate the current extraction rules.
            $named = $readPage !== null && ($result['source'] ?? null) === $origin['url'] ? ($readPage($origin['url'])['operator'] ?? null)
                : ($result['metadata']['operator'] ?? null);
            $origin['operator'] = self::clean($named ?? '');
        }
        if (!$carrier && $readPage !== null && $origin['url'] !== null && in_array($origin['type'], ['imprint', 'contact_page'], true)) {
            // A mailbox on another domain: the source page usually names the company it belongs to.
            $mailHost = str_contains((string) $route['destination'], '@') ? strtolower(substr(strrchr((string) $route['destination'], '@'), 1)) : '';
            $siteHost = (string) ContactSourceEvidence::host($origin['url']);
            $site = static fn (string $name): string => \App\Value\RegistrableDomain::forHost($name) ?? $name;
            if ($mailHost !== '' && $site($mailHost) !== $site($siteHost)) {
                $page = $readPage($origin['url']);
                $home = $readPage('https://'.$siteHost.'/');
                // Names are read block by block (paragraph, heading, list item), so a following heading is never part of them.
                $blocks = [...($page['blocks'] ?? []), ...($home['blocks'] ?? [])];
                foreach ($blocks as $block) {
                    if (($found = EmailWritingBlocks::brand($block, $mailHost)) !== null) { $origin['mailboxOrg'] = self::clean($found); break; }
                }
                $origin['mailboxOrg'] ??= '';
                if ($origin['mailboxOrg'] !== '') {
                    [$role, $name] = [null, null];
                    foreach ($blocks as $block) {
                        [$role, $name] = self::providerRole($block, $origin['mailboxOrg']);
                        if ($role !== null) { $origin['mailboxEvidence'] = mb_substr($block, 0, 300); break; }
                    }
                    if ($role === null) [$role, $name] = self::providerRole('', $origin['mailboxOrg'], [$page['title'] ?? null, $home['title'] ?? null, $home['copyrightHolder'] ?? null]);
                    if ($role !== null) $origin['mailboxRole'] = $role;
                    if ($name !== null) $origin['mailboxOrgName'] = self::clean($name);
                }
            }
        }
        if ($readPage !== null && $origin['type'] === 'security_txt' && str_contains((string) $route['destination'], '@')) {
            // A security.txt naming a group mailbox: the site itself must show that it belongs to that group ("onderdeel van Wolkenbrug").
            $mailHost = strtolower(substr(strrchr((string) $route['destination'], '@'), 1));
            $siteHost = is_string($route['source']) ? (string) ContactSourceEvidence::host($route['source']) : '';
            $site = static fn (string $name): string => \App\Value\RegistrableDomain::forHost($name) ?? $name;
            if ($siteHost !== '' && $site($mailHost) !== $site($siteHost)) {
                $home = $readPage('https://'.$siteHost.'/');
                $label = ucfirst(explode('.', $site($mailHost))[0]);
                foreach ([...($home['blocks'] ?? []), (string) ($home['copyrightHolder'] ?? '')] as $block) {
                    if (!is_string($block) || $block === '' || ($found = EmailWritingBlocks::brand($block, $mailHost)) === null) continue;
                    [$role] = self::providerRole($block, $found);
                    if ($role === 'parent' || ($role === 'provider' && preg_match('/(?:©|copyright)/iu', $block))) {
                        $origin['mailboxOrg'] = self::clean($found) ?: $label;
                        $origin['mailboxRole'] = 'parent';
                        $origin['mailboxEvidence'] = mb_substr($block, 0, 300);
                        break;
                    }
                }
            }
        }
        if ($readPage !== null && ($origin['url'] ?? null) !== null && in_array($origin['type'], ['imprint', 'contact_page', 'privacy', 'operator_page'], true)) {
            // The operator's seat decides which security.txt guide fits (BSI for Germany, Austria and Switzerland).
            $seatPage = $readPage($origin['url']);
            $seat = self::seat(is_array($seatPage) ? (string) ($seatPage['text'] ?? implode("\n", $seatPage['blocks'] ?? [])) : '');
            if ($seat !== null) $origin['seat'] = $seat;
            if ($origin['type'] === 'imprint') {
                $providerBlock = $seatPage['imprintProvider'][1] ?? '';
                $unclear = $seatPage['salutationOperatorUnclear'] ?? false;
                $name = $guardOperatorNames
                    ? self::clean(array_key_exists('salutationOperator', $seatPage ?? []) ? $seatPage['salutationOperator']
                        : PublishedContactPage::legalName($providerBlock, true, unclear: $unclear))
                    : self::clean($seatPage['operator'] ?? PublishedContactPage::legalName($providerBlock));
                if ($guardOperatorNames && $name !== '') $name = SalutationName::distinctiveLegalName($name, $unclear) ?? '';
                if ($guardOperatorNames && $name === '' && SalutationName::hasIncompleteCompanyForm($seatPage['text'] ?? $providerBlock)) {
                    if (isset($origin['legalName']) && !preg_match('/'.SalutationName::GMBH_KG_SUFFIX.'$/iuD', $origin['legalName'])) {
                        unset($origin['legalName']);
                    }
                    $origin['operatorNameUnclear'] = !isset($origin['legalName']);
                }
                if ($name !== '') {
                    $origin['legalName'] = $name;
                    unset($origin['operatorNameUnclear']);
                } elseif ($guardOperatorNames && $unclear && !isset($origin['legalName'])) {
                    $origin['operatorNameUnclear'] = true;
                }
                if (!$guardOperatorNames) $operatorDeclarations = [...$operatorDeclarations, ...array_column($seatPage['operatorBlocks'] ?? [], 'name')];
                if ($providerBlock !== '') {
                    $origin['imprintName'] = self::clean($providerBlock);
                    $operatorDeclarations = [...$operatorDeclarations, ...PublishedContactPage::operatorDeclarations($providerBlock)];
                }
            }
        }
        if ($origin['operator'] === '' && $readPage !== null) {
            // The site's own name from its home page, for the salutation when no lookup named the operator.
            $site = is_string($route['source']) ? ContactSourceEvidence::host($route['source']) : null;
            if ($site !== null) {
                $home = $readPage('https://'.$site.'/');
                $origin['brand'] = self::clean(PublishedContactPage::siteName($home) ?? '');
                // Preserve the explicit site name as it appears in the metadata.
                if (($name = self::clean($home['siteName'] ?? null)) !== '') $origin['siteName'] = $name;
                if (!$carrier) {
                    $origin['person'] = self::clean(PublishedContactPage::person($home, $site) ?? '');
                    if ($origin['person'] !== '' && $origin['person'] !== self::clean($home['copyrightHolder'] ?? null)) {
                        $origin['personFromTitle'] = true;
                    }
                    // A name read only from the home page is a guess, not evidence of a private operator.
                    if ($origin['person'] !== '') $origin['personFromHome'] = true;
                }
            }
        }
        if ($guardOperatorNames && ($origin['mailboxRelationship'] ?? null) === 'operator' && isset($origin['legalName'], $origin['mailboxOrgName'])) {
            $prefix = preg_replace('/'.SalutationName::GMBH_KG_SUFFIX.'$/iuD', '', $origin['legalName']);
            if ($prefix !== $origin['legalName'] && mb_strtolower($prefix) === mb_strtolower($origin['mailboxOrgName'])) {
                $origin['mailboxOrgName'] = $origin['legalName'];
            }
        }
        if ($operatorDeclarations) $origin['operatorDeclarations'] = $operatorDeclarations;
        return $origin;
    }

    /**
     * Whether the site presents the mailbox company as its provider ("een product van X", "a product of X", "operated by X",
     * "betrieben von X", a copyright or title naming X) or as a credited agency. Returns [role|null, full name|null].
     */
    public static function providerRole(string $text, string $org, array $labels = []): array
    {
        $quoted = preg_quote($org, '/');
        if (preg_match('/(?:design|webdesign|realisatie|realisation|ontwikkeling|development|hosting|powered|umsetzung|gestaltung)\s*(?:by|door|von|:)?\s*'.$quoted.'/iu', $text)) {
            return ['agency', null];
        }
        if (preg_match('/(?:een\s+product\s+van|a\s+product\s+of|product\s+of|operated\s+by|run\s+by|provided\s+by|betrieben\s+von|ein\s+Produkt\s+(?:der|von)|een\s+dienst\s+van)\s+('.$quoted.'(?:\s+[\p{L}&.-]+){0,2})/iu', $text, $match)) {
            return ['provider', self::companyName($match[1])];
        }
        // Group membership: the site belongs to the company ("onderdeel van X", "part of X", "Teil der X", "ein Unternehmen der X").
        if (preg_match('/(?:onderdeel\s+van|maakt\s+deel\s+uit\s+van|part\s+of|a\s+member\s+of|Teil\s+(?:der|des|von)|ein\s+Unternehmen\s+(?:der|von)|Overzicht\s+websites)\s+('.$quoted.'(?:\s+[\p{L}&.-]+){0,2})/iu', $text, $match)) {
            return ['parent', self::companyName($match[1])];
        }
        // A copyright line or company registration data for the company on the site's own page.
        if (preg_match('/(?:©|\(c\)|copyright)\s*(?:\d{4}(?:\s*[-–]\s*\d{4})?\s*)?'.$quoted.'/iu', $text)
            || ($text !== '' && preg_match('/'.$quoted.'/iu', $text) && preg_match('/\b(?:KvK|Kamer\s+van\s+Koophandel|Handelsregister|HRB|USt-?Id|BTW|VAT|Org\.?\s?nr|CVR)\b/iu', $text))) {
            return ['provider', null];
        }
        foreach (array_filter($labels, 'is_string') as $label) {
            if (preg_match('/(?:^|[\s|–—-])'.$quoted.'(?![\p{L}])/iu', ' '.trim($label))) return ['provider', null];
        }
        return [null, null];
    }

    /** Keep the company name, not the sentence after it ("… uit Wolkendam", "… in Musterstadt", a following menu item). */
    private static function companyName(string $raw): string
    {
        $words = explode(' ', preg_replace('/\s+/u', ' ', trim($raw)));
        $name = [];
        foreach ($words as $i => $word) {
            if ($i > 0 && preg_match('/^(?:uit|in|te|aus|from|for|voor|für|und|and|en|the|de|het|die|der|is|ist|bv|b\.v\.)$/iu', rtrim($word, '.'))
                && !preg_match('/^(?:b\.?v\.?|gmbh|ag|ab|ltd)$/iu', $word)) break;
            // A capitalised word after a lowercase one starts the next menu item or sentence ("webapplicaties Klantervaringen").
            if ($i > 1 && preg_match('/^\p{Ll}/u', $words[$i - 1]) && preg_match('/^\p{Lu}/u', $word)
                && !preg_match('/^(?:B\.?V\.?|GmbH|AG|AB|Ltd)$/u', $word)) break;
            $name[] = rtrim($word, '.,');
        }
        return implode(' ', $name);
    }

    /**
     * The country of the operator's seat as the imprint states it: a VAT number (DE…, ATU…, CHE-…), a postal prefix (D-, A-, CH-)
     * or the country's name. Null when the page names none or several.
     */
    public static function seat(string $text, bool $includeOtherCountries = false): ?string
    {
        // An address right after a legal form ("Mondarchiv Medien GmbH Musterbogenstrasse 7 9999 Wolkendorf Switzerland") outranks
        // country names elsewhere on the page, such as a country switcher.
        $countries = ['Deutschland'=>'DE','Germany'=>'DE','Österreich'=>'AT','Austria'=>'AT','Schweiz'=>'CH','Switzerland'=>'CH','Suisse'=>'CH','Svizzera'=>'CH'];
        $otherCountries = ['Nederland'=>'NL','Netherlands'=>'NL','België'=>'BE','Belgique'=>'BE','Belgium'=>'BE','Sverige'=>'SE',
            'Sweden'=>'SE','Danmark'=>'DK','Denmark'=>'DK','Norge'=>'NO','Norway'=>'NO','France'=>'FR','Italia'=>'IT','España'=>'ES',
            'Suomi'=>'FI','Česko'=>'CZ','Česká republika'=>'CZ','Czech Republic'=>'CZ','Czechia'=>'CZ','Tschechien'=>'CZ'];
        if ($includeOtherCountries) $countries += $otherCountries;
        if (preg_match('/\b(?:GmbH|AG|UG|KG|e\.\s?V\.|SA|Sàrl|S\.A\.)\b[^@]{0,120}?\b\d{4,5}\s+\p{Lu}[\p{L}.()-]*(?:\s+\p{Lu}[\p{L}.()-]*)?\s+('.implode('|', array_keys($countries)).')\b/u', $text, $address)) {
            return $countries[$address[1]];
        }
        $found = [];
        if (preg_match('/\b(?:DE\s?\d{9}|Deutschland|Germany|D-\d{5}\b)/u', $text)) $found['DE'] = true;
        if (preg_match('/\b(?:ATU\s?\d{8}|Österreich|Austria|A-\d{4}\b)/u', $text)) $found['AT'] = true;
        if (preg_match('/\b(?:CHE[-\s]?\d{3}\.\d{3}\.\d{3}|Schweiz|Switzerland|Suisse|Svizzera|CH-\d{4}\b)/u', $text)) $found['CH'] = true;
        foreach ($otherCountries as $name=>$code) {
            if (preg_match('/\b'.preg_quote($name, '/').'\b/u', $text)) $found[$includeOtherCountries ? $code : 'other'] = true;
        }
        return count($found) === 1 && !isset($found['other']) ? array_key_first($found) : null;
    }

    /**
     * The name that opens a contact block with registration data: "Maanvink Remblokken Nederland Voorbeeldstraat 11-13 … KVKnr: …".
     * Capitalised words up to the street; null without a registration number in the same block.
     */
    public static function registeredName(string $quote): ?string
    {
        if (!preg_match('/\b(?:KvK|KVK|Kamer\s+van\s+Koophandel|Handelsregister|HRB|Org\.?\s?nr|CVR|BTW|USt-?Id)/u', $quote)) return null;
        if (!preg_match('/^((?:\p{Lu}[\p{L}&.\'’-]*\s){1,4}?)(?=\p{Lu}[\p{L}-]*(?:straat|weg|laan|plein|gracht|kade|dijk|singel|straße|strasse|str\.|gasse|platz|allee|vägen|gatan|vej|gade)\b)/u', trim($quote), $match)) return null;
        $name = trim($match[1]);
        return mb_strlen($name) >= 4 && str_contains($name, ' ') ? $name : null;
    }

    /** @param array $evidence one contact entry of a discovery result (ai_web or hunter evidence) */
    public static function from(?string $source, string $provider = '', array $evidence = []): array
    {
        $web = is_array($evidence['ai_web'] ?? null) ? $evidence['ai_web'] : [];
        $url = $web['source'] ?? $source;
        $url = ContactSourceEvidence::host($url) !== null ? strtok((string) $url, '?#') : null;
        // Hunter only reports crawled pages; they did not pass the local page check.
        if ($provider === 'hunter') $url = null;
        return ['url' => $url, 'type' => $url === null ? null : self::type($url), 'provider' => $provider,
            'role' => self::clean($web['role'] ?? ''), 'operator' => self::clean($web['operator'] ?? '')];
    }

    public static function type(string $url): ?string
    {
        if (EmailWritingBlocks::isSecurityTxt($url)) return 'security_txt';
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));
        if (preg_match('~(?:datenschutz|privacy|privacidad|privacybeleid|personvern|integritet)~', $path)) return 'privacy';
        return PublishedContactPage::sourceType($url);
    }

    private static function clean(mixed $value): string
    {
        if (!is_string($value)) return '';
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        return mb_strlen($value) <= 120 && !preg_match('/[\x00-\x1f\x7f"„“<>]/u', $value) ? $value : '';
    }
}
