<?php

declare(strict_types=1);

namespace App\Service;

use App\Service\EmailLint\EmailDraftCorrections;
use App\Value\RegistrableDomain;

final class EmailWritingBlocks
{
    public const WRITER_INSTRUCTION = ' The writing_style.block_slots are reserved for fixed paragraphs that the application inserts locally. Do not output these placeholders or try to write their text.'
        .' The salutation, the statement of the finding, the request to forward the report, the explanation, impact and remediation, the request for acknowledgement and the signature are inserted locally.'
        .' Keep the required JSON fields nonempty.';
    /** Set in the case values when the affected site already publishes a security.txt. */
    public const OMIT_SECURITY_TXT = '{!omit:securitytxt}';
    /** Set when the operator's seat is in Germany, Austria or Switzerland: the security.txt guide is the BSI's in every language. */
    public const DACH = '{!dach}';
    public const NON_DACH = '{!non-dach}';
    public const INTERNATIONAL_SECURITY_TXT = 'https://securitytxt.org/';
    public const BSI_ORIGIN = 'https://www.bsi.bund.de/';
    public const SECURITY_TXT_RECOMMENDATION_PATTERN = '/\bsecurity\.txt\b[^\n]*(?:empfehl|publish|recommend|creat|Einrichtung)'
        .'|(?:empfehl|recommend|creat|Einrichtung|publish)[^\n]*\bsecurity\.txt\b/iu';
    public const SECURITY_TXT_GUIDE_LEAD_PATTERN = 'Weitere Informationen finden Sie hier:|More information is available here:';
    public const DEFAULT_ENGLISH_CLOSING = 'Please confirm receipt of this report. I can provide more details or help verify a fix.';
    private const NATIONAL_SECURITY_HOST = '(?:bsi\.bund\.de|allianz-fuer-cybersicherheit\.de)';
    public const SOLE_TRADER_SUFFIX = '(?:e\.\s?(?:U|K|Kfm|Kfr)\.|Einzelunternehmen|Einzelkaufmann|Einzelkauffrau)';
    public const POSITIONS = ['start', 'opening', 'closing'];
    public const OPERATOR_FORWARDING_SLOT = 'operator_forwarding';
    public const TECHNICAL_SLOTS = [
        'xss_cause'=>'after the XSS evidence',
        'xss_cause_path'=>'after the XSS evidence for a path-segment finding',
        'xss_remediation'=>'after the XSS cause',
        'xss_owasp_intro'=>'before the OWASP reference URL',
        'xss_impact'=>'after the XSS definition and before the evidence',
        self::OPERATOR_FORWARDING_SLOT=>'in the opening for the website operator',
    ];
    /** Set in the case values when the mailbox belongs to someone other than the affected site. */
    public const THIRD_PARTY = '{!thirdparty}';
    /** Set when the site belongs to a single private person; blocks named *_person replace their namesake. */
    public const PERSON = '{!person}';
    public const RECIPIENT_POLISH = 'recipientPolish';
    /** Stored on new writer jobs so existing revisions retain their original rendering. */
    public const TEMPLATE_V2 = 'emailTemplateV2';
    /** Enables the junk-name guard when calculating salutations for new writer jobs. */
    public const TEMPLATE_V3 = 'emailTemplateV3';
    /** Enables plural wording and recipient-domain contact reasons for same-host cases with multiple locations. */
    public const TEMPLATE_V4 = 'emailTemplateV4';
    /** V4 jobs with this revision use the revised multi-finding blocks. */
    public const TEMPLATE_V4_REVISION = 2;
    /** Fall back to the affected host when a salutation would name a mail provider. */
    public const TEMPLATE_V4_SITE_SALUTATION = 3;
    /** New multi-site drafts use the bundle mailbox and a locally assembled introduction. */
    public const TEMPLATE_V4_BUNDLE = 4;
    /** Bundle drafts with complete security.txt advice, per-finding rows and optional part numbering. */
    public const TEMPLATE_V4_BUNDLE_FOLLOWUP = 5;
    /** Single-site drafts preserve the security.txt recommendation when localizing guide links. */
    public const TEMPLATE_V4_SECURITY_ADVICE = 6;
    /** Recorded on new single-site writer jobs so stored revision 6 jobs retain their salutations. */
    public const SINGLE_SITE_SALUTATION_GUARDS = 'singleSiteSalutationGuards';
    /** New jobs use the current copy independently of their layout revision. */
    public const TEMPLATE_COPY_V2 = 'emailTemplateCopyV2';
    private const CONTACT_REASON_SLOT = '\{(?:kontaktgrund|contact_reason)\}';
    private const FORWARDING_LEAD = '(?:bitte leiten Sie|please forward|could you forward|please pass this report|bitte geben Sie .{0,40} weiter)\b';
    private const PREVIOUS_ENGLISH_OPERATOR_FORWARDING_HASH = 'd880467613d52014bc900a9e96ec400c5e65d97aaf497f53eb6f57bd2fa5fc40';

    public static function slots(array $blocks): array
    {
        return array_map(static fn (array $block): array => [
            'slot' => '[[block:'.$block['name'].']]',
            'position' => match ($block['position']) {
                'start' => 'before opening',
                'opening' => 'after opening, before technical text',
                default => 'after closing',
            },
        ], $blocks);
    }

    /**
     * @param array{language?:string, components?:list<array{label:string,certainty:string}>, recipient?:string, source?:string, origin?:array, pageTitle?:string, legalName?:?string} $case
     *   origin is a {@see ContactOrigin}; a bare source URL is accepted for older callers.
     */
    public static function values(string $operator, string $host, string $finding, array $case = []): array
    {
        $de = ($case['language'] ?? 'de') === 'de';
        $polish = !empty($case[self::RECIPIENT_POLISH]);
        $guardOperators = self::usesSingleSiteSalutationGuards($case);
        $origin = $case['origin'] ?? (is_string($case['source'] ?? null) ? ContactOrigin::from($case['source']) : null);
        $mailbox = self::foreignMailbox($case['recipient'] ?? null, $host);
        $multiFindingV4 = !empty($case[self::TEMPLATE_V4]) && !empty($case['multiFinding']);
        $reasonMailbox = $multiFindingV4 ? self::hasForeignRecipient($case['recipient'] ?? null, $case['bundleSites'] ?? [$host]) : $mailbox;
        $foreign = self::thirdParty($case['recipient'] ?? null, $host, $origin);
        // The page names another company as the mailbox owner. When the site shows it as its provider ("een product van",
        // "operated by", the copyright or title) that company is the operator; an agency, hoster or data protection officer is a third party.
        $mailboxOrg = (string) ($origin['mailboxOrg'] ?? '');
        $provider = $mailboxOrg !== '' && in_array($origin['mailboxRole'] ?? '', ['provider', 'parent', 'owner'], true);
        if (isset($case['relation'])) $foreign = $case['relation'] === 'third_party';
        if ($provider || isset($origin['mailboxRelationship'])) $foreign = false;
        if (in_array($origin['mailboxRole'] ?? '', ['agency', 'third_party'], true)
            || ($mailbox && $mailboxOrg !== '' && !$provider && !isset($origin['mailboxRelationship'])
                && strcasecmp($mailboxOrg, (string) ($origin['operator'] ?? '')) !== 0)) $foreign = true;
        if (!empty($case['bundleExternal'])) $foreign = true;
        $statement = isset($case['bundleSites']) ? EmailPreparationService::bundleOpening($case['bundleSites'], $foreign, $de, $case['memberCount'] ?? null, $polish)
            : self::statement($case['components'] ?? [], $host, $de, $foreign);
        // Keep the supplied identity before resolving the operator used in the contact reason and other blocks.
        $suppliedName = $case['legalName'] ?? $operator;
        $fallback = preg_replace('/^www\./i', '', $host);
        // A title or site name is no proof of a legal name ("Laswinkel M. Voorbeeld BV"), and one that runs the host's
        // hyphenated words together ("Molnteknik" for moln-teknik.example) contradicts its spelling: the host stands in.
        $spellsHost = static function (?string $name) use ($fallback): ?string {
            if ($name === null) return null;
            if (str_contains($name, ',')) {
                // A title listing services ("Tagespflege, Kurzzeit, MPZ-XYZ") names the site in the part that spells the host.
                $label = explode('.', (string) $fallback)[0];
                $parts = array_filter(array_map('trim', explode(',', $name)), static fn (string $part): bool =>
                    mb_strtolower(preg_replace('/[^\p{L}\p{N}-]/u', '', $part)) === $label);
                return $parts ? reset($parts) : null;
            }
            if (SalutationName::hasLegalForm($name)
                || preg_match('/\b(?:B\.?V\.?|N\.V\.|GmbH|AG|AB|ApS|AS|Oy|Ltd|e\.\s?K\.|UG)\b/u', $name)) return null;
            $label = explode('.', (string) $fallback)[0];
            if (str_contains($label, '-') && !preg_match('/[\s-]/u', trim($name))
                && mb_strtolower(preg_replace('/[^\p{L}\p{N}]/u', '', $name)) === str_replace('-', '', $label)) return null;
            return $name;
        };
        $title = (string) ($case['pageTitle'] ?? '');
        $titleName = $spellsHost(self::greetingName(self::brand($title, $host)));
        $publishedName = self::greetingName($origin['operator'] ?? null, $guardOperators);
        $siteName = $publishedName ?? $titleName ?? $spellsHost(self::greetingName($origin['brand'] ?? null));
        // Retain the source of the selected name before greetingName strips copyright symbols.
        $operatorCandidate = $operator;
        $operator = self::greetingName($operator, $guardOperators);
        if (isset($origin['mailboxRelationship'])) {
            $operator = $operatorCandidate = $origin['mailboxOrgName'];
        } elseif ($operator === null || $operator === $host || $operator === $fallback) {
            if ($provider) {
                $operatorCandidate = $origin['mailboxOrgName'] ?? $mailboxOrg;
                $operator = self::greetingName($operatorCandidate, $guardOperators) ?? $fallback;
            } elseif ($siteName !== null && !($foreign && $siteName === ($origin['brand'] ?? null))) {
                $operatorCandidate = $publishedName !== null ? $origin['operator'] : ($titleName ?? $origin['brand']);
                $operator = $siteName;
            } else {
                $operator = $operatorCandidate = $fallback;
            }
        }
        $display = new SalutationName($host, $origin['url'] ?? null, $case['pagePath'] ?? '', $de, $polish,
            guardJunkNames: !empty($case[self::TEMPLATE_V3]),
            preferSiteForFreemail: in_array($case[self::TEMPLATE_V4] ?? null,
                [self::TEMPLATE_V4_SITE_SALUTATION, self::TEMPLATE_V4_SECURITY_ADVICE], true)
                || self::isBundleTemplateVersion($case[self::TEMPLATE_V4] ?? null), guardOperatorNames: $guardOperators);
        $junkOperator = $display->rejectsJunkName($operatorCandidate) || $display->rejectsJunkName($operator);
        $reasonOrigin = $origin;
        if ($guardOperators) {
            $legalName = $origin['legalName'] ?? null;
            if ((SalutationName::hasIncompleteCompanyForm($operatorCandidate) || SalutationName::hasIncompleteCompanyForm($suppliedName)
                    || SalutationName::hasIncompleteCompanyForm($origin['operator'] ?? '') || SalutationName::hasIncompleteCompanyForm($legalName ?? ''))
                && !preg_match('/'.SalutationName::GMBH_KG_SUFFIX.'$/iuD', $legalName ?? '')) {
                $origin['operatorNameUnclear'] = true;
            }
            $junkOperator = $junkOperator || $display->rejectsJunkName($suppliedName)
                || $display->rejectsJunkName($origin['operator'] ?? null) || $display->rejectsJunkName($origin['legalName'] ?? null);
            if (!$foreign && !isset($origin['mailboxRelationship']) && empty($origin['operatorNameUnclear'])
                && $display->name($legalName, [], hasOperatorEvidence: true) !== null) {
                $operator = $legalName;
                $reasonOrigin['operator'] = $legalName;
            } elseif ($junkOperator || !empty($origin['operatorNameUnclear'])) {
                $operator = $fallback;
                $reasonOrigin['operator'] = '';
            }
        }
        // An address on another domain still gets its source named, even when the site's own imprint lists it.
        $originUrl = $origin['url'] ?? '';
        $mailHost = self::mailboxHost($case['recipient'] ?? null);
        $caseSite = $polish ? RegistrableDomain::forHost($host) : null;
        $nameHost = $polish && ($caseSite === null || ($mailHost !== '' && RegistrableDomain::forHost($mailHost) !== $caseSite));
        $nameSecurityTxt = $polish && self::isSecurityTxt($originUrl)
            && ($nameHost || !self::sameSourceSite($originUrl, $host, requireRegistrable: true));
        $reason = $reasonMailbox || (!$multiFindingV4 && $nameSecurityTxt)
            ? self::contactReason($reasonOrigin, $host, $de, !$foreign, $operator, $siteName, $polish, $nameHost) : '';
        // An abuse mailbox on the site's own contact page is meant for other reports: say why it is used.
        if ((!$multiFindingV4 || $reasonMailbox) && $reason === '' && preg_match('/^abuse@/i', (string) ($case['recipient'] ?? ''))
            && in_array($origin['type'] ?? null, ['contact_page', 'imprint'], true)) {
            $where = $polish ? self::reasonPage($origin['type'], $originUrl, $host, $de, $nameHost) : ($de ? 'Ihre Kontaktseite' : 'Your contact page');
            $reason = $where.($de ? ' nennt diese Adresse für Abuse-Meldungen.' : ' lists this address for abuse reports.');
        }
        if ((!$multiFindingV4 || $reasonMailbox) && !empty($case['routes'])) {
            $reasons = [];
            foreach ($case['routes'] as $route) {
                $source = $route['source'];
                $purpose = $route['purpose'];
                if ($source === null) continue;
                $type = ContactOrigin::type($source);
                $nameRouteSecurityTxt = $polish && $type === 'security_txt'
                    && ($nameHost || !self::sameSourceSite($source, $host, requireRegistrable: true));
                if ($purpose === '' && !$foreign && !$reasonMailbox && !$nameRouteSecurityTxt && count($case['routes']) === 1) continue;
                $nameRouteHost = count($case['bundleSites'] ?? []) > 1 || $nameHost;
                $redirectedFrom = $source === $originUrl ? ($origin['securityTxtRedirectedFrom'] ?? null) : null;
                $where = $polish ? self::reasonPage($type, $source, $host, $de, $nameRouteHost, $redirectedFrom)
                    : ucfirst(self::page($type, $source, $de)[0]).($de ? ' unter ' : ' at ').$source;
                $publishedPurpose = match ($purpose) {
                    'security' => $de ? 'für Sicherheitsmeldungen' : 'for security reports',
                    'abuse' => $de ? 'für Abuse-Meldungen' : 'for abuse reports',
                    '' => $de ? 'als Kontakt für die Website' : 'as a contact for the website',
                    default => $de ? 'mit der Zuständigkeit „'.$purpose.'“' : 'with the published role “'.$purpose.'”',
                };
                if (($route['mailboxRole'] ?? '') === 'parent' || isset($route['mailboxRelationship'])) {
                    $publishedPurpose .= $de ? ' des Trägers der Website' : ' of the organisation responsible for the website';
                }
                $reasons[$source] = $where.($de ? ' nennt diese Adresse ' : ' lists this address ').$publishedPurpose.'.';
            }
            if ($reasons && (count($case['routes']) > 1 || $reason === '')) $reason = implode(' ', $reasons);
        }
        $person = $foreign || ($polish && !empty($origin['personFromTitle'])) || !empty($origin['personFromHome'])
            ? null : self::greetingName($origin['person'] ?? null);
        if ($guardOperators && $display->rejectsJunkName($origin['person'] ?? null)) $person = null;
        $junkPerson = $person !== null && ($display->rejectsJunkName($origin['person']) || $display->rejectsJunkName($person));
        $personDisplay = $person === null || !$polish ? $person : $display->person($person);
        $titleLabel = $titleName !== null && ($origin['type'] ?? null) !== 'imprint' && !SalutationName::needsOperatorEvidence($titleName)
            && $titleName === PublishedContactPage::siteName(['title'=>$title])
            ? $titleName : null;
        $salutation = match (true) {
            $junkPerson => $display->hostTeam(),
            $personDisplay !== null => $de ? "Guten Tag $personDisplay," : "Dear $personDisplay,",
            $person !== null => $display->hostTeam(),
            default => self::salutation($foreign, $origin, $operator, $suppliedName, $host, $de, $display, $case, $titleLabel, $junkOperator),
        };
        $values = [];
        foreach (['betreiber' => $operator, 'operator' => $operator, 'domain' => $host, 'fund' => $finding, 'finding' => $finding,
            'meldung' => $statement, 'statement' => $statement, 'kontaktgrund' => $reason, 'contact_reason' => $reason,
            'anrede' => $salutation, 'salutation' => $salutation] as $key => $value) {
            $values['{'.$key.'}'] = $values['{'.ucfirst($key).'}'] = $value;
        }
        if (array_filter($case['routes'] ?? [], static fn (array $route): bool => !empty($route['publishedSecurityTxt']))) {
            $values[self::OMIT_SECURITY_TXT] = '1';
        }
        if ($foreign) $values[self::THIRD_PARTY] = '1';
        $seat = $origin['seat'] ?? null;
        if (in_array($seat, ['DE', 'AT', 'CH'], true)) $values[self::DACH] = '1';
        elseif ($seat !== null && isset($case['routes'])) $values[self::NON_DACH] = '1';
        if ($person !== null && !$junkPerson) $values[self::PERSON] = '1';
        return $values;
    }

    private static function greetingName(?string $name, bool $guardOperators = false): ?string
    {
        if ($name === null) return null;
        $name = preg_replace('/[®™©]/u', '', $name);
        $name = preg_replace('/^[\s–—·|:-]+|[\s–—·|!?-]+$/u', '', $name ?? '');
        $display = self::teamDisplayName($name ?? '');
        $nameWithoutCompoundForm = $guardOperators ? preg_replace('/(?<=GmbH)'.SalutationName::GMBH_KG_SUFFIX.'$/iuD', '', $display) : $display;
        if ($display === '' || preg_match('/[&+|]|\s[–—·]\s/u', $nameWithoutCompoundForm)
            || preg_match('/^(?:home(?:\s?page|pagina)?|startseite|accueil|startpagina|welkom|kontakt|contact)$/iuD', $display)
            || preg_match('/^(?:[\p{Ll}\p{N}]+[-_])*\p{Ll}[\p{Ll}\p{N}_-]*$/uD', $display)) return null;
        return $name;
    }

    private static function teamDisplayName(string $operator): string
    {
        return preg_replace('/\s+'.self::SOLE_TRADER_SUFFIX.'$/iuD', '', $operator) ?? $operator;
    }

    /**
     * Removes what is not part of a legal name before it reaches a guarded greeting: leading headings
     * ("und Herausgeber …") and a site brand written directly before the operator ("Brand Gebrüder Muster GmbH").
     */
    private static function guardedLegalName(?string $name, array $brands, string $host): ?string
    {
        if ($name === null) return null;
        $name = PublishedContactPage::withoutLeadingLabels($name);
        foreach ($brands as $brand) {
            $brand = trim($brand);
            if (mb_strlen($brand) < 3 || mb_strtolower(mb_substr($name, 0, mb_strlen($brand) + 1)) !== mb_strtolower($brand.' ')) continue;
            $rest = trim(mb_substr($name, mb_strlen($brand)));
            // "Müller und Söhne GmbH" continues the name; only a new capitalised name after the brand is the operator.
            if (!preg_match('/\A\p{Lu}/u', $rest) || preg_match('/\A(?:und|and|&|\+|of|der|des|von|van|zu)\b/iu', $rest)) continue;
            // The operator keeps a name of its own ("Gebrüder Muster GmbH"); "Wolken Touristik GmbH" under the brand "Wolken" is one name.
            $restStem = preg_split('/\h+/u', trim(preg_replace('/\h+\S+\z/u', '', $rest) ?? '')) ?: [];
            // "Red Bull Media House GmbH" under the brand "Red Bull" is one name: only a family firm after the brand is a separate operator.
            if (count($restStem) < 2 || !preg_match('/\A(?:Gebrüder|Gebr\.|Geschwister|Familie)\h/u', $rest)) continue;
            if (SalutationName::hasLegalForm($rest, true) && SalutationName::distinctiveLegalName($rest) !== null) return $rest;
        }
        // A family firm ("Gebrüder …") after words of the site's own host name is the operator behind that brand.
        if (preg_match('/\A(.+?)\h+((?:Gebrüder|Gebr\.|Geschwister|Familie)\h.+)\z/u', $name, $parts)
            && SalutationName::hasLegalForm($parts[2], true)) {
            $label = explode('.', preg_replace('/\Awww\./i', '', strtolower($host)))[0];
            foreach (preg_split('/[-_]/', $label) ?: [] as $token) {
                if (mb_strlen($token) >= 3 && preg_match('/(?<![\p{L}\p{N}])'.preg_quote($token, '/').'(?![\p{L}\p{N}])/iu', $parts[1])) return $parts[2];
            }
        }
        return $name === '' ? null : $name;
    }

    /** Addresses the recipient by the role the contact research found, never with a bare greeting. */
    private static function salutation(bool $thirdParty, ?array $origin, string $operator, string $suppliedName, string $host, bool $de,
        SalutationName $display, array $case, ?string $titleName, bool $junkOperator): string
    {
        $polish = !empty($case[self::RECIPIENT_POLISH]);
        $guardOperators = self::usesSingleSiteSalutationGuards($case);
        $recipient = (string) ($case['recipient'] ?? '');
        $mailboxNamed = isset($origin['mailboxRelationship']) || !empty($origin['mailboxEvidence']);
        $mailboxName = $mailboxNamed ? ($origin['mailboxOrgName'] ?? $origin['mailboxOrg'] ?? null) : null;
        $mailboxOperator = $mailboxName !== null && (isset($origin['mailboxRelationship']) || SalutationName::hasLegalForm($mailboxName, $guardOperators)
            || SalutationName::existingTeamGreeting($mailboxName, $de) !== null) ? $mailboxName : null;
        $mailboxDeclarations = PublishedContactPage::operatorDeclarations($origin['mailboxEvidence'] ?? '');
        $operator = self::teamDisplayName($operator);
        if (($origin['type'] ?? null) === 'security_txt' && ($origin['mailboxRole'] ?? null) === 'parent' && ($group = (string) ($origin['mailboxOrg'] ?? '')) !== '') {
            if ($display->rejectsJunkName($group)) return $display->hostTeam($recipient);
            if (($polish || SalutationName::needsOperatorEvidence($group))
                && ($group = $display->name($mailboxName, $mailboxDeclarations, $recipient, $mailboxOperator !== null)) === null) {
                return $display->hostTeam($recipient);
            }
            return SalutationName::existingTeamGreeting($group, $de)
                ?? ($de ? "Guten Tag an das Sicherheitsteam der $group-Gruppe," : "Dear $group security team,");
        }
        if (!$thirdParty) {
            $descriptiveName = SalutationName::needsOperatorEvidence($operator) ? $operator : null;
            $publishedOperator = $origin['operator'] ?? '';
            $legalName = $origin['legalName'] ?? null;
            $directoryName = $case['legalName'] ?? null;
            $publishedLegalName = SalutationName::hasLegalForm($publishedOperator, $guardOperators) ? $publishedOperator : null;
            $publishedTeam = SalutationName::existingTeamGreeting($publishedOperator, $de) !== null ? $publishedOperator : null;
            $guardedFallback = $guardOperators && ($junkOperator || $display->rejectsJunkName($origin['person'] ?? null)
                || !empty($origin['operatorNameUnclear']));
            if ($guardedFallback || $polish || $descriptiveName !== null || $directoryName !== null || $legalName !== null
                || self::greetingName($publishedOperator, $guardOperators) !== null || $publishedLegalName !== null || $publishedTeam !== null) {
                $carrier = in_array($origin['mailboxRole'] ?? '', ['provider', 'parent', 'owner'], true) ? $mailboxName : null;
                $publishedSiteName = isset($origin['siteName']) && self::sameSourceSite($origin['url'] ?? '', $host) ? $origin['siteName'] : null;
                $publishedBrand = $publishedSiteName !== null && !SalutationName::needsOperatorEvidence($publishedSiteName) ? $publishedSiteName : null;
                $declarations = [...($origin['operatorDeclarations'] ?? []), ...PublishedContactPage::operatorDeclarations($case['nameEvidence'] ?? '')];
                $candidates = [$carrier, $suppliedName, $legalName, $publishedOperator, $publishedSiteName, $junkOperator ? null : $descriptiveName, $titleName];
                if ($guardOperators) {
                    if (!empty($origin['operatorNameUnclear'])) return $display->hostTeam();
                    $brands = array_filter([$publishedSiteName, $origin['siteName'] ?? null, $case['pageTitle'] ?? null, $origin['brand'] ?? null], 'is_string');
                    $legalName = self::guardedLegalName($legalName, $brands, $host);
                    $publishedLegalName = self::guardedLegalName($publishedLegalName, $brands, $host);
                    $directoryName = self::guardedLegalName($directoryName, $brands, $host);
                    $carrier = self::guardedLegalName($carrier, $brands, $host);
                    $candidates = [$carrier, $suppliedName, $legalName, $publishedOperator, $publishedSiteName, $junkOperator ? null : $descriptiveName, $titleName];
                    $attested = [$carrier, $legalName, $publishedLegalName, $directoryName];
                    $candidates = $guardedFallback ? $attested : [...$attested, ...$candidates];
                }
                return $display->team($candidates,
                    $declarations, self::ofOperator(...),
                    operatorNames: [$mailboxOperator, $directoryName, $legalName, $publishedLegalName, $publishedTeam, $publishedBrand, $titleName,
                        $origin['imprintName'] ?? null]);
            }
            return $junkOperator ? $display->hostTeam() : self::legacyTeamGreeting($operator, $de);
        }
        $mailboxOrg = $polish ? null : self::greetingName($origin['mailboxOrg'] ?? null, $guardOperators);
        if (($polish && $mailboxName !== null) || ($mailboxOrg !== null && SalutationName::needsOperatorEvidence($mailboxOrg))) {
            return $display->team([$mailboxName], $mailboxDeclarations, self::ofOperator(...), $recipient, [$mailboxOperator]);
        }
        if ($mailboxOrg !== null) {
            return $display->rejectsJunkName($origin['mailboxOrg']) || $display->rejectsJunkName($mailboxOrg)
                ? $display->hostTeam($recipient) : self::legacyTeamGreeting(self::teamDisplayName($mailboxOrg), $de);
        }
        $type = $origin['type'] ?? null;
        $role = mb_strtolower((string)($origin['role'] ?? ''));
        if ($type === 'security_txt' || $type === 'disclosure') return $de ? 'Guten Tag an das für Sicherheitsmeldungen zuständige Team,' : 'Dear security team,';
        if ($type === 'privacy' || str_contains($role, 'datenschutz') || str_contains($role, 'privacy') || str_contains($role, 'data protection')) {
            return $de ? 'Guten Tag an das Datenschutzteam,' : 'Dear data protection team,';
        }
        return self::mailboxHost($recipient) === '' ? ($de ? 'Guten Tag an das zuständige Team,' : 'Dear team,')
            : $display->hostTeam($recipient, registrable: true);
    }

    private static function legacyTeamGreeting(string $name, bool $de): string
    {
        return SalutationName::existingTeamGreeting($name, $de)
            ?? ($de ? 'Guten Tag an das Team '.self::ofOperator($name).',' : 'Dear '.preg_replace('/^the\s+/i', '', $name).' team,');
    }

    /** The words of a page title that spell the site's name, e.g. "Cloud Loom" for cloudloom.example. */
    public static function brand(string $title, string $host): ?string
    {
        $label = strtolower(explode('.', preg_replace('/^www\./i', '', $host))[0]);
        $label = preg_replace('/[^a-z0-9]/', '', $label);
        if (strlen($label) < 3 || $title === '') return null;
        $words = preg_split('/[\s|·–—:,()\[\]]+/u', $title, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ([3, 2, 1] as $size) {
            for ($i = 0; $i + $size <= count($words); ++$i) {
                $slice = array_values(array_filter(array_map(static fn (string $w): string => preg_replace('/^[^\p{L}\p{N}]+/u', '', $w), array_slice($words, $i, $size)), static fn (string $w): bool => $w !== ''));
                if (count($slice) !== $size) continue;
                $joined = preg_replace('/[^a-z0-9]/', '', mb_strtolower(implode('', $slice)));
                if ($joined === $label || $joined === 'the'.$label) {
                    // Drop dangling connectors such as "&" or "-" at the end of the slice.
                    while (count($slice) > 1 && !preg_match('/[\p{L}\p{N}]/u', end($slice))) array_pop($slice);
                    $name = trim(implode(' ', $slice), " -.&");
                    // An all-lowercase match is the slug in a path or URL, not the name.
                    return preg_match('/\p{Lu}/u', $name) ? $name : null;
                }
            }
        }
        return null;
    }

    /** "der Beispiel GmbH", "des Beispiel e. V.", otherwise "von beispiel.example". */
    private static function ofOperator(string $operator): string
    {
        if (preg_match('/^(?:Die|Der|Das) /u', $operator)) return 'von '.$operator;
        if (preg_match('/(?:GmbH|mbH|Ges\.\s?m\.\s?b\.\s?H\.|AG|UG(?:\s*\(haftungsbeschränkt\))?|KG|OHG|eG|GbR|SE|Stiftung)$|^(?:Stadt|Gemeinde|Landeshauptstadt|Universitätsstadt) /u', $operator)) return 'der '.$operator;
        if (preg_match('/(?:e\.\s?V\.|Verein|Verband)$|^Magistrat /u', $operator)) return 'des '.$operator;
        // "Team des Wolkenauer Bicycle-Clubs von 1869/80": a club takes the genitive.
        if (preg_match('/\b(?:[\p{L}-]*-)?(?:Club|Klub)\b/u', $operator)) return 'des '.preg_replace('/\b((?:[\p{L}-]*-)?(?:Club|Klub))\b/u', '$1s', $operator, 1);
        return 'von '.$operator;
    }

    /** Plain clauses for findings reported next to an XSS, in the order of the components. */
    private static function extraFindings(array $components, bool $de): array
    {
        $labels = array_column($components, 'certainty', 'label');
        $clauses = [];
        $errors = isset($labels['Error disclosure']);
        $info = isset($labels['Internal information disclosure']);
        if (isset($labels['SQL injection'])) {
            $clauses[] = $labels['SQL injection'] === 'confirmed'
                ? ($de ? 'ist ein Parameter für SQL-Injection anfällig' : 'a parameter is vulnerable to SQL injection')
                : ($de ? 'besteht ein Verdacht auf SQL-Injection' : 'there are signs of possible SQL injection');
        }
        if (isset($labels['SQL error message'])) $clauses[] = $de ? 'zeigt die Website Fehlermeldungen der Datenbank' : 'the site shows database error messages';
        if ($errors || $info) {
            $clauses[] = $de
                ? 'gibt die Website '.($errors && $info ? 'interne Fehlermeldungen mit technischen Informationen' : ($errors ? 'interne Fehlermeldungen' : 'interne technische Informationen')).' preis'
                : 'the site discloses '.($errors && $info ? 'internal error messages with technical information' : ($errors ? 'internal error messages' : 'internal technical information'));
        }
        $known = ['Cross-Site Scripting', 'SQL injection', 'SQL error message', 'Error disclosure', 'Internal information disclosure'];
        // Another kind of finding keeps the generic sentence.
        return array_diff(array_keys($labels), $known) ? [] : $clauses;
    }

    /** One plain sentence: confirmed findings are stated as found, everything else as a reported finding. */
    private static function statement(array $components, string $host, bool $de, bool $foreign, bool $multiple = false): string
    {
        $labels = array_values(array_unique(array_column($components, 'label')));
        $confirmed = $components !== [] && !array_filter($components, static fn (array $c): bool => ($c['certainty'] ?? '') !== 'confirmed');
        $site = $de ? ($foreign ? "auf der Website $host" : "auf Ihrer Website $host") : ($foreign ? "on the website $host" : "on your website $host");
        if ($confirmed && $labels === ['Cross-Site Scripting']) {
            if ($multiple) return $de ? "ich habe $site mehrere Cross-Site-Scripting-Lücken festgestellt und möchte sie Ihnen vertraulich melden."
                : "I found multiple cross-site scripting vulnerabilities $site and would like to report them to you confidentially.";
            return $de ? "ich habe $site eine Cross-Site-Scripting-Lücke festgestellt und möchte sie Ihnen vertraulich melden."
                : "I found a cross-site scripting vulnerability $site and would like to report it to you confidentially.";
        }
        $extras = self::extraFindings($components, $de);
        if (in_array('Cross-Site Scripting', $labels, true) && $extras !== []) {
            // "…eine Cross-Site-Scripting-Lücke festgestellt; außerdem gibt die Website interne technische Informationen preis."
            $and = $de ? ' und ' : ' and ';
            $also = implode($and, $extras);
            $what = count($extras) === 1 ? ($de ? 'beides' : 'both') : ($de ? 'diese Befunde' : 'these findings');
            return $de ? "ich habe $site eine Cross-Site-Scripting-Lücke festgestellt; außerdem $also. Ich möchte Ihnen $what vertraulich melden."
                : "I found a cross-site scripting vulnerability $site; $also. I would like to report $what to you confidentially.";
        }
        $list = implode(', ', $labels);
        if ($confirmed) {
            if ($multiple) return $de ? "ich habe $site mehrere Sicherheitslücken festgestellt ($list) und möchte sie Ihnen vertraulich melden."
                : "I found multiple security vulnerabilities $site ($list) and would like to report them to you confidentially.";
            return $de ? "ich habe $site eine Sicherheitslücke festgestellt ($list) und möchte sie Ihnen vertraulich melden."
                : "I found a security vulnerability $site ($list) and would like to report it to you confidentially.";
        }
        $suffix = $list === '' ? '.' : ': '.$list.'.';
        if ($multiple) return $de ? "ich möchte Ihnen vertraulich mehrere sicherheitsrelevante Befunde $site melden$suffix"
            : "I would like to report multiple security findings $site to you confidentially$suffix";
        return $de ? "ich möchte Ihnen vertraulich einen sicherheitsrelevanten Befund $site melden$suffix"
            : "I would like to report a security finding $site to you confidentially$suffix";
    }

    /**
     * A mailbox outside the site's domain belongs to a third party unless the site's own imprint or contact page
     * publishes it: then it is the operator's address on another domain and the operator is addressed directly.
     */
    public static function thirdParty(?string $recipient, string $host, ?array $origin): bool
    {
        if (!self::foreignMailbox($recipient, $host)) return false;
        $url = $origin['url'] ?? null;
        if (!is_string($url) || !in_array($origin['type'] ?? null, ['imprint', 'contact_page'], true)) return true;
        $sourceHost = (string) parse_url($url, PHP_URL_HOST);
        return (RegistrableDomain::forHost($sourceHost) ?? $sourceHost) !== (RegistrableDomain::forHost($host) ?? strtolower($host));
    }

    public static function foreignMailbox(?string $recipient, string $host): bool
    {
        $mailHost = self::mailboxHost($recipient);
        if ($mailHost === '') return false;
        $mailSite = RegistrableDomain::forHost($mailHost) ?? $mailHost;
        $site = RegistrableDomain::forHost($host) ?? strtolower($host);
        // The same name under another ending (threadmoon.example for threadmoon.test) is the same company.
        $mailLabel = str_replace('-', '', explode('.', $mailSite)[0]);
        $label = str_replace('-', '', explode('.', $site)[0]);
        // One name contained in the other (wolkenpad.example for hetwolkenpad.example) is the same organisation.
        $contained = min(strlen($mailLabel), strlen($label)) >= 7 && (str_contains($label, $mailLabel) || str_contains($mailLabel, $label));
        return $mailSite !== $site && $mailLabel !== $label && !$contained;
    }

    private static function mailboxHost(?string $recipient): string
    {
        return $recipient !== null && str_contains($recipient, '@') ? strtolower(substr(strrchr($recipient, '@'), 1)) : '';
    }

    private static function hasForeignRecipient(?string $recipient, array $hosts): bool
    {
        $mailDomain = RegistrableDomain::forHost(self::mailboxHost($recipient));
        if ($mailDomain === null) return false;
        foreach ($hosts as $host) {
            $site = RegistrableDomain::forHost($host);
            if ($site !== null && $site !== $mailDomain) return true;
        }
        return false;
    }

    public static function revisionAllowsContactReason(array $basis, array $config): bool
    {
        if (empty($config[self::TEMPLATE_V4]) || !isset($basis['emailContact']) || ($basis['outputKind'] ?? null) === 'form_text'
            || !self::isMultiFinding($basis['caseMembers'] ?? [])) return true;
        $hosts = $basis['bundleSites'] ?? array_column($basis['caseMembers'] ?? [], 'host');
        if (!$hosts && preg_match('/\A(?:Affected website|Betroffene Website): ([^\r\n]+)/', $basis['technical'], $heading)) {
            $hosts = [$heading[1]];
        }
        return self::hasForeignRecipient($basis['emailContact']['destination'] ?? null, $hosts);
    }

    /**
     * Explains the choice of a mailbox that does not belong to the affected website by naming the page that publishes it,
     * like a researcher would. Without a page that the contact research checked, no reason is given: claiming that the
     * address was "identified" for the site would only restate the choice.
     */
    private static function contactReason(?array $origin, string $host, bool $de, bool $operatorPage = false, string $addressee = '',
        ?string $siteName = null, bool $polish = false, bool $nameHost = false): string
    {
        $url = $origin['url'] ?? null;
        if (!is_string($url) || $url === '') return '';
        $type = $origin['type'] ?? ContactOrigin::type($url);
        if ($type === 'security_txt') {
            if ($polish) {
                $where = self::securityTxtSubject($url, $host, $de, true, $origin['securityTxtRedirectedFrom'] ?? null);
                if (($origin['mailboxRole'] ?? null) === 'parent' && ($group = (string) ($origin['mailboxOrg'] ?? '')) !== '') {
                    return $where.($de ? " nennt das Sicherheitsteam der $group-Gruppe als Kontakt für Sicherheitsmeldungen."
                        : " lists the $group group security team for vulnerability reports.");
                }
                return $where.($de ? ' nennt diese Adresse für Sicherheitsmeldungen.' : ' lists this address for vulnerability reports.');
            }
            if (($origin['mailboxRole'] ?? null) === 'parent' && ($group = (string) ($origin['mailboxOrg'] ?? '')) !== '') {
                // The site belongs to the group that runs the mailbox.
                return $de ? "Die security.txt der Website nennt das Sicherheitsteam der $group-Gruppe als Kontakt für Sicherheitsmeldungen."
                    : "The site’s security.txt lists the $group group security team for vulnerability reports.";
            }
            $sourceHost = (string) parse_url($url, PHP_URL_HOST);
            if (!self::sameSourceSite($url, $host)) {
                // The site's security.txt redirects to the file of another domain, which names the address.
                return $de ? 'Die security.txt der Website verweist auf die security.txt von '.$sourceHost.', die Ihre Adresse für Sicherheitsmeldungen nennt.'
                    : 'The site’s security.txt refers to the security.txt of '.$sourceHost.', which lists your address for vulnerability reports.';
            }
            return $de ? 'Die security.txt der Website nennt Ihre Adresse für Sicherheitsmeldungen.'
                : 'The site’s security.txt lists your address for vulnerability reports.';
        }
        $hostWithoutWww = preg_replace('/^www\./i', '', $host);
        $sameSite = self::sameSourceSite($url, $host);
        $page = self::page($type, $url, $de, $polish);
        $where = $polish ? self::reasonPage($type, $url, $host, $de, $nameHost) : $page[0];
        $because = $de ? 'Ich wende mich an Sie, weil ' : 'I am writing to you because ';
        $subject = ($polish ? '' : $because).$where;
        $role = (string) ($origin['role'] ?? '');
        $as = $role === '' ? '' : ($de ? " ($role)" : " ($role)");
        $operator = (string) ($origin['operator'] ?? '');
        $namedOperator = $operator !== '' && strcasecmp($operator, $host) !== 0 && strcasecmp($operator, $hostWithoutWww) !== 0;
        $mailboxOrg = (string) ($origin['mailboxOrg'] ?? '');
        $ownPage = $sameSite && in_array($type, ['imprint', 'contact_page'], true);
        if ($ownPage && isset($origin['mailboxRelationship'])) {
            $name = $origin['mailboxOrgName'];
            $site = $origin['carrierSite'] ?? $siteName ?? $hostWithoutWww;
            if (strcasecmp($site, $name) === 0) $site = $hostWithoutWww;
            // Page titles such as "Impressum • Mondstein Lieferverzeichnis" are no site names; refer to the website instead.
            $pageTitle = preg_match('/[•|·–—»«]|\b(?:Impressum|Imprint|Kontakt|Contact|Home|Startseite|Datenschutz|Privacy|Legal notice|Über uns|About us)\b/iu', $site) === 1;
            [$roleDe, $roleEn] = match ($origin['mailboxRelationship']) {
                'school_board' => ['Schulträger', 'school board'],
                'owner' => ['Inhaber', 'owner'],
                'operator' => ['Betreiber', 'operator'],
                default => ['Träger', 'parent organisation'],
            };
            if ($polish) return $de ? "$where nennt diese Adresse als Kontakt von $name, dem $roleDe ".($pageTitle ? 'der Website' : "von $site").'.'
                : "$where lists this address as the contact of $name, the $roleEn of ".($pageTitle ? 'the website' : $site).'.';
            if ($pageTitle) $site = $hostWithoutWww;
            return $de ? "Ich wende mich an Sie, weil {$page[0]} von $site Ihre Adresse als Kontakt von $name, dem $roleDe von $site, nennt."
                : "I am writing to you because {$page[0]} of $site lists your address as the contact of $name, the $roleEn of $site.";
        }
        if ($ownPage && in_array($origin['mailboxRole'] ?? '', ['provider', 'parent'], true) && $mailboxOrg !== '') {
            // The site's provider or parent company runs the mailbox: name it, and the site unless that is the same name.
            $name = (string) ($origin['mailboxOrgName'] ?? $mailboxOrg);
            $site = $siteName !== null && strcasecmp($siteName, $host) !== 0 && strcasecmp($siteName, $hostWithoutWww) !== 0
                && stripos($siteName, $mailboxOrg) === false ? $siteName : null;
            $parent = ($origin['mailboxRole'] ?? '') === 'parent';
            $address = $polish ? 'this address' : 'your address';
            $party = self::ofOperator($name);
            return $de ? ($polish ? "$where nennt diese Adresse als Kontakt ".($site === null ? rtrim($party, '.') : $party) : "$subject Ihre Adresse als Kontakt $party nennt")
                    .($site === null ? '.' : ($parent ? ", zu der $site gehört." : ", die $site anbietet."))
                : ($site === null ? rtrim("$subject lists $address as the contact of $name", '.').'.'
                    : "$subject lists $address as the contact of $name, ".($parent ? "of which $site is part." : "which provides $site."));
        }
        if ($ownPage && $operatorPage && $mailboxOrg === '' && $type === 'contact_page' && $addressee !== '' && strcasecmp($addressee, preg_replace('/^www\./i', '', $host)) !== 0) {
            // The operator's own mailbox on its company domain: name the operator as the role.
            // "B.V." already ends with a full stop.
            $address = $polish ? 'this address' : 'your address';
            return $de ? ($polish ? "$where nennt diese Adresse als Kontakt ".rtrim(self::ofOperator($addressee), '.').'.' : "$subject Ihre Adresse als Kontakt ".self::ofOperator($addressee).' nennt.')
                : rtrim("$subject lists $address as the contact of $addressee", '.').'.';
        }
        if ($sameSite && $mailboxOrg !== '' && strcasecmp($mailboxOrg, $operator) !== 0 && in_array($type, ['imprint', 'contact_page'], true)) {
            // The site's own page lists another company's mailbox: name that company and whose site it looks after.
            $site = $operator !== '' ? $operator : $host;
            // Without wording that makes the company the provider, its role stays open: it is named as the contact for the site.
            // The host is named once already; a site name is only added when it says more.
            $named = strcasecmp($site, $hostWithoutWww) !== 0 && strcasecmp($site, $host) !== 0 && stripos($site, $mailboxOrg) === false && stripos($mailboxOrg, $site) === false;
            return $de ? ($polish ? "$where nennt diese Adresse" : "$subject Ihre Adresse")." als Kontakt von $mailboxOrg ".($named ? "für die Website $site" : 'für diese Website').($polish ? '.' : ' nennt.')
                : "$subject lists ".($polish ? 'this' : 'your')." address as the contact of $mailboxOrg for ".($named ? "the website $site" : 'this website').'.';
        }
        if ($operatorPage && $sameSite && $type === 'imprint') {
            // An imprint lists the provider's own contact: name that role, and the provider when the page names it.
            $party = $namedOperator ? self::ofOperator($operator) : 'des Anbieters';
            return $de ? ($polish ? "$where nennt diese Adresse als Kontakt ".rtrim($party, '.').'.' : "$subject Ihre Adresse als Kontakt $party nennt.")
                : rtrim("$subject lists ".($polish ? 'this' : 'your').' address as the contact of '.($namedOperator ? $operator : 'the provider'), '.').'.';
        }
        $reason = $polish
            ? ($de ? "$where nennt diese Adresse$as als Kontakt".($sameSite ? '.' : ' für diese Website.')
                : "$where lists this address$as as a contact".($sameSite ? '.' : ' for this website.'))
            : ($sameSite
            ? ($de ? "Ich wende mich an Sie, weil {$page[0]} Ihre Adresse$as als Kontakt nennt."
                : "I am writing to you because {$page[0]} lists your address$as as a contact.")
            : ($de ? "Ich wende mich an Sie, weil {$page[0]} unter $url Ihre Adresse$as als Kontakt für diese Website nennt."
                : "I am writing to you because {$page[0]} at $url lists your address$as as a contact for this website."));
        if ($sameSite && $namedOperator && in_array($type, ['imprint', 'operator_page', 'privacy'], true)) {
            $reason = self::operatorSentence($operator, $page[1], $de).' '.$reason;
        }
        return $reason;
    }

    /** @return array{0:string,1:string} the page as subject and as a locative phrase */
    private static function page(?string $type, string $url, bool $de, bool $polish = false): array
    {
        $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');
        return match (true) {
            $polish && $type === 'security_txt' => $de ? ['die security.txt', 'In der security.txt'] : ['the security.txt', 'In the security.txt'],
            $polish && $type === 'imprint' => $de ? ['das Impressum', 'Im Impressum'] : ['the imprint', 'In the imprint'],
            $type === 'imprint' => $de ? ['das Impressum', 'Im Impressum'] : ['the legal notice (imprint)', 'In the legal notice (imprint)'],
            $type === 'contact_page' => $de ? ['die Kontaktseite', 'Auf der Kontaktseite'] : ['the contact page', 'On the contact page'],
            $type === 'privacy' => $de ? ['die Datenschutzerklärung', 'In der Datenschutzerklärung'] : ['the privacy policy', 'In the privacy policy'],
            $type === 'disclosure' => $de ? ['die Seite zur Meldung von Sicherheitslücken', 'Auf der Seite zur Meldung von Sicherheitslücken']
                : ['the vulnerability disclosure page', 'On the vulnerability disclosure page'],
            $path === '' || preg_match('~^/[a-z]{2}$~D', $path) === 1 => $de ? ['die Startseite', 'Auf der Startseite'] : ['the home page', 'On the home page'],
            $polish && $type === 'operator_page' => $de ? ['die Betreiberseite', 'Auf der Betreiberseite'] : ['the operator information page', 'On the operator information page'],
            $polish => $de ? ['die Seite', 'Auf der Seite'] : ['the page', 'On the page'],
            default => $de ? ["die Seite „{$path}“", "Auf der Seite „{$path}“"] : ["the page \"{$path}\"", "On the page \"{$path}\""],
        };
    }

    private static function reasonPage(?string $type, string $url, string $host, bool $de, bool $nameHost = false, ?string $redirectedFrom = null): string
    {
        if ($type === 'security_txt') return self::securityTxtSubject($url, $host, $de, $nameHost, $redirectedFrom);

        $sourceHost = (string) parse_url($url, PHP_URL_HOST);
        $page = self::page($type, $url, $de, true)[0];
        if (!$nameHost && self::sameSourceSite($url, $host, requireRegistrable: true)) {
            return $de ? preg_replace('/^(die|das) /', str_starts_with($page, 'das ') ? 'Ihr ' : 'Ihre ', $page)
                : 'Your '.substr($page, 4);
        }
        return ucfirst($page).($sourceHost === '' ? '' : ($de ? ' von ' : ' on ').$sourceHost);
    }

    private static function sameSourceSite(string $url, string $host, bool $requireRegistrable = false): bool
    {
        $sourceHost = (string) parse_url($url, PHP_URL_HOST);
        $sourceSite = RegistrableDomain::forHost($sourceHost);
        $caseSite = RegistrableDomain::forHost($host);
        if ($requireRegistrable) return $sourceSite !== null && $sourceSite === $caseSite;
        return ($sourceSite ?? $sourceHost) === ($caseSite ?? strtolower($host));
    }

    private static function securityTxtSubject(string $url, string $host, bool $de, bool $nameHost, ?string $redirectedFrom): string
    {
        $sameSite = self::sameSourceSite($url, $host, requireRegistrable: true);
        if ($sameSite && !$nameHost) return $de ? 'Ihre security.txt' : 'Your security.txt';

        $sourceHost = (string) parse_url($url, PHP_URL_HOST);
        if (!$sameSite && $redirectedFrom !== null && self::sameSourceSite($redirectedFrom, $host, requireRegistrable: true)) {
            $referrer = (string) parse_url($redirectedFrom, PHP_URL_HOST);
            return $de ? "Die security.txt von $referrer verweist auf die security.txt von $sourceHost. Die dortige Datei"
                : "The security.txt of $referrer refers to the security.txt of $sourceHost, which";
        }
        return $de ? "Die security.txt von $sourceHost" : "The security.txt of $sourceHost";
    }

    private static function operatorSentence(string $operator, string $where, bool $de): string
    {
        if (!$de) return "$where, $operator is named as the operator.";
        if (preg_match('/\b(?:GmbH|gGmbH|mbH|AG|UG|KG|OHG|eG|SE|Gesellschaft|Stadt|Gemeinde|Stiftung|Genossenschaft|Universität|Hochschule)\b/u', $operator)) {
            return preg_match('/^(?:Die|Der) /u', $operator) ? "$where wird $operator als Betreiberin genannt." : "$where wird die $operator als Betreiberin genannt.";
        }
        if (preg_match('/\b(?:e\. ?V\.|Verein|Verband)/u', $operator)) {
            return preg_match('/^(?:Der|Die) /u', $operator) ? "$where wird $operator als Betreiber genannt." : "$where wird der $operator als Betreiber genannt.";
        }
        return "$where wird $operator als Betreiber genannt.";
    }

    public static function isSecurityTxt(?string $source): bool
    {
        return is_string($source) && preg_match('~/security\.txt$~i', (string)parse_url($source, PHP_URL_PATH)) === 1;
    }

    /** A block named *_de or *_en belongs to drafts in that language; other blocks apply to every language. */
    public static function forLanguage(array $blocks, ?string $language): array
    {
        if ($language === null) return $blocks;
        return array_values(array_filter($blocks, static fn (array $block): bool
            => !preg_match('/_(de|en)$/D', $block['name'], $match) || $match[1] === $language));
    }

    public static function renderRevision(array $basis, array $draft, array $config, EmailWritingProfileService $profiles): array
    {
        $rendered = self::composeRevision($basis, $draft, $config, $profiles);
        return EmailDraftCorrections::apply($rendered, $basis, $config);
    }

    public static function isMultiFinding(array $members): bool
    {
        return self::multiFindingLocations($members) !== [];
    }

    public static function usesRevisedMultiFindingBlocks(array $config): bool
    {
        $version = $config[self::TEMPLATE_V4] ?? null;
        return in_array($version, [self::TEMPLATE_V4_REVISION, self::TEMPLATE_V4_SITE_SALUTATION, self::TEMPLATE_V4_SECURITY_ADVICE], true)
            || self::isBundleTemplateVersion($version);
    }

    public static function isBundleTemplateVersion(mixed $version): bool
    {
        return in_array($version, [self::TEMPLATE_V4_BUNDLE, self::TEMPLATE_V4_BUNDLE_FOLLOWUP], true);
    }

    public static function usesSingleSiteSalutationGuards(array $config): bool
    {
        return ($config[self::TEMPLATE_V4] ?? null) === self::TEMPLATE_V4_SECURITY_ADVICE && !empty($config[self::SINGLE_SITE_SALUTATION_GUARDS]);
    }

    public static function templateRevision(array $basis): int
    {
        $sites = $basis['bundleSites'] ?? [];
        return isset($basis['emailContact'], $basis['caseMembers'])
            && (count($sites) > 1 || ($sites && (($basis['bundleSequence']['parts'] ?? 1) > 1
                || (isset($basis['platformContact']) && count($basis['caseMembers']) > 1))))
            ? self::TEMPLATE_V4_BUNDLE_FOLLOWUP : self::TEMPLATE_V4_SECURITY_ADVICE;
    }

    public static function usesBundleTemplate(array $basis, array $config): bool
    {
        $version = $config[self::TEMPLATE_V4] ?? null;
        return self::isBundleTemplateVersion($version) && isset($basis['bundleOutline'])
            && self::templateRevision($basis) === self::TEMPLATE_V4_BUNDLE_FOLLOWUP
            && ($version !== self::TEMPLATE_V4_BUNDLE || count($basis['bundleSites']) > 1);
    }

    private static function multiFindingLocations(array $members): array
    {
        if (count(array_unique(array_column($members, 'host'))) !== 1) return [];
        $locations = [];
        foreach ($members as $member) {
            $segment = WriterCaseLocation::pathSegment($member);
            $confirmedXss = EmailPreparationService::hasConfirmedXss($member['components'] ?? []);
            foreach (($member['parameters'] ?? []) ?: [null] as $parameter) {
                $path = isset($member['locations'][$parameter]) ? $member['locations'][$parameter]['path']
                    : ($member['path'] ?? $segment['prefix'] ?? null);
                if ($path === null && $parameter === null && $segment === null) continue;
                $key = serialize([$path, $parameter, $segment]);
                $cause = $confirmedXss
                    ? ($segment !== null ? 'xss_cause_path' : ($parameter !== null ? 'xss_cause' : null)) : null;
                $locations[$key] = ['path'=>$path, 'parameter'=>$parameter, 'cause'=>$cause ?? $locations[$key]['cause'] ?? null];
            }
        }
        return count($locations) > 1 ? array_values($locations) : [];
    }

    private static function multiFindingOpening(array $locations, string $language, bool $joinParameters): string
    {
        $de = $language === 'de';
        $paths = array_unique(array_column($locations, 'path'), SORT_REGULAR);
        $parameters = array_unique(array_column($locations, 'parameter'), SORT_REGULAR);
        if (count($paths) === 1 && !in_array(null, $parameters, true)) {
            $opening = WriterCaseLocation::opening(array_values($parameters), reset($paths), $language);
            if ($joinParameters) $opening = self::joinOpeningParameters($opening, $language, $parameters);
            return $de ? $opening : preg_replace('/^The issue affects /', 'The issues affect ', $opening);
        }
        $paths = array_values(array_filter($paths));
        if (count($paths) > 1) {
            $quoted = array_map(static fn (string $path): string => $de ? '„'.$path.'“' : '“'.$path.'”', $paths);
            $last = array_pop($quoted);
            $list = implode(', ', $quoted).($de ? ' und ' : ' and ').$last;
            return $de ? "Die Befunde betreffen die Pfade $list." : "The issues occur under $list.";
        }
        return $de ? 'Die Befunde betreffen die unten aufgeführten Fundstellen.' : 'The issues affect the locations listed below.';
    }

    private static function joinOpeningParameters(string $opening, string $language, array $parameters): string
    {
        $de = $language === 'de';
        $names = implode('|', array_map(static fn (string $name): string => preg_quote($name, '~'), $parameters));
        $quoted = ($de ? '„' : '“').'(?:'.$names.')'.($de ? '“' : '”');
        $and = $de ? 'und' : 'and';
        return preg_replace_callback('~'.$quoted.'(?:\h*,\h*(?:'.$and.'\h+)?'.$quoted.'|\h+'.$and.'\h+'.$quoted.')+~u',
            static function (array $match) use ($quoted, $and): string {
                preg_match_all('~'.$quoted.'~u', $match[0], $names);
                $last = array_pop($names[0]);
                return implode(', ', $names[0]).' '.$and.' '.$last;
            }, self::openingQuotes($opening, $language));
    }

    private static function pluralizeOpening(string $opening, string $language, bool $multipleParameters): string
    {
        if ($language === 'de') {
            return $multipleParameters ? preg_replace('/\ABetroffen ist der URL-Parameter\b/iu', 'Betroffen sind die URL-Parameter', $opening) : $opening;
        }
        $opening = preg_replace('/\AThe (?:issue affects?|issues affects)\b/i', 'The issues affect', $opening);
        if ($multipleParameters) {
            $opening = preg_replace('/\AThe issues affect the URL parameter\b/i', 'The issues affect the URL parameters', $opening);
        }
        return WriterCaseLocation::underQuotedPath($opening);
    }

    private static function composeRevision(array $basis, array $draft, array $config, EmailWritingProfileService $profiles): array
    {
        $form = ($basis['outputKind'] ?? null) === 'form_text';
        $updatedTemplate = !$form && isset($basis['emailContact']) && !empty($config[self::TEMPLATE_V2]);
        $v4 = !$form && isset($basis['emailContact']) && !empty($config[self::TEMPLATE_V4]);
        $style = $form ? null : self::compositionStyle($config);
        $profile = $style === null ? [] : $profiles->revisionMaterial($style);
        $revision = ReportWritingStyle::renderedRevision($style);
        $defaultRevision = $config['defaultWritingProfileRevision'] ?? null;
        if ($defaultRevision !== null && $defaultRevision !== $revision) {
            throw new EmailPreparationException('profile_storage', 'The draft writing profile revision could not be verified.', 409);
        }
        $language = $basis['language'] ?? null;
        $texts = $profile['technicalSlots'][$language] ?? [];
        $templateCopyV2 = !empty($config[self::TEMPLATE_COPY_V2]);
        $templateCopy = !$form && $language !== null && !$templateCopyV2 ? $profiles->legacyTemplateSentences($language) : [];
        $operatorOverride = $texts[self::OPERATOR_FORWARDING_SLOT] ?? null;
        if ($operatorOverride !== null) {
            $templateCopy[self::OPERATOR_FORWARDING_SLOT] = $operatorOverride;
        }
        unset($texts[self::OPERATOR_FORWARDING_SLOT]);
        $blocks = $profile['blocks'] ?? [];
        $values = $form ? [] : ($config['blockValues'] ?? []);
        $omitContactReason = !self::revisionAllowsContactReason($basis, $config);
        if ($omitContactReason) {
            foreach (['{contact_reason}', '{Contact_reason}', '{kontaktgrund}', '{Kontaktgrund}'] as $slot) $values[$slot] = '';
        }
        $members = $basis['caseMembers'] ?? [];
        $locations = $v4 ? self::multiFindingLocations($members) : [];
        $revisedMultiFinding = $locations !== [] && self::usesRevisedMultiFindingBlocks($config);
        $xssProfile = null;
        if (!$form && in_array(['label'=>'Cross-Site Scripting', 'certainty'=>'confirmed'], $basis['selected_findings'] ?? [], true)) {
            $xssProfile = [
                'texts'=>$texts,
                'revision'=>$revision,
                'active'=>$profiles->isActiveRevision($revision, $config['usesDefaultWritingProfile'] ?? ($defaultRevision !== null)),
                'revisedMultiFinding'=>$revisedMultiFinding,
                'pathCause'=>$templateCopy['xss_cause_path'] ?? null,
                'legacyPluralPathCause'=>$templateCopy[LegacyEmailTemplateSentences::PLURAL_PATH_CAUSE] ?? null,
                'templateCopyV2'=>$templateCopyV2,
                'pluralCauses'=>array_filter(array_count_values(array_filter(array_column($locations, 'cause'))),
                    static fn (int $count): bool => $count > 1),
            ];
        }
        $binding = ['renderedProfileRevision'=>$revision];
        if ($defaultRevision !== null || !empty($profile['technicalSlots'])) $binding['profile_revision'] = $revision;
        if ($xssProfile !== null && isset($basis['bundleSites'])) {
            // The bundle shares remediation across its XSS findings. Select the causes represented by those members.
            $causes = [];
            foreach ($members as $member) {
                if (EmailPreparationService::hasConfirmedXss($member['components'])) {
                    $causes[WriterCaseLocation::pathSegment($member) === null ? 'xss_cause' : 'xss_cause_path'] = true;
                }
            }
            $xssProfile['causes'] = $causes;
        }
        $locationOpening = $locations && isset($basis['bundleSites']) ? self::multiFindingOpening($locations, $basis['language'], $revisedMultiFinding) : '';
        $newBundle = $v4 && self::usesBundleTemplate($basis, $config);
        $bundleFollowup = $newBundle && $config[self::TEMPLATE_V4] === self::TEMPLATE_V4_BUNDLE_FOLLOWUP;
        $revisedSecurityAdvice = $v4 && $config[self::TEMPLATE_V4] === self::TEMPLATE_V4_SECURITY_ADVICE;
        if ($newBundle) {
            $language = $basis['language'];
            $locationOpening = EmailPreparationService::bundleLocationSentence($members, $language,
                oneSite: $bundleFollowup && count($basis['bundleSites']) === 1);
            $basis['bundleOutline']['explanation'] = array_map(
                static fn (string $text): string => EmailPreparationService::bundleMessageBoxWording($text, $language),
                $basis['bundleOutline']['explanation'],
            );
            if (isset($basis['bundleSections'])) {
                $binding['bundleSections'] = self::renderBundleSections($basis['technical'], $basis['bundleSections'], $language, false, underGermanPaths: true);
            }
        }
        if (!$form && isset($basis['platformBundle'])) {
            if ($newBundle) {
                $basis['bundleOutline']['lead'] = WriterCaseLocation::sharedPathSegmentOpening($members, $language) ?? $locationOpening;
                $basis['technical'] = EmailPreparationService::bundleMessageBoxWording($basis['technical'], $language);
                $basis['technical'] = preg_replace_callback('/^(?:- | {2})[^\r\n]+/m',
                    static fn (array $row): string => preg_replace(
                        '~\b'.($language === 'de' ? 'auf' : 'on').'(?= [„“]/[^“”\r\n]*[“”]\) — https?://)~u',
                        $language === 'de' ? 'unter' : 'under', $row[0]),
                    $basis['technical']);
                if ($bundleFollowup) {
                    $basis['technical'] = EmailPreparationService::platformInstallationRows($basis['technical'], $members);
                }
                unset($values[self::THIRD_PARTY], $values[self::PERSON]);
                return self::renderNewBundle($basis, $blocks, $values, $xssProfile, $updatedTemplate, '', $bundleFollowup, $revisedMultiFinding,
                    $templateCopy, $operatorOverride !== null) + $binding;
            }
            if ($locations && $basis['language'] === 'en') {
                $basis['technical'] = preg_replace('~\bon(?= “/[^”\r\n]*”\) — https?://)~u', 'under', $basis['technical']);
            }
            return self::renderPlatformBundle($basis, $blocks, $values, $xssProfile, $updatedTemplate, $locationOpening, $omitContactReason,
                $revisedMultiFinding, $revisedSecurityAdvice, $templateCopy, $operatorOverride !== null) + $binding;
        }
        if (!$form && isset($basis['bundleSites']) && is_array($basis['bundleOutline'] ?? null)) {
            if ($newBundle) {
                return self::renderNewBundle($basis, $blocks, $values, $xssProfile, $updatedTemplate, $locationOpening, $bundleFollowup,
                    $revisedMultiFinding, $templateCopy, $operatorOverride !== null) + $binding;
            }
            if ($locations && ($basis['language'] === 'en' || $revisedMultiFinding) && isset($basis['bundleMemberCount'], $basis['bundleSections'])) {
                $binding['bundleSections'] = self::renderBundleSections($basis['technical'], $basis['bundleSections'], $basis['language'], $revisedMultiFinding);
            }
            return self::renderBundleRevision($basis, $blocks, $values, $xssProfile,
                !empty($config[self::RECIPIENT_POLISH]), $updatedTemplate, $locationOpening, $omitContactReason, $revisedMultiFinding,
                $revisedSecurityAdvice, $templateCopy, $operatorOverride !== null) + $binding;
        }
        $requireOperatorForwarding = $operatorOverride !== null && isset($basis['emailContact']) && empty($basis['bundleExternal'])
            && ($basis['emailContact']['relation'] ?? 'direct') === 'direct'
            && !isset($values[self::THIRD_PARTY]) && !isset($values[self::PERSON]);
        $member = $members[array_key_first($members)] ?? [];
        if ($locations && !isset($basis['bundleSites'])) {
            $components = $basis['selected_findings'];
            $de = $basis['language'] === 'de';
            $foreign = isset($values[self::THIRD_PARTY]);
            $statement = self::statement($components, $member['host'], $de, $foreign);
            $plural = self::statement($components, $member['host'], $de, $foreign, true);
            foreach (['{statement}', '{Statement}', '{meldung}', '{Meldung}'] as $slot) {
                if (($values[$slot] ?? null) === $statement) $values[$slot] = $plural;
            }
            $draft['opening'] = self::pluralizeOpening($draft['opening'], $basis['language'], count($member['parameters'] ?? []) > 1);
            if ($revisedMultiFinding && count($member['parameters'] ?? []) > 1) {
                $draft['opening'] = self::joinOpeningParameters($draft['opening'], $basis['language'], $member['parameters']);
            }
        }
        if (($segment = WriterCaseLocation::pathSegment($member)) !== null) {
            $draft['opening'] = WriterCaseLocation::opening([], null, $basis['language'], $segment);
            if ($xssProfile !== null) $xssProfile['causes'] = ['xss_cause_path'=>true];
        }
        if (isset($basis['contactDecision']) && !$blocks) {
            $salutation = $values['{salutation}'] ?? '';
            $statement = $values['{statement}'] ?? '';
            $reason = $values['{contact_reason}'] ?? '';
            $forward = $requireOperatorForwarding
                ? self::operatorForwarding($values, $language, $operatorOverride)
                : self::forwarding($values, $language);
            $affected = $draft['opening'];
            $draft['opening'] = implode("\n\n", array_filter([$salutation, trim($statement.' '.$reason.' '.$forward), $affected]));
            $rendered = self::render($draft, $basis['technical'], language: $basis['language'], xssProfile: $xssProfile,
                revisedMultiFinding: $revisedMultiFinding, templateCopy: $templateCopy, requireOperatorForwarding: $requireOperatorForwarding);
            $rendered['opening'] = self::openingQuotes($affected, $basis['language']);
            $rendered['expectedForwarding'] = (int) ($forward !== '');
            return $rendered + ['salutation'=>$salutation, 'intro'=>['statement'=>$statement, 'reason'=>$reason]] + $binding;
        }
        if (isset($basis['bundleSites']) && !$blocks) {
            $de = $basis['language'] === 'de';
            $external = $basis['bundleExternal'];
            $opening = EmailPreparationService::bundleOpening($basis['bundleSites'], $external, $de, nameWebsite: $revisedMultiFinding);
            $operator = $basis['platformContact']['operator'] ?? null;
            $draft['opening'] = $operator !== null ? ($de ? "Guten Tag $operator,\n\n" : "Hello $operator,\n\n").$opening
                : ($external ? ($de ? "Guten Tag,\n\n" : "Hello,\n\n").$opening : $opening);
        }
        if (!$form && isset($basis['bundleNote'])) $draft['opening'] .= "\n\n".$basis['bundleNote'];
        $rendered = self::render($draft, $basis['technical'], $blocks, $values, $language,
            xssProfile: $xssProfile, updatedTemplate: $updatedTemplate, omitContactReason: $omitContactReason,
            revisedMultiFinding: $revisedMultiFinding, revisedSecurityAdvice: $revisedSecurityAdvice, templateCopy: $templateCopy,
            requireOperatorForwarding: $requireOperatorForwarding);
        return $rendered + $binding;
    }

    private static function renderBundleSections(string &$technical, array $sections, string $language, bool $revisedMultiFinding,
        bool $underGermanPaths = false): array
    {
        // Change the rendered labels and their lint spans together, leaving the original evidence bytes in place.
        $source = "\n\n".$technical;
        $replacements = [];
        foreach ($sections as &$section) {
            $header = "\n\n{$section['heading']}\n";
            if ($language === 'en' || $underGermanPaths) {
                $section['heading'] = WriterCaseLocation::underQuotedPath($section['heading'], $language);
                $section['opening'] = WriterCaseLocation::underQuotedPath($section['opening'], $language);
            }
            $newHeader = "\n\n{$section['heading']}\n";
            $replacements[$header] = $newHeader;
            if (!$revisedMultiFinding || !EmailPreparationService::hasConfirmedXss($section['components'])) continue;
            $offset = strpos($source, $header);
            if ($offset === false) continue;
            $text = substr($source, $offset + strlen($header), $section['length']);
            $label = EmailPreparationService::bundleProofLabel($section['components'], $language)."\n";
            if (!str_starts_with($text, $label) || hash('sha256', $text) !== $section['sha256']) continue;
            $newLabel = EmailPreparationService::bundleProofLabel($section['components'], $language, multiple: true)."\n";
            $replacements[$header.$label] = $newHeader.$newLabel;
            $text = $newLabel.substr($text, strlen($label));
            $section['length'] = strlen($text);
            $section['sha256'] = hash('sha256', $text);
        }
        unset($section);
        $technical = substr(strtr($source, $replacements), 2);
        return $sections;
    }

    private static function renderNewBundle(array $basis, array $blocks, array $values, ?array $xssProfile, bool $updatedTemplate,
        string $locationOpening, bool $bundleFollowup, bool $revisedMultiFinding, array $templateCopy, bool $operatorOverride): array
    {
        $language = $basis['language'];
        $de = $language === 'de';
        $platform = $basis['platformContact'] ?? null;
        $route = RecipientEvidence::bundleRoute($basis);
        $source = RecipientEvidence::bundleSource($basis);
        $thirdParty = $platform === null && ($route['relation'] ?? $basis['emailContact']['relation'] ?? null) === 'third_party';
        $host = $platform['domain'] ?? $basis['bundleSites'][0];
        $origin = ContactOrigin::from($source);
        if ($source !== null) {
            $origin['type'] = $basis['platformBundle']['contactSourceType'] ?? $origin['type'];
        }
        $origin['operator'] = $platform['operator'] ?? $route['operator'] ?? '';
        $case = [
            'language'=>$language, 'recipient'=>$basis['emailContact']['destination'], 'origin'=>$origin,
            'relation'=>$thirdParty ? 'third_party' : 'direct', self::RECIPIENT_POLISH=>true, self::TEMPLATE_V3=>true,
            self::TEMPLATE_V4=>$bundleFollowup ? self::TEMPLATE_V4_BUNDLE_FOLLOWUP : self::TEMPLATE_V4_BUNDLE,
        ];
        if ($bundleFollowup) {
            $case['origin']['seat'] = $route['country'] ?? null;
            $case['routes'] = $route === null ? [] : [$route];
        }
        $values += self::values($host, $host, '', $case);
        if (self::isSecurityTxt($source) || WriterContactDecision::routesPublishSecurityTxt($basis['contactDecision']['routes'] ?? [])) {
            $values[self::OMIT_SECURITY_TXT] = '1';
        }
        $salutation = $values['{salutation}'];
        $forward = isset($values[self::PERSON]) ? '' : self::managedForwarding($thirdParty, $language, $templateCopy[self::OPERATOR_FORWARDING_SLOT] ?? null);
        $sequence = $bundleFollowup && ($basis['bundleSequence']['parts'] ?? 1) > 1 ? $basis['bundleSequence'] : null;
        $oneSite = $bundleFollowup && count($basis['bundleSites']) === 1;
        $oneFinding = $oneSite && count($basis['caseMembers']) === 1;
        $sites = $de ? ($oneSite ? 'der unten aufgeführten Website' : 'den unten aufgeführten Websites')
            : ($oneSite ? 'the website listed below' : 'the websites listed below');
        $findings = match (true) {
            $de && $bundleFollowup && EmailPreparationService::onlyXss($basis['selected_findings']) => $oneFinding
                ? 'eine Cross-Site-Scripting-Lücke' : 'Cross-Site-Scripting-Lücken',
            $de => $oneFinding ? 'einen Sicherheitsbefund' : 'Sicherheitsbefunde',
            default => $oneFinding ? 'a security finding' : 'security findings',
        };
        $statement = $de ? "ich möchte Ihnen vertraulich $findings auf $sites melden."
            : "I would like to report $findings on $sites to you confidentially.";
        if ($forward !== '') $statement .= ' '.$forward;
        $reason = '';
        if ($source !== null) {
            $page = $origin['type'] === 'imprint' ? ($de ? 'das Impressum des Betreibers' : 'the operator’s imprint')
                : self::page($origin['type'], $source, $de, true)[0];
            $reason = ucfirst($page).($de ? " unter $source nennt diese Adresse." : " at $source lists this address.");
        }
        $part = $sequence === null ? '' : EmailPreparationService::bundlePartLabel($sequence, $language).'.';
        $sharedSoftware = isset($basis['platformBundle']) || $sequence !== null
            ? EmailPreparationService::sharedPlatformSoftware($basis['selected_findings'], $language, $sequence['totalSites'] ?? null) : '';
        $draft = [
            'opening'=>implode("\n\n", array_filter([$salutation, $statement, $part, $reason, $sharedSoftware, $basis['bundleNote'] ?? '', $locationOpening])),
            'closing'=>$de ? 'Vielen Dank für Ihre Unterstützung.' : self::DEFAULT_ENGLISH_CLOSING,
        ];
        $rendered = self::render($draft, $basis['technical'], $blocks, $values, $language, $basis['bundleOutline'], $xssProfile, $updatedTemplate,
            revisedMultiFinding: $bundleFollowup && $revisedMultiFinding, bundleFollowup: $bundleFollowup, templateCopy: $templateCopy,
            requireOperatorForwarding: $operatorOverride && !$thirdParty && $forward !== '');
        $rendered['expectedForwarding'] += (int) ($forward !== '' && empty($rendered['requireOperatorForwarding']));
        if ($sequence !== null) array_push($rendered['sharedBlocks'], $part, $sharedSoftware);
        return $rendered + ['salutation'=>$salutation, 'intro'=>compact('statement', 'reason')];
    }

    private static function renderPlatformBundle(array $basis, array $blocks, array $values, ?array $xssProfile, bool $updatedTemplate,
        string $locationOpening, bool $omitContactReason, bool $revisedMultiFinding, bool $revisedSecurityAdvice, array $templateCopy,
        bool $operatorOverride): array
    {
        $language = $basis['language'];
        $de = $language === 'de';
        $platform = $basis['platformContact'];
        $bundle = $basis['platformBundle'];
        $domain = $platform['domain'];
        $operator = self::greetingName($platform['operator'] ?? null) ?? $domain;
        $proof = DisclosureGrouping::platformBundleProof($bundle['evidence'], $domain);
        $name = $proof['name'] ?? null;
        $salutation = $name === null
            ? ($de ? 'Guten Tag,' : 'Dear team,')
            : ($de ? "Guten Tag an das Team von $name," : "Dear $name team,");
        $oneSite = count($basis['bundleSites']) === 1;
        $sites = $de ? ($oneSite ? 'die unten aufgeführte Website' : 'alle unten aufgeführten Websites')
            : ($oneSite ? 'the website listed below' : 'all the websites listed below');
        $affectedHost = $basis['bundleSites'][0] ?? '';
        $statement = match (true) {
            $revisedMultiFinding => $de ? "Ich melde Sicherheitsbefunde auf der Website $affectedHost."
                : "I am reporting security findings on the website $affectedHost.",
            !empty($bundle['perInstallation']), !empty($bundle['mixedTypes']), $locationOpening !== '' => $de
                ? 'Ich melde Sicherheitsbefunde auf '.($oneSite ? 'der unten aufgeführten Website.' : 'den unten aufgeführten Websites.')
                : 'I am reporting security findings on '.($oneSite ? 'the website listed below.' : 'the websites listed below.'),
            default => $de ? "Ich wende mich an Sie, weil der folgende Befund $sites betrifft."
                : "I am contacting you because the finding below affects $sites.",
        };
        if ($proof) {
            $where = !empty($proof['footer']) ? ($de ? 'In der Fußzeile von' : 'The footer at')
                : ($de ? 'Auf der Seite' : 'The page at');
            $citation = $de ? "$where {$proof['source']} steht: „{$proof['excerpt']}“."
                : "$where {$proof['source']} states: “{$proof['excerpt']}”.";
            $statement = $citation.' '.$statement;
        }
        $source = $platform['source'];
        $reason = $omitContactReason ? '' : ($de ? "Die Seite $source nennt diese Adresse." : "The page $source lists this address.");
        unset($values[self::THIRD_PARTY], $values[self::PERSON]);
        foreach (['betreiber'=>$operator, 'operator'=>$operator, 'domain'=>$domain] as $key => $value) {
            $values['{'.$key.'}'] = $values['{'.ucfirst($key).'}'] = $value;
        }
        $draft = ['opening'=>implode("\n\n", array_filter($proof ? [$salutation, $statement, $reason] : [$salutation, $reason, $statement])),
            'closing'=>$de ? 'Vielen Dank für Ihre Unterstützung.' : self::DEFAULT_ENGLISH_CLOSING];
        if ($locationOpening !== '') $draft['opening'] .= "\n\n".$locationOpening;
        return self::render($draft, $basis['technical'], $blocks, $values, $language, $basis['bundleOutline'], $xssProfile, $updatedTemplate,
            $omitContactReason, $revisedMultiFinding, revisedSecurityAdvice: $revisedSecurityAdvice, templateCopy: $templateCopy,
            requireOperatorForwarding: $operatorOverride)
            + ['salutation'=>$salutation, 'intro'=>compact('statement', 'reason')];
    }

    private static function renderBundleRevision(array $basis, array $blocks, array $values, ?array $xssProfile, bool $polish, bool $updatedTemplate,
        string $locationOpening, bool $omitContactReason, bool $revisedMultiFinding, bool $revisedSecurityAdvice, array $templateCopy,
        bool $operatorOverride): array
    {
        $de = $basis['language'] === 'de';
        $external = $basis['bundleExternal'] || isset($values[self::THIRD_PARTY]);
        $operator = $basis['platformContact']['operator'] ?? null;
        $greeting = $operator === null ? ($de ? 'Guten Tag,' : 'Hello,') : ($de ? "Guten Tag $operator," : "Hello $operator,");
        $salutation = $values['{salutation}'] ?? $greeting;
        $members = isset($basis['caseMembers']) ? count($basis['caseMembers'])
            : ($polish ? count($basis['bundle'] ?? []) + (int) !isset($basis['evidenceLead']) : null);
        if ($members === 1 && $locationOpening !== '') $members = null;
        $statement = isset($basis['bundleMemberCount'])
            ? EmailPreparationService::naturalBundleOpening($basis['bundleSites'], $basis['bundleMemberCount'], $basis['selected_findings'], $de, $revisedMultiFinding, $external)
            : EmailPreparationService::bundleOpening($basis['bundleSites'], $external, $de, $members, $polish, $revisedMultiFinding);
        $reason = $values['{contact_reason}'] ?? '';
        $forward = isset($basis['writerRules']) && $external ? self::forwarding($values, $basis['language']) : '';
        // Direct operator mails ask for forwarding in the opening paragraph, like single reports do.
        if ($forward === '' && !$external && !isset($basis['platformBundle'])
            && ($operatorForward = self::operatorForwarding($values, $basis['language'], $templateCopy[self::OPERATOR_FORWARDING_SLOT] ?? null)) !== '') {
            $statement .= ' '.$operatorForward;
            $operatorForwarded = true;
        }
        $draft = [
            'opening' => implode("\n\n", array_filter([$salutation, $statement, $reason, $forward, $basis['bundleNote'] ?? '', $locationOpening])),
            'closing' => $de ? 'Vielen Dank für Ihre Unterstützung.' : self::DEFAULT_ENGLISH_CLOSING,
        ];
        $rendered = self::render($draft, $basis['technical'], $blocks, $values, $basis['language'], $basis['bundleOutline'], $xssProfile, $updatedTemplate,
            $omitContactReason, $revisedMultiFinding, revisedSecurityAdvice: $revisedSecurityAdvice, templateCopy: $templateCopy,
            requireOperatorForwarding: $operatorOverride && !empty($operatorForwarded));
        $rendered['expectedForwarding'] += (int) ($forward !== '')
            + (int) (!empty($operatorForwarded) && empty($rendered['requireOperatorForwarding']));
        return $rendered + ['salutation' => $salutation, 'intro' => ['statement' => $statement, 'reason' => $reason]];
    }

    private static function forwarding(array $values, string $language): string
    {
        if (isset($values[self::PERSON])) return '';
        return $language === 'de' ? 'Bitte leiten Sie diesen Hinweis intern an das zuständige Team weiter.'
            : 'Please forward this report to the responsible team.';
    }

    private static function operatorForwarding(array $values, string $language, ?string $sentence = null): string
    {
        if (isset($values[self::PERSON])) return '';
        return $sentence ?? ($language === 'de' ? 'Bitte geben Sie diesen Bericht an das Team oder den Dienstleister weiter, der Ihre Website betreut.'
            : 'If a different team handles site maintenance, could you send them this notice?');
    }

    public static function managedForwarding(bool $thirdParty, string $language, ?string $operatorSentence = null): string
    {
        return $thirdParty ? self::forwarding([], $language) : self::operatorForwarding([], $language, $operatorSentence);
    }

    public static function replaceOperatorForwarding(string $text, string $language, string $replacement): string
    {
        $neutral = self::operatorForwarding([], $language);
        $retired = [LegacyEmailTemplateSentences::DIGESTS[$language][self::OPERATOR_FORWARDING_SLOT] ?? null];
        if ($language === 'en') $retired[] = self::PREVIOUS_ENGLISH_OPERATOR_FORWARDING_HASH;
        $pattern = '~(?<![\p{L}\p{N}_])(?:'.preg_quote($neutral, '~').'|'.self::FORWARDING_LEAD.'[^.!?\r\n]*[.!?])~iu';
        return preg_replace_callback($pattern, static fn (array $match): string =>
            strcasecmp($match[0], $neutral) === 0 || in_array(hash('sha256', $match[0]), $retired, true) ? $replacement : $match[0], $text);
    }

    public static function forwardingPattern(?string $operatorSentence = null, bool $operatorOnly = false): string
    {
        $sentences = [];
        if ($operatorSentence !== null) {
            array_push($sentences, $operatorSentence, self::openingQuotes($operatorSentence, 'de'), self::openingQuotes($operatorSentence, 'en'));
        }
        if (!$operatorOnly) array_push($sentences, self::operatorForwarding([], 'de'), self::operatorForwarding([], 'en'));
        $alternatives = array_map(static fn (string $sentence): string => preg_quote($sentence, '~').'(?![\p{L}\p{N}_])',
            array_unique($sentences));
        if (!$operatorOnly) $alternatives[] = self::FORWARDING_LEAD;
        return '~(?<![\p{L}\p{N}_])(?:'.implode('|', $alternatives ?: ['(?!)']).')~iu';
    }

    public static function forwardingCount(string $text, ?string $operatorSentence = null, bool $operatorOnly = false): int
    {
        return preg_match_all(self::forwardingPattern($operatorSentence, $operatorOnly), $text);
    }

    public static function compositionStyle(array $config): ?array
    {
        $style = $config['writingStyle'] ?? $config['compositionStyle'] ?? null;
        return in_array($style['mode'] ?? null, [EmailWritingProfileService::WITH_EXAMPLES, EmailWritingProfileService::STRUCTURE_ONLY], true) ? $style : null;
    }

    public static function body(array $draft, string $technical, array $blocks = [], array $values = [], ?string $language = null): string
    {
        return self::render($draft, $technical, $blocks, $values, $language)['body'];
    }

    /** The parts refer to the text actually placed in the final body. */
    public static function render(array $draft, string $technical, array $blocks = [], array $values = [], ?string $language = null, ?array $bundleOutline = null,
        ?array $xssProfile = null, bool $updatedTemplate = false, bool $omitContactReason = false, bool $revisedMultiFinding = false,
        bool $bundleFollowup = false, bool $revisedSecurityAdvice = false, array $templateCopy = [], bool $requireOperatorForwarding = false): array
    {
        $bundle = $bundleOutline !== null;
        $placed = ['start' => [], 'opening' => [], 'closing' => []];
        // An empty case value takes its separating space with it; the rest of a fixed block stays verbatim.
        $omitSecurityTxt = isset($values[self::OMIT_SECURITY_TXT]);
        $dach = isset($values[self::DACH]);
        $nonDach = isset($values[self::NON_DACH]);
        unset($values[self::DACH], $values[self::NON_DACH]);
        $replaceBundleSecurityAdvice = $bundleFollowup && ($dach || $nonDach);
        // The German block of the same profile carries the BSI guide; an English block for a DACH operator links that guide.
        $bsi = null;
        $nationalHost = $bundleFollowup ? 'bsi\.bund\.de' : self::NATIONAL_SECURITY_HOST;
        $nationalLink = 'https?://(?:www\.)?'.$nationalHost.'(?:/[^\s<>"“”„]*|(?=[\s<>"“”„]|$))';
        // A guide lead can follow a recommendation on the same line. Dots within security.txt are part of the sentence.
        $guideLeadText = $revisedSecurityAdvice ? '(?:(?![.!?;]["“”]?\h)[^\r\n])*' : '[^\r\n]*';
        $guideLeadStart = ($revisedSecurityAdvice ? '(?:^|[.!?;]["“”]?\h+)\K' : '^').$guideLeadText;
        $linkPattern = $updatedTemplate ? $nationalLink : preg_quote(self::BSI_ORIGIN, '~').'\S+';
        foreach ($blocks as $candidate) {
            if (str_starts_with(strtolower($candidate['name']), 'securitytxt')
                && preg_match('~'.$linkPattern.'~'.($updatedTemplate ? 'i' : ''), $candidate['text'], $link)) { $bsi = $link[0]; break; }
        }
        if ($updatedTemplate && $dach) $bsi ??= self::BSI_ORIGIN;
        $active = array_keys(array_filter(['extern'=>isset($values[self::THIRD_PARTY]), 'person'=>isset($values[self::PERSON])]));
        unset($values[self::OMIT_SECURITY_TXT], $values[self::THIRD_PARTY], $values[self::PERSON]);
        // A block named *_extern or *_person (before any language suffix) replaces its namesake in that situation.
        $names = array_column($blocks, 'name');
        $blocks = array_filter($blocks, static function (array $block) use ($names, $active): bool {
            if (preg_match('/_(extern|person)(?=_(?:de|en)$|$)/D', $block['name'], $kind)) return in_array($kind[1], $active, true);
            foreach ($active as $suffix) {
                if (in_array(preg_replace('/(_(?:de|en))?$/D', '_'.$suffix.'$1', $block['name'], 1), $names, true)) return false;
            }
            return true;
        });
        $empty = array_keys(array_filter($values, static fn ($value): bool => $value === ''));
        $gaps = $empty ? '/ ?(?:'.implode('|', array_map(static fn (string $key): string => preg_quote($key, '/'), $empty)).')/u' : null;
        $openingSlots = '/\{(?:anrede|salutation|meldung|statement|kontaktgrund|contact_reason)\}/i';
        $operatorSentence = $templateCopy[self::OPERATOR_FORWARDING_SLOT] ?? null;
        $requireOperatorForwarding = $requireOperatorForwarding && $operatorSentence !== null && !$active && $language !== null;
        $expectedForwarding = 0;
        $securityAdvicePlaced = false;
        foreach (self::forLanguage($blocks, $language) as $block) {
            $securityBlock = str_starts_with(strtolower($block['name']), 'securitytxt');
            // Recommending a security.txt makes no sense to a site that was contacted through its own.
            if ($omitSecurityTxt && $securityBlock) continue;
            $text = $block['text'];
            if ($replaceBundleSecurityAdvice && $securityBlock) {
                if ($securityAdvicePlaced) continue;
                $securityAdvicePlaced = true;
                $guide = $dach ? ($bsi ?? self::BSI_ORIGIN) : self::INTERNATIONAL_SECURITY_TXT;
                $text = $language === 'de'
                    ? 'Ich empfehle, eine security.txt zu veröffentlichen. In dieser Textdatei können Sie angeben, wohin Sicherheitsmeldungen geschickt werden sollen, damit sie das zuständige Team erreichen. Eine Anleitung finden Sie unter '.$guide
                    : 'I recommend publishing a security.txt. This text file tells researchers where to report vulnerabilities so their reports reach the right team. A guide is available at '.$guide;
            }
            // The bundle opening owns these slots. Keep the other profile paragraphs after the opening.
            if ($bundle && preg_match($openingSlots, $text)) {
                $paragraphs = preg_split('/\R[\t ]*\R/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [$text];
                $text = implode("\n\n", preg_grep($openingSlots, $paragraphs, PREG_GREP_INVERT));
                if ($text === '') continue;
            }
            if ($omitContactReason && preg_match('/'.self::CONTACT_REASON_SLOT.'/i', $text)) {
                $text = preg_replace('/\h?'.self::CONTACT_REASON_SLOT.'(?:[.!?](?=\s|$))?/i', '', $text);
                $text = preg_replace('/(?:\R\h*){3,}/u', "\n\n", trim($text));
                if ($text === '') continue;
            }
            if ($gaps !== null) $text = preg_replace($gaps, '', $text);
            // Profiles may write the international link without its trailing slash.
            $legacySecurityBlock = $securityBlock && !$bundleFollowup;
            if ($updatedTemplate && $legacySecurityBlock) {
                $text = preg_replace('~https://securitytxt\.org(?![/\w.-])~i', self::INTERNATIONAL_SECURITY_TXT, $text);
            }
            if ($dach && $bsi !== null && $legacySecurityBlock && str_contains($text, self::INTERNATIONAL_SECURITY_TXT)) {
                // The BSI page has information, not the international generator tool the English block announces.
                $text = preg_replace('~'.$guideLeadStart.'\b(?:tool|generator)\b'.$guideLeadText.':\h*(?=\s+https://securitytxt\.org/)~imu',
                    $updatedTemplate && $language === 'de' ? ($templateCopy['bsi_securitytxt_guide']
                        ?? 'BSI und Allianz für Cyber-Sicherheit stellen dazu weitere Informationen bereit:')
                        : 'Information on this is available from the German Federal Office for Information Security (BSI) and the Alliance for Cyber Security:', $text);
                $text = str_replace(self::INTERNATIONAL_SECURITY_TXT, $bsi, $text);
            }
            if ($updatedTemplate && !$dach && $legacySecurityBlock && preg_match('~'.$nationalLink.'~i', $text)) {
                $text = preg_replace('~'.$guideLeadStart.'(?:\bBSI\b|Bundesamt für Sicherheit in der Informationstechnik|'
                    .'German Federal Office for Information Security|Allianz für Cyber[- ]?Sicherheit|Alliance for Cyber Security)'.$guideLeadText.':\h*(?=\s+'
                    .$nationalLink.')~imu', $language === 'de' ? 'Weitere Informationen finden Sie hier:' : 'More information is available here:', $text);
                $text = preg_replace('~'.$nationalLink.'~i', self::INTERNATIONAL_SECURITY_TXT, $text);
                $text = preg_replace('~^('.preg_quote(self::INTERNATIONAL_SECURITY_TXT, '~').')$(?:\R+\1$)+~m', '$1', $text);
            } elseif (!$updatedTemplate && $nonDach && $legacySecurityBlock) {
                $text = preg_replace('~https://(?:www\.)?bsi\.bund\.de/\S+~i', self::INTERNATIONAL_SECURITY_TXT, $text);
            }
            if ($revisedMultiFinding && $block['position'] === 'closing') $text = self::multiFindingClosingBlock($text, $language);
            $position = $bundle && $block['position'] === 'start' ? 'opening' : $block['position'];
            $expectedForwarding += self::forwardingCount($text, $operatorSentence);
            $text = strtr($text, $values);
            if ($requireOperatorForwarding && $position !== 'closing') {
                $text = self::replaceOperatorForwarding($text, $language, $bundle ? '' : $operatorSentence);
                if ($bundle) $text = str_replace($operatorSentence, '', $text);
                if (trim($text) === '') continue;
            }
            if ($securityBlock && ($revisedSecurityAdvice || ($bundleFollowup && !$replaceBundleSecurityAdvice))) {
                $text = self::completeSecurityAdvice($text, $language, $revisedSecurityAdvice);
            }
            $placed[$position][] = $text;
        }
        $explanation = $bundleOutline['explanation'] ?? [];
        $remediation = $bundleOutline['remediation'] ?? [];
        // A private person has no technical team of their own.
        if (in_array('person', $active, true)) {
            $wording = [
                'Das OWASP XSS Prevention Cheat Sheet enthält Hinweise für Ihr Entwicklungsteam:' => 'Weitere Hinweise stehen im OWASP XSS Prevention Cheat Sheet:',
                'Als Hilfestellung für Ihr technisches Team empfehle ich' => 'Als Hilfestellung empfehle ich',
            ];
            if ($bundle) {
                $remediation = array_map(static fn (string $text): string => strtr($text, $wording), $remediation);
            } else {
                $technical = strtr($technical, $wording);
            }
        }
        $slotCheck = [];
        if ($xssProfile !== null) {
            if (in_array('extern', $active, true) && isset($xssProfile['texts']['xss_impact'])) {
                // A third-party recipient does not own the affected website; keep the impact text but name the site neutrally.
                $xssProfile['texts']['xss_impact'] = self::thirdPartyImpact($xssProfile['texts']['xss_impact']);
            }
            $slotCheck = self::placeTechnicalSlots($technical, $explanation, $remediation, $bundle, $language, $xssProfile);
        }
        // A salutation block already names the website, so the technical heading line would only repeat it.
        if ($placed['start']) $technical = preg_replace('/\A(?:Betroffene Website|Affected website): [^\n]*\n\n/u', '', $technical);
        if (!$bundle) $draft['opening'] = self::openingQuotes($draft['opening'], $language);
        // Fixed closing paragraphs already ask for acknowledgement and offer help; a generated question offer would only repeat them.
        $fixedClosing = $bundle ? $placed['closing']
            : preg_grep('/Eingang|bestätigen Sie|Rückfrage|Fragen|acknowledg|confirm receipt|questions/iu', $placed['closing']);
        $closing = $fixedClosing ? [] : [$draft['closing']];
        $start = implode("\n\n", $placed['start']);
        $context = ['opening' => $draft['opening'], 'technical'=>$technical];
        if ($operatorSentence !== null) $context['operatorForwardingSentence'] = $operatorSentence;
        if ($requireOperatorForwarding) $context['requireOperatorForwarding'] = true;
        $salutation = $values['{salutation}'] ?? '';
        if ($salutation !== '' && str_starts_with($start."\n", $salutation."\n")) $context['salutation'] = $salutation;
        $statement = $values['{statement}'] ?? '';
        if ($statement !== '' && str_contains($start, $statement)) {
            $reason = $values['{contact_reason}'] ?? '';
            $context['intro'] = ['statement' => $statement, 'reason' => str_contains($start, $reason) ? $reason : ''];
        }
        $openingParts = [...$placed['start'], $draft['opening'], ...$placed['opening']];
        $lead = isset($bundleOutline['lead']) ? [$bundleOutline['lead']] : [];
        $findingParts = [...$lead, ...$explanation, $technical];
        $technicalParts = [...$findingParts, ...$remediation, ...($bundleOutline['reference'] ?? [])];
        if ($lead) $context['platformTechnical'] = implode("\n\n", $findingParts);
        $closingParts = [...$closing, ...$placed['closing']];
        $body = implode("\n\n", [...$openingParts, ...$technicalParts, ...$closingParts]);
        if ($slotCheck) {
            $slotCheck = self::bindTechnicalSlotPositions($slotCheck, $openingParts, $technicalParts, $closingParts);
        }
        return $context + [
            'expectedForwarding'=>$requireOperatorForwarding ? 1 : $expectedForwarding,
            'sharedBlocks'=>array_values(array_filter([...$lead, ...$explanation, ...$remediation,
                ...($bundleOutline['reference'] ?? []), ...$placed['start'], ...$placed['opening'], ...$placed['closing']])),
            'body' => $body,
        ] + ($slotCheck ? ['slot_check'=>self::checkTechnicalSlots($slotCheck, $body)] : []);
    }

    private static function completeSecurityAdvice(string $text, ?string $language, bool $revisedSecurityAdvice): string
    {
        if (trim($text) === '') return $text;
        $recommendation = $language === 'de'
            ? 'Ich empfehle, eine security.txt unter /.well-known/security.txt zu veröffentlichen, damit Sicherheitsforschende das zuständige Team erreichen.'
            : 'I recommend publishing a security.txt at /.well-known/security.txt so researchers can reach the right team.';
        $paragraphs = preg_split('/\R[\t ]*\R/u', $text, -1, PREG_SPLIT_OFFSET_CAPTURE);
        $insertions = [];
        $hasRecommendation = false;
        $previousRecommends = false;
        foreach ($paragraphs as [$paragraph, $offset]) {
            $recommends = preg_match(self::SECURITY_TXT_RECOMMENDATION_PATTERN, $paragraph) === 1;
            if (!$recommends && !$previousRecommends && preg_match('~\A\h*(?:'.self::SECURITY_TXT_GUIDE_LEAD_PATTERN.')~iu', $paragraph)) {
                $insertions[] = $offset;
            }
            $hasRecommendation = $hasRecommendation || $recommends;
            $previousRecommends = $recommends;
        }
        if ($revisedSecurityAdvice) {
            return $hasRecommendation ? $text : substr_replace($text, $recommendation."\n\n", $insertions[0] ?? 0, 0);
        }
        if (!$insertions && !$hasRecommendation) $insertions[] = 0;
        foreach (array_reverse($insertions) as $offset) {
            $text = substr_replace($text, $recommendation."\n\n", $offset, 0);
        }
        return $text;
    }

    public static function thirdPartyImpact(string $text): string
    {
        return strtr($text, [
            'im Kontext Ihrer Website' => 'im Kontext der betroffenen Website',
            'in the context of your website' => 'in the context of the affected website',
        ]);
    }

    private static function multiFindingClosingBlock(string $text, ?string $language): string
    {
        if ($language !== 'de') {
            return strtr($text, ['the issue has been'=>'the issues have been', 'this issue and similar'=>'these issues and similar']);
        }
        return strtr($text, [
            'die Schwachstelle behoben worden ist'=>'die Schwachstellen behoben worden sind',
            'die Schwachstelle behoben ist'=>'die Schwachstellen behoben sind',
            'die Schwachstelle behoben wurde'=>'die Schwachstellen behoben wurden',
            'die Schwachstelle behoben wird'=>'die Schwachstellen behoben werden',
            'die Schwachstelle behoben'=>'die Schwachstellen behoben',
            'diese Schwachstelle und ähnliche'=>'diese Schwachstellen und ähnliche',
            'dieses Problem und ähnliche'=>'diese Probleme und ähnliche',
        ]);
    }

    private static function placeTechnicalSlots(string &$technical, array &$explanation, array &$remediation, bool $bundle, string $language, array $profile): array
    {
        // Rounds keep their original generic technical text. Match complete XSS sections so a short paragraph
        // quoted as evidence, or a similarly named opening block, cannot become a technical slot.
        $explanations = $remediations = [];
        foreach ([false, true] as $box) {
            $group = EmailPreparationService::xssExplanationSlots($language, $box);
            $explanations[implode("\n\n", $group)] = $group;
        }
        $causes = ($profile['causes'] ?? []) ?: ['xss_cause'=>true];
        $revisedMultiFinding = $profile['revisedMultiFinding'] ?? false;
        foreach ([[false], [true], [false, true]] as $route) {
            $group = EmailPreparationService::xssRemediationSlots($language, ...$route) + ['reference'=>EmailPreparationService::OWASP_XSS];
            $generic = implode("\n\n", $group);
            if ($revisedMultiFinding) $group = array_replace($group, EmailPreparationService::xssRemediationSlots($language, ...$route, multiple: true));
            $cause = ['xss_cause'=>$group['xss_cause'], 'xss_cause_path'=>$profile['pathCause'] ?? EmailPreparationService::xssPathCause($language)];
            if (!$revisedMultiFinding && isset($profile['pluralCauses']['xss_cause'])) {
                $cause['xss_cause'] = $language === 'de'
                    ? 'Bitte prüfen Sie im Code, an welchen Stellen die Anwendung die Parameterwerte in die Seite einfügt. Möglicherweise fehlt die passende Kodierung für den jeweiligen Ausgabekontext.'
                    : EmailPreparationService::xssRemediationSlots($language, ...$route, multiple: true)['xss_cause'];
            }
            if (isset($profile['pluralCauses']['xss_cause_path'])) {
                $cause['xss_cause_path'] = $profile['legacyPluralPathCause']
                    ?? EmailPreparationService::xssPathCause($language, multiple: $profile['templateCopyV2']);
            }
            unset($group['xss_cause']);
            $remediations[$generic] = array_intersect_key($cause, $causes) + $group;
        }
        $texts = $profile['texts'];
        foreach (['xss_cause', 'xss_cause_path'] as $slot) {
            if (!isset($causes[$slot])) unset($texts[$slot]);
        }
        $overrides = $texts;
        if ($revisedMultiFinding) {
            unset($overrides['xss_cause'], $overrides['xss_remediation']);
            if (isset($profile['pluralCauses']['xss_cause_path']) && !$profile['templateCopyV2']) unset($overrides['xss_cause_path']);
        }
        $checks = $defaults = [];
        foreach ([...$explanations, ...$remediations] as $group) {
            foreach (array_intersect_key($group, self::TECHNICAL_SLOTS) as $slot => $generic) {
                $checks[$slot] ??= [
                    'variant'=>isset($overrides[$slot]) ? 'profile' : 'generic',
                    'required'=>$texts !== [] && ($slot !== 'xss_impact' || isset($texts[$slot])),
                    'expected'=>[],
                ];
                $defaults[$slot] ??= $overrides[$slot] ?? $generic;
            }
        }
        // Stored English rounds can contain the previous complete default groups. Their byte lengths and
        // hashes let them retain slot substitutions without keeping the retired copy in the renderer.
        $legacyExplanations = $legacyRemediations = [];
        if ($language === 'en') {
            $legacyExplanations[414] = [
                '3f2e7cdb24630e9b6fb8d47ef87edf93469ac57b1713c092c1b69591b6d918eb', reset($explanations),
            ];
            $legacyRemediations[434] = [
                'bf9d871d90776ef3ccec44fb5ec74caa4d8b99b393061975d3facbb6418c2818', reset($remediations),
            ];
        }
        $replace = static function (string $part, array $variants, array $legacy) use ($overrides, &$checks): string {
            foreach ($legacy as $bytes => [$digest, $group]) {
                preg_match_all('~(?:\A|(?<=\n\n))(?=(.{'.$bytes.'})(?:\n\n|\z))~s', $part, $matches);
                foreach ($matches[1] as $candidate) {
                    if (hash('sha256', $candidate) === $digest) $variants[$candidate] = $group;
                }
            }
            $pattern = '~(?<=\n\n)(?:'.implode('|', array_map(static fn (string $text): string => preg_quote($text, '~'), array_keys($variants))).')(?=\n\n)~';
            $bounded = "\n\n".$part."\n\n";
            $rendered = preg_replace_callback($pattern, static function (array $match) use ($overrides, &$checks, $variants): string {
                $group = array_replace($variants[$match[0]], array_intersect_key($overrides, $variants[$match[0]]));
                foreach (array_intersect_key($group, self::TECHNICAL_SLOTS) as $slot => $text) {
                    $normalized = self::normalizeLineEndings($text);
                    $hash = hash('sha256', $normalized);
                    $checks[$slot]['expected'][$hash] ??= ['sha256'=>$hash, 'bytes'=>strlen($normalized), 'expected_count'=>0];
                    ++$checks[$slot]['expected'][$hash]['expected_count'];
                }
                return implode("\n\n", $group);
            }, $bounded);
            return $rendered === null ? $part : substr($rendered, 2, -2);
        };
        if ($bundle) {
            $explanation = array_map(static fn (string $text): string => $replace($text, $explanations, $legacyExplanations), $explanation);
            $remediation = array_map(static fn (string $text): string => $replace($text, $remediations, $legacyRemediations), $remediation);
        } else {
            $technical = $replace($technical, [...$explanations, ...$remediations], $legacyExplanations + $legacyRemediations);
        }
        foreach ($checks as $slot => &$check) {
            $default = self::normalizeLineEndings($defaults[$slot]);
            $check['placed'] = $check['expected'] !== [];
            $check['expected'] = array_values($check['expected'] ?: [['sha256'=>hash('sha256', $default), 'bytes'=>strlen($default), 'expected_count'=>1]]);
        }
        unset($check);
        return ['language'=>$language, 'profile_revision'=>$profile['revision'], 'matches_active_revision'=>$profile['active'], 'slots'=>$checks];
    }

    private static function normalizeLineEndings(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    private static function bindTechnicalSlotPositions(array $check, array $opening, array $technical, array $closing): array
    {
        $technical = "\n\n".self::normalizeLineEndings(implode("\n\n", $technical))."\n\n";
        $matches = self::technicalSlotMatches($check['slots'], $technical);
        $fixed = self::paragraphsOutsideSlots($technical, $matches);

        // Anchor the technical groups to the ordered fixed paragraphs, including the PoC and references.
        $openingAnchors = self::paragraphs(self::normalizeLineEndings(implode("\n\n", $opening)));
        $closingAnchors = self::paragraphs(self::normalizeLineEndings(implode("\n\n", $closing)));
        foreach (['opening'=>$openingAnchors, 'technical'=>$fixed, 'closing'=>$closingAnchors] as $section => $anchors) {
            $check['anchors'][$section] = array_values(array_map(static fn (string $text): string => hash('sha256', $text), $anchors));
        }
        $positions = self::technicalSlotPositions($technical, $matches, array_keys($fixed));
        foreach ($check['slots'] as $name => &$slot) {
            $slot['position'] = $positions[$name][0] ?? null;
            if ($slot['position'] !== null) $slot['position']['anchor_index'] += count($openingAnchors);
        }
        unset($slot);
        return $check;
    }

    /** Recheck paragraphs with normalized line endings without exposing expected text. */
    public static function checkTechnicalSlots(array $check, string $body): array
    {
        if ($check === []) return [];
        $body = "\n\n".self::normalizeLineEndings($body)."\n\n";
        if (!is_array($check['slots'] ?? null)) throw new \DomainException('Invalid technical slot audit data.');
        $matches = self::technicalSlotMatches($check['slots'], $body);
        $anchors = self::matchedTechnicalAnchors($check['anchors'] ?? [], self::paragraphsOutsideSlots($body, $matches));
        $positions = $anchors === null ? [] : self::technicalSlotPositions($body, $matches, $anchors);
        foreach ($check['slots'] as $name => &$slot) {
            $count = 0;
            foreach ($slot['expected'] as $index => &$expected) {
                $expected['count'] = count($matches[$name][$index]);
                $count += $expected['count'];
            }
            unset($expected);
            $wanted = $slot['position'] ?? null;
            $slot['at_position'] = false;
            if (is_array($wanted['order'] ?? null) && $wanted['order'] === array_filter($wanted['order'], 'is_string')) {
                foreach ($positions[$name] ?? [] as $actual) {
                    if (($wanted['anchor_index'] ?? null) === $actual['anchor_index']
                        && ($wanted['before'] ?? null) === $actual['before'] && ($wanted['after'] ?? null) === $actual['after']
                        && array_values(array_intersect($wanted['order'], $actual['order'])) === $actual['order']) {
                        $slot['at_position'] = true;
                        break;
                    }
                }
            }
            $slot['present'] = ($slot['placed'] ?? false) === true && $count === 1 && $slot['at_position'];
        }
        unset($slot);
        return $check;
    }

    /** Paragraph text keyed by its byte offset in the normalized body. */
    private static function paragraphs(string $text): array
    {
        $paragraphs = [];
        foreach (preg_split('/\n(?:[ \t]*\n)+/', $text, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE) as [$paragraph, $offset]) {
            $paragraphs[$offset] = $paragraph;
        }
        return $paragraphs;
    }

    private static function paragraphsOutsideSlots(string $body, array $matches): array
    {
        $ranges = [];
        foreach ($matches as $variants) {
            foreach ($variants as $occurrences) {
                foreach ($occurrences as [$start, $end]) $ranges[$start] = max($ranges[$start] ?? 0, $end);
            }
        }
        ksort($ranges);
        $paragraphs = [];
        $end = 0;
        foreach (self::paragraphs($body) as $offset => $paragraph) {
            while (key($ranges) !== null && key($ranges) <= $offset) {
                $end = max($end, current($ranges));
                next($ranges);
            }
            if ($offset >= $end) $paragraphs[$offset] = $paragraph;
        }
        return $paragraphs;
    }

    private static function matchedTechnicalAnchors(array $anchors, array $paragraphs): ?array
    {
        if (!is_array($anchors['opening'] ?? null) || !is_array($anchors['technical'] ?? null)
            || $anchors['technical'] === [] || !is_array($anchors['closing'] ?? null)) return null;
        $expected = [...$anchors['opening'], ...$anchors['technical'], ...$anchors['closing']];
        $known = array_fill_keys($expected, true);
        $matched = array_filter(
            array_map(static fn (string $text): string => hash('sha256', $text), $paragraphs),
            static fn (string $hash): bool => isset($known[$hash]),
        );
        if (array_values($matched) !== $expected) return null;
        $offsets = array_keys($matched);
        $first = $offsets[count($anchors['opening'])];
        $last = $offsets[count($anchors['opening']) + count($anchors['technical']) - 1];
        // Direct submissions reconstruct the fixed blocks without the editable opening and closing.
        if ($first === array_key_first($paragraphs) || $last === array_key_last($paragraphs)) return null;
        foreach ($paragraphs as $offset => $paragraph) {
            if (isset($matched[$offset])) continue;
            if ($offset > $first
                && preg_match('/\A(?:Hello|Dear|Hi|Guten Tag|Hallo|Sehr geehrte)[^\n]*,\h*(?:\n|\z)/iu', $paragraph)) return null;
            if ($offset < $last
                && preg_match('/\A(?:Kind regards|Best regards|Sincerely|Mit freundlichen Grüßen|Viele Grüße)[,!.]?\h*(?:\n|\z)/iu', $paragraph)) return null;
        }
        return $offsets;
    }

    private static function technicalSlotMatches(array $slots, string $body): array
    {
        preg_match_all('/(?=(\n[ \t]*\n))/', $body, $breaks, PREG_OFFSET_CAPTURE);
        $boundaries = [];
        foreach ($breaks[1] as [$separator, $offset]) $boundaries[$offset] = $offset + strlen($separator);
        $matches = [];
        foreach ($slots as $name => $slot) {
            if (!isset(self::TECHNICAL_SLOTS[$name]) || !is_bool($slot['required'] ?? null)
                || !is_array($slot['expected'] ?? null) || $slot['expected'] === []) {
                throw new \DomainException('Invalid technical slot audit data.');
            }
            foreach ($slot['expected'] as $index => $expected) {
                $bytes = $expected['bytes'] ?? null;
                $hash = $expected['sha256'] ?? null;
                if (!is_int($bytes) || $bytes < 1 || $bytes > EmailWritingProfileService::BLOCK_LENGTH * 4
                    || !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) {
                    throw new \DomainException('Invalid technical slot audit data.');
                }
                $matches[$name][$index] = [];
                foreach ($boundaries as $start) {
                    $end = $start + $bytes;
                    if (isset($boundaries[$end]) && hash_equals($hash, hash('sha256', substr($body, $start, $bytes)))) {
                        $matches[$name][$index][] = [$start, $end];
                    }
                }
            }
        }
        return $matches;
    }

    private static function technicalSlotPositions(string $body, array $matches, array $anchors): array
    {
        $starts = $ends = [];
        foreach ($matches as $name => $variants) {
            foreach ($variants as $ranges) {
                foreach ($ranges as [$start, $end]) {
                    $starts[$start][] = [$name, $end];
                    $ends[$end] = true;
                }
            }
        }
        $positions = [];
        foreach (array_keys($starts) as $start) {
            if (isset($ends[$start - 2])) continue;
            $end = $start - 2;
            $order = [];
            while (count($next = $starts[$end + 2] ?? []) === 1) {
                [$name, $end] = $next[0];
                $order[] = $name;
            }
            if ($order === []) continue;
            $left = substr($body, 0, $start - 2);
            $right = substr($body, $end + 2);
            $before = strrpos($left, "\n\n");
            $after = strpos($right, "\n\n");
            $position = ['before'=>hash('sha256', $before === false ? $left : substr($left, $before + 2)),
                'after'=>hash('sha256', $after === false ? $right : substr($right, 0, $after)), 'order'=>$order,
                'anchor_index'=>count(array_filter($anchors, static fn (int $offset): bool => $offset < $start))];
            foreach ($order as $name) $positions[$name][] = $position;
        }
        return $positions;
    }

    private static function openingQuotes(string $opening, ?string $language): string
    {
        return match ($language) {
            'de' => preg_replace('/"([^"\n]{1,200})"/u', '„$1“', $opening),
            'en' => preg_replace(['/"([^"\n]{1,200})"/u', '/„([^“\n]{1,200})“/u'], '“$1”', $opening),
            default => $opening,
        };
    }

}
