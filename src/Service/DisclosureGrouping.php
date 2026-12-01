<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Finding;
use App\Value\RegistrableDomain;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final class DisclosureGrouping
{
    private const PLATFORM_BLOCK_EXCLUSIONS = '~\b(?:zahlung[\p{L}-]*|bezahl[\p{L}-]*|payments?|check[ -]?out|kasse|'
        .'versand[\p{L}-]*|shipping|(?:web[- ]?)?hosting|paiements?|betal(?:ing|ning)\p{L}*|maksu\p{L}*|frakt|leverans)\b~iu';
    private const PLATFORM_SEGMENT_EXCLUSIONS = '~\b(?:reviews?|ratings?|bewertungen?|rezensionen?|analytics|tracking|widgets?|'
        .'cookies?|consent|einwilligung[\p{L}-]*)\b~iu';

    public function __construct(
        private readonly Connection $db,
        private readonly DisclosureStageGuard $guard,
        private readonly FindingAnalysisStore $analysis,
        private readonly ?PublishedContactPage $pages = null,
    ) {}

    public function scope(string $host, ?string $finding = null): array
    {
        $host = strtolower(rtrim($host, '.'));
        $identity = $this->guard->operator($host);
        $legalName = $identity['legalName'] ?? null;
        if ($legalName === null && $finding !== null && $this->platform($host) === null) $legalName = $this->researchedOperator($host, $finding);
        $normalized = \Normalizer::normalize(mb_strtolower($legalName ?? ''), \Normalizer::FORM_C);
        $name = trim((string)preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', (string)$normalized));
        $nameTokens = self::nameTokens($name);
        return [
            'host'=>$host, 'finding'=>$finding, 'domain'=>RegistrableDomain::forHost($host) ?? $host,
            'operator'=>$identity['operatorRef'] ?? null, 'operatorBasis'=>$identity['evidenceHash'] ?? null,
            'legalName'=>$legalName, 'name'=>$name, 'nameTokens'=>$nameTokens,
            // The Stage 2 contact plan revalidates its scope snapshots before applying changes.
            'mailbox'=>$nameTokens !== [] && $finding !== null ? $this->mailbox($finding) : null,
            'conflicting'=>($identity['scopeState'] ?? null) === 'hold_host_conflict',
        ];
    }

    private static function nameTokens(string $name): array
    {
        $words = preg_replace('/(?<!\S)(?:(?:ges ?|g ?g ?|g ?)?m ?b ?h|'
            .'e [gkv]|[bn] v|a s|s p a|s [al]|s r l|'
            .'ag|kg|kgaa|ug|ohg|gbr|ek|ev|eg|kör|aör|bv|nv|vof|bvba|sprl|srl|sa|sas|sarl|sàrl|ab|as|asa|aps|oy|oyj|'
            .'ltd|llc|inc|plc|se|spa|sl|'
            .'aktiengesellschaft|gesellschaft|mit|beschränkter|haftung|gemeinnützige|kommanditgesellschaft|auf|aktien|'
            .'offene|handelsgesellschaft|unternehmergesellschaft|haftungsbeschränkt|bürgerlichen|rechts|'
            .'eingetragene|eingetragener|eingetragenes|verein|kaufmann|kauffrau|genossenschaft|stiftung|'
            .'körperschaft|anstalt|öffentlichen|limited|liability|incorporated|corporation|company|public|'
            .'besloten|naamloze|vennootschap|onder|firma|aktiebolag|osakeyhtiö|anpartsselskab|aksjeselskap|'
            .'société|anonyme|à|responsabilité|limitée|sociedad|limitada|anónima|responsabilidad|'
            .'società|a|responsabilità|limitata|per|azioni|co|and|und|et|the|of|de|van|der|die|das|des)(?!\S)/u', ' ', $name);
        return preg_split('/ +/', trim($words), -1, PREG_SPLIT_NO_EMPTY);
    }

    private function researchedOperator(string $host, string $finding): ?string
    {
        $rows = $this->db->iterateAssociative("SELECT provider,result FROM contact_discovery WHERE finding_id=?
            AND provider IN ('security_txt','ai_web')
            AND json_extract(result,'$.status')='found'
            AND unixepoch(COALESCE(json_extract(result,'$.expires'),datetime(fetched_at,'+7 days')))>unixepoch()
            AND json_type(result,'$.metadata.reused_from') IS NULL
            AND (json_type(result,'$.metadata.operator')='text' OR json_type(result,'$.metadata.operators')='array')
            ORDER BY fetched_at DESC,rowid DESC", [$finding]);
        foreach ($rows as $row) {
            $result = json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR);
            if (($result['queried_domain'] ?? $host) !== $host) continue;
            if ($row['provider'] === 'security_txt' && isset($result['metadata']['operator'])
                && ($result['metadata']['local_page'] ?? null) === 'imprint' && PublishedContactPage::sitePage($result['source'] ?? '', $host)) return $result['metadata']['operator'];
            foreach ($result['metadata']['operators'] ?? [] as $operator) {
                if (($operator['type'] ?? null) !== 'imprint' || !PublishedContactPage::sitePage($operator['source'] ?? '', $host)) continue;
                return $operator['name'];
            }
        }
        return null;
    }

    public static function sameDomain(array $a, array $b): bool
    {
        return !$a['conflicting'] && !$b['conflicting'] && $a['domain'] === $b['domain']
            && !self::differentOperators($a, $b);
    }

    public static function differentOperators(array $a, array $b): bool
    {
        if ($a['operator'] !== null && $b['operator'] !== null) return $a['operator'] !== $b['operator'];
        return $a['name'] !== '' && $b['name'] !== '' && $a['name'] !== $b['name'];
    }

    public static function sameOperator(array $a, array $b): bool
    {
        if ($a['conflicting'] || $b['conflicting']) return false;
        if ($a['operator'] !== null && $b['operator'] !== null) return $a['operator'] === $b['operator'];
        if ($a['operatorBasis'] !== null && $a['operatorBasis'] === $b['operatorBasis']) return true;
        return $a['domain'] === $b['domain'] && $a['nameTokens'] !== [] && $a['name'] === $b['name'];
    }

    public function operatorHostProofs(array $references): array
    {
        foreach ($references as &$reference) {
            $reference += $this->db->fetchAssociative('SELECT source_url_or_local_ref AS source, quote_or_span_ref AS quote,
                source_hash AS hash, fetched_at AS fetched, expires_at AS expires FROM disclosure_evidence WHERE id=?',
                [$reference['evidenceRef']]) ?: [];
        }
        return $references;
    }

    public function signature(Finding $finding, array $components): ?string
    {
        $fields = $this->analysis->view($finding)['fields'] ?? [];
        $url = $this->db->fetchOne('SELECT COALESCE(poc_url,url) FROM finding WHERE id=?', [$finding->getId()]);
        if (!is_string($url)) return null;
        $parameters = $fields['parameter']['value'] ?? null;
        if ($parameters === null) {
            $query = parse_url($url, PHP_URL_QUERY);
            $parameters = [];
            foreach (explode('&', is_string($query) ? $query : '') as $pair) {
                $parameter = rawurldecode(explode('=', $pair, 2)[0]);
                if (FindingAnalysis::safeParameter($parameter)) $parameters[] = $parameter;
            }
        }
        $parameters = ReportRoundService::withCarryingParameters(['parameter'=>array_values(array_unique($parameters))], $url)['parameter'];
        if (count($parameters) !== 1) return null;
        $types = array_values(array_unique($components));
        sort($types, SORT_STRING);
        if ($types === []) return null;
        return ReportRoundCatalog::json([strtolower(rtrim($finding->getDomain()->getHostname(), '.')), $parameters[0], $types]);
    }

    /** Earlier confirmed evidence wins. Intake order provides a stable fallback for legacy cases. */
    public function evidenceOrder(string $finding): array
    {
        $dates = FindingAssessmentEvents::datesSql($this->db);
        $row = $this->db->fetchAssociative("SELECT {$dates['confirmed_at']} AS manual, {$dates['automatic_confirmed_at']} AS automatic,
            {$dates['cribrum_confirmed_at']} AS cribrum, f.assessed_at, COALESCE(f.submitted_at,f.created_at) AS intake, f.rowid AS intake_order
            FROM finding f WHERE f.id=?", [$finding]);
        $times = array_filter(array_map(static fn (?string $date): int|false => $date === null ? false : strtotime($date),
            array_slice(array_values($row), 0, 3)));
        $fallback = strtotime($row['assessed_at'] ?? $row['intake']) ?: PHP_INT_MAX;
        return [$times ? min($times) : $fallback, strtotime($row['intake']) ?: PHP_INT_MAX, (int)$row['intake_order'], $finding];
    }

    public function domainHosts(string $domain): array
    {
        return self::findDomainHosts($this->db, $domain);
    }

    private static function findDomainHosts(Connection $db, string $domain): array
    {
        return $db->fetchFirstColumn("SELECT hostname FROM domain WHERE hostname=?
            UNION SELECT hostname FROM domain WHERE hostname LIKE ?", [$domain, '%.'.$domain]);
    }

    public function platform(string $host): ?string
    {
        $host = strtolower(rtrim($host, '.'));
        $domain = RegistrableDomain::forHost($host);
        if ($domain === null) return null;
        return in_array($domain, self::configuredPlatforms($this->db), true) ? $domain : null;
    }

    private static function configuredPlatforms(Connection $db): array
    {
        $setting = $db->fetchOne("SELECT value FROM setting WHERE id='stages.platform_domains'");
        return SettingsService::parsePlatformDomains($setting === false || $setting === null
            ? SettingsService::DEFAULTS['stages.platform_domains'] : $setting) ?? [];
    }

    /** A known platform or a domain with at least three distinct tenant labels. */
    public function platformDomain(string $host): ?string
    {
        $status = self::platformStatus($this->db, [$host]);
        return $status['platform'] ?? $status['suspected'][0] ?? null;
    }

    public static function platformStatus(Connection $db, array $hosts): array
    {
        $configured = self::configuredPlatforms($db);
        $platforms = $suspected = [];
        $outsidePlatform = false;
        foreach (array_unique($hosts) as $host) {
            $host = strtolower(rtrim($host, '.'));
            $domain = RegistrableDomain::forHost($host);
            if (in_array($domain, $configured, true)) {
                $platforms[$domain] = true;
            } else {
                $outsidePlatform = true;
                if ($domain !== null && $host !== $domain) {
                    $suspected[$domain] ??= self::hasTenantPattern($domain, self::findDomainHosts($db, $domain));
                }
            }
        }
        $mixed = $platforms && ($outsidePlatform || count($platforms) > 1);
        $suspected = array_keys(array_filter($suspected));
        return ['platform'=>!$mixed ? array_key_first($platforms) : null, 'suspected'=>$suspected,
            'hold'=>$mixed ? 'platform_mixed_group' : ($suspected ? 'platform_suspected' : null)];
    }

    public static function boundPlatformStatus(Connection $db, array $hosts, array $details): array
    {
        $manual = $details['manualBundle']['platform'] ?? null;
        if ($manual === null) return self::platformStatus($db, $hosts);
        $hosts = array_unique(array_map(static fn (string $host): string => strtolower(rtrim($host, '.')), $hosts));
        $evidence = $details['manualBundle']['evidence'] ?? [];
        $proved = array_keys($evidence);
        $configured = array_intersect(self::configuredPlatforms($db), array_map(RegistrableDomain::forHost(...), $hosts));
        if (array_diff($hosts, $proved) || array_diff($proved, $hosts) || ($details['platform'] ?? null) !== $manual
            || array_diff($configured, [$manual])) {
            return ['platform'=>$manual, 'suspected'=>[], 'hold'=>'platform_mixed_group'];
        }
        $valid = self::hasPlatformEvidence($evidence, $manual)
            && self::manualPlatformMailbox($details['platformResearch'] ?? [], $manual) !== null;
        return ['platform'=>$manual, 'suspected'=>[], 'hold'=>$valid ? null : 'platform_contact_missing'];
    }

    /** Resolve the explicit contact and tenant citations outside the database transaction. */
    public function verifyManualPlatform(string $recipient, string $source, array $citations): array
    {
        $host = ContactSourceEvidence::host($source);
        $domain = $host === null ? null : RegistrableDomain::forHost($host);
        $source = $domain === null ? null : PublishedContactPage::sitePage($source, $domain);
        $mailHost = RecipientDomainCheck::domain($recipient);
        $invalidSource = 'Nenne eine gültige Plattform-Mailbox und ihre HTTPS-Kontaktseite, ihr Impressum oder ihre Disclosure-Seite. FAQ und AGB erfordern eine Adresse der Plattform-Domain.';
        if ($mailHost === null || $source === null || parse_url($source, PHP_URL_QUERY) !== null) {
            throw new \InvalidArgumentException($invalidSource);
        }
        $sourceType = PublishedContactPage::sourceType($source);
        $standardSource = in_array($sourceType, ['contact_page', 'imprint', 'disclosure'], true);
        if (!$standardSource && RegistrableDomain::forHost($mailHost) !== $domain) {
            throw new \InvalidArgumentException($invalidSource);
        }
        // Validate all URLs before fetching any of the citations.
        foreach ($citations as $member => $url) {
            $url = PublishedContactPage::sitePage($url, $member);
            if ($url === null || parse_url($url, PHP_URL_QUERY) !== null || PublishedContactPage::sourceType($url) === null) {
                throw new \InvalidArgumentException(sprintf('Der Plattformbeleg für %s muss auf der HTTPS-Startseite oder einer Kontakt-, Rechts- oder Betreiberseite dieses Hosts stehen.', $member));
            }
            $citations[$member] = $url;
        }
        $page = $this->pages?->read($source, followRedirects: false);
        if (!$standardSource) {
            $sourceType = self::manualPlatformPageType($source, $page['title'] ?? '');
            if ($sourceType === null) throw new \InvalidArgumentException($invalidSource);
        }
        $quote = self::platformMailboxQuote($page ?? [], $recipient, $mailHost, $domain, allowTextFallback: !$standardSource);
        if ($quote === null) {
            throw new \DomainException(sprintf('Auf %s fehlt ein sichtbarer Kontaktbeleg für %s.', $source, $recipient));
        }
        $contact = ['channel'=>'email', 'value'=>$recipient, 'source'=>$source, 'literal_quote'=>$quote];
        if (in_array($sourceType, ['imprint', 'contact_page'], true) && str_contains($quote, '∂')
            && RecipientEvidence::excerpt($quote, $recipient, stored: false) === null
            && PublishedContactPage::quoteContainsAddress($quote, $recipient, freshPage: true)) {
            $contact['masked_quote_verified'] = true;
        }
        $research = ['domain'=>$domain, 'source'=>$source, 'sourceChecked'=>true, 'status'=>'found',
            'contacts'=>[$contact],
            'metadata'=>['local_page'=>$sourceType, 'contact_language'=>$page['language'],
                'operator'=>$page['operator'] ?? $domain]];
        if (!$standardSource) $research['source_type'] = $sourceType;
        $evidence = [];
        $operatorImprint = null;
        foreach ($citations as $member => $url) {
            $memberPage = $this->pages?->read($url, followRedirects: false, preserveBlockBreaks: true) ?? [];
            $proof = self::platformAttribution($memberPage, $domain);
            if ($proof === null && PublishedContactPage::sourceType($url) === 'imprint' && !empty($memberPage['operatorBlocks'])) {
                $operatorImprint ??= $this->platformImprint($source, $page);
                $proof = self::imprintAttribution($memberPage['operatorBlocks'], $operatorImprint);
            }
            if ($proof === null) {
                throw new \DomainException(sprintf('Auf %s fehlt ein sichtbarer Plattformbeleg für %s.', $url, $member));
            }
            $evidence[$member] = ['type'=>'platform', 'source'=>$url] + $proof;
        }
        return compact('domain', 'research', 'evidence');
    }

    private function platformImprint(string $source, array $page): array
    {
        if (PublishedContactPage::sourceType($source) === 'imprint') {
            return isset($page['imprintCompany']) ? ['source'=>$source] + $page['imprintCompany'] : [];
        }
        $host = ContactSourceEvidence::host($source);
        $home = $this->pages?->read('https://'.$host.'/', followRedirects: false);
        $links = array_filter($page['links'] + ($home['links'] ?? []), static fn (string $type): bool => $type === 'imprint');
        foreach (PublishedContactPage::fallbackPaths($host) as $path) {
            $url = 'https://'.$host.'/'.$path;
            if (PublishedContactPage::sourceType($url) === 'imprint') $links[$url] = 'imprint';
        }
        foreach (array_slice(array_keys($links), 0, 8) as $url) {
            $imprint = $this->pages?->read($url, followRedirects: false);
            if (isset($imprint['imprintCompany'])) return ['source'=>$url] + $imprint['imprintCompany'];
        }
        return [];
    }

    private static function imprintAttribution(array $blocks, array $imprint): ?array
    {
        if (!$imprint) return null;
        $key = PublishedContactPage::companyNameKey($imprint['name']);
        foreach ($blocks as $block) {
            if (PublishedContactPage::companyNameKey($block['name']) !== $key) return null;
        }
        return ['quote'=>$blocks[0]['quote'], 'excerpt'=>$blocks[0]['quote'], 'name'=>$imprint['name'],
            'operatorImprint'=>$imprint + ['memberName'=>$blocks[0]['name']]];
    }

    private static function manualPlatformPageType(string $url, string $title): ?string
    {
        $path = rtrim(rawurldecode((string) parse_url($url, PHP_URL_PATH)), '/');
        $leaf = basename($path);
        if (preg_match('/^index\.(?:php|html?)$/iD', $leaf)) $leaf = basename(dirname($path));
        foreach ([$leaf, $title] as $label) {
            if (preg_match('/(?<![\p{L}\p{N}])(?:faqs?|vanliga[\s_-]+fr[aå]gor|fragen|questions)(?![\p{L}\p{N}])/iu', $label)) return 'faq';
            if (preg_match('/(?<![\p{L}\p{N}])(?:villkor|terms|agb|conditions|gesch(?:ä|ae)ftsbedingungen)(?![\p{L}\p{N}])/iu', $label)) return 'terms';
        }
        return null;
    }

    private static function platformMailboxQuote(array $page, string $recipient, string $mailHost, string $domain, bool $allowTextFallback): ?string
    {
        $ownDomain = $mailHost === $domain || str_ends_with($mailHost, '.'.$domain);
        $roles = 'contact(?: details)?|support(?: team| contact)?|(?:technical|tech|customer) support|(?:technical|tech) contact|security(?: contact)?|'
            .'(?:responsible |vulnerability )?disclosure|report a vulnerability|kontakt|technischer (?:support|kontakt|ansprechpartner)|'
            .'kundensupport|kundenservice|klantenservice';
        $labels = '(?:platform(?: operator)?|website(?: operator)?|shop|our|unser(?:e|er)?)\s+(?:'.$roles.')'
            .'|platform(?: operator| provider)?|contact us|kontaktieren sie uns|neem contact met ons op|plattform(?:betreiber|anbieter|[- ]support|[- ]kontakt)';
        if ($ownDomain) $labels .= '|'.$roles.'|e-?mail(?: address|adresse)?';
        [$local, $host] = explode('@', $recipient, 2) + [1 => ''];
        // Published addresses may replace @ with ∂ against harvesting ("info∂example.org").
        $address = preg_quote($local, '~').'\s*(?:@|∂)\s*'.preg_quote($host, '~').'\s*[.!]?'
            // Imprint lines often continue with the site address: "E-Mail: info@example.org www.example.org".
            .'(?:\s+(?:https?://)?(?:www\.)?'.preg_quote($domain, '~').'/?)?';
        $contact = '~^(?:'.$labels.')\s*(?:[:–-]\s*|\s+)(?:(?:contact|kontakt|e-?mail(?: address|adresse)?)\s*:\s*)?'.$address.'$~iuD';
        $linkedContact = '~^for (?:'.$labels.')(?:\s*,\s*|\s+)(?:e-?mail|contact us at|write to)\s+'.$address.'$~iuD';
        $unrelated = '~\b(?:arbitration|(?:dispute|complaints?) (?:resolution|board)|ombuds\p{L}*|'
            .'(?:verbraucher)?schlichtung\p{L}*|streitbeilegung\p{L}*|geschillencommissie|'
            .'third[- ]part(?:y|ies)|external (?:contact|support|services?)|partners?|'
            .'aufsichtsbehörde|datenschutzbeauftragt\p{L}*|data protection officer|'
            .'credits?|web[- ]?design|design(?:ed)? by|webagentur|bildnachweis)\b~iu';
        $mailbox = strtolower($recipient);
        $best = null;
        $masked = null;
        foreach ($page['blocks'] ?? [] as $block) {
            if (RecipientEvidence::excerpt($block, $recipient, stored: false) === null
                && !PublishedContactPage::quoteContainsAddress($block, $recipient, freshPage: true)) continue;
            $context = trim($page['blockContexts'][$block] ?? $block);
            $headings = implode(' ', $page['blockHeadings'][$block] ?? []);
            if (preg_match($unrelated, $headings.' '.str_ireplace($recipient, '', $context))
                || PublishedContactPage::credited($context, $recipient, $domain)) continue;
            $quote = match (true) {
                preg_match($contact, $context) === 1 => $context,
                preg_match($contact, $block) === 1 => $block,
                isset($page['blockMailto'][$block][$mailbox]) && preg_match($linkedContact, $block) => $block,
                default => null,
            };
            if ($quote === null) continue;
            if (RecipientEvidence::excerpt($quote, $recipient, stored: false) === null) {
                if ($masked === null && str_contains($quote, '∂')
                    && PublishedContactPage::quoteContainsAddress($quote, $recipient, freshPage: true)) $masked = $quote;
                continue;
            }
            $role = self::platformRecipientRole($quote, $recipient);
            if ($role === 'technical') return $quote;
            $withHeadings = trim($headings.' '.$quote);
            if ($headings !== '' && self::platformRecipientRole($withHeadings, $recipient) === 'technical') return $withHeadings;
            if ($best === null || $role === 'provider') $best = $quote;
        }
        return $best ?? ($allowTextFallback ? RecipientEvidence::excerpt($page['text'] ?? null, $recipient, stored: false) : null) ?? $masked;
    }

    private static function platformAttribution(array $page, string $domain): ?array
    {
        foreach ($page['blocks'] ?? [] as $quote) {
            $headings = implode(' ', $page['blockHeadings'][$quote] ?? []);
            $context = $page['blockContexts'][$quote] ?? '';
            if (preg_match(self::PLATFORM_BLOCK_EXCLUSIONS, $headings.' '.$context.' '.$quote)) continue;
            $contexts = self::platformSegments($context);
            foreach (self::platformAttributionCandidates($quote) as [$name, $segment, $sentence, $nameStart]) {
                if (preg_match(self::PLATFORM_SEGMENT_EXCLUSIONS, $segment)) continue;
                // An inline span can also be a block. Check the segment it belongs to in the parent paragraph.
                foreach ($contexts as $contextSegment) {
                    if (str_contains($contextSegment, $sentence) && preg_match(self::PLATFORM_SEGMENT_EXCLUSIONS, $contextSegment)) continue 2;
                }
                $proof = ['quote'=>preg_replace('/\s+/u', ' ', $quote), 'excerpt'=>$sentence]
                    + (!empty($page['footerBlocks'][$quote]) ? ['footer'=>true] : []);
                if (preg_match('~^(?:www\.)?('.preg_quote($domain, '~').')[.!]?$~iuD', $name, $match)) {
                    return $proof + ['name'=>explode('.', $match[1], 2)[0]];
                }
                foreach ($page['blockSegments'][$quote][$segment] ?? [] as [$link, $label, $labelStart]) {
                    if ($labelStart >= $nameStart && $labelStart + strlen($label) <= $nameStart + strlen($name)
                        && in_array($link, [$domain, 'www.'.$domain], true) && rtrim($name, ' .!') === rtrim($label, ' .!')) {
                        return $proof + ['linkedHost'=>$link, 'name'=>rtrim($label, '.!'), 'operatorLinkVerified'=>true];
                    }
                }
            }
        }
        return null;
    }

    private static function platformSegments(string $text): array
    {
        return preg_split('~\s*(?:\||·|•|\R)\s*~u', $text) ?: [];
    }

    private static function platformAttributionCandidates(string $quote): \Generator
    {
        $site = '(?:website|webseite|site|shop|webshop|online store|onlineshop|hemsidan|hemsida|webbplatsen|webbplats|sajten|sidan|nettsiden|nettstedet|hjemmesiden|webstedet)';
        $platform = '(?:cms|platform|plattform)';
        $sitePrefix = '(?:(?:this|the|our|deze|die|diese[rs]?|unsere[sr]?|denna|denne|dette) )?(?:'.$site.'|'.$platform.')\s+(?:(?:is|wird|wordt|är|er|blir)\s+)?';
        $attribution = '~^(?:RSS\s+)?(?<excerpt>(?:'.$sitePrefix.'(?:technical (?:support|contact) (?:provided )?by'
            .'|technischer (?:support|ansprechpartner) (?:von|durch)|technische ondersteuning door)'
            .'|technical (?:support|contact) for (?:this |the )?(?:'.$site.'|'.$platform.') (?:provided )?by'
            .'|'.$sitePrefix.'(?:powered|provided) by'
            .'|'.$sitePrefix.'(?:(?:operated|run|maintained) by|betrieben (?:von|durch)|beheerd door|'
            .'(?:tillhandahålls|drivs|levereras|leveres|levert|driftes|drives|tilbydes|leveret|stilles til rådighed) a[vf])'
            .'|(?:'.$site.'\s+)?'.$platform.'(?:\s+(?:(?:provided|operated) by|von|durch|van|door))?)'
            .'\s*(?:[:–-]\s*|\s+)(?<name>.+))$~iuD';
        // Footers can join several items in one block, for example "Sitemap | RSS Hemsidan tillhandahålls av …".
        foreach (self::platformSegments($quote) as $segment) {
            $segment = trim(preg_replace('/\s+/u', ' ', $segment));
            foreach (preg_split('~(?<=[.!?])\s+~u', $segment, -1, PREG_SPLIT_OFFSET_CAPTURE) as [$sentence, $offset]) {
                if (preg_match($attribution, $sentence, $match, PREG_OFFSET_CAPTURE)) {
                    yield [$match['name'][0], $segment, $match['excerpt'][0], $offset + $match['name'][1]];
                }
            }
        }
    }

    public static function platformBundleProof(array $proofs, string $domain): ?array
    {
        $footers = array_filter($proofs, static fn (array $proof): bool => !empty($proof['footer']));
        foreach ($footers + $proofs as $proof) {
            $validated = self::storedPlatformProof($proof, $domain);
            if ($validated !== null) return $validated;
        }
        return null;
    }

    private static function storedPlatformProof(array $proof, string $domain): ?array
    {
        if (isset($proof['operatorImprint'])) {
            $imprint = $proof['operatorImprint'];
            // New name proofs record the already checked imprint as well as the member's published spelling.
            if (!is_string($imprint['name'] ?? null) || !is_string($imprint['memberName'] ?? null)
                || !isset($proof['excerpt'], $imprint['quote']) || ($proof['name'] ?? null) !== $imprint['name']
                || PublishedContactPage::sitePage($imprint['source'] ?? null, $domain) === null) return null;
            $name = PublishedContactPage::companyNameKey($imprint['name']);
            return $name !== null && $name === PublishedContactPage::companyNameKey($imprint['memberName']) ? $proof : null;
        }
        if (isset($proof['linkedHost'])) {
            // A stored label and quote cannot locate the original anchor in the DOM.
            return ($proof['operatorLinkVerified'] ?? null) === true && isset($proof['excerpt'], $proof['name'])
                && in_array($proof['linkedHost'], [$domain, 'www.'.$domain], true) ? $proof : null;
        }
        $quote = $proof['excerpt'] ?? $proof['quote'] ?? null;
        $parsed = is_string($quote) ? self::platformAttribution(['blocks'=>[$quote]], $domain) : null;
        return $parsed === null ? null : $proof + $parsed;
    }

    private static function hasPlatformEvidence(array $proofs, string $domain): bool
    {
        if (!$proofs) return false;
        foreach ($proofs as $proof) {
            if (!is_array($proof) || self::storedPlatformProof($proof, $domain) === null) return false;
        }
        return true;
    }

    private static function platformRecipientRole(string $quote, string $address): ?string
    {
        if ($address === '') return null;
        $role = null;
        foreach (preg_split('/(?<=[.!?])\s+/u', $quote) as $sentence) {
            if (RecipientEvidence::excerpt($sentence, $address, stored: false) === null) continue;
            $label = str_ireplace($address, '', $sentence);
            if (preg_match('/\b(?:[\p{L}-]*support|technical|tech[- ]contact|technisch\p{L}*|kundenservice|klantenservice|teknisk\p{L}*|kundservice)\b/iu', $label)) {
                return 'technical';
            }
            if (preg_match('/^(?:for )?(?:platform(?: (?:operator|provider|contact|security(?: contact)?))?'
                .'|plattform(?:betreiber|anbieter|[- ]kontakt)?)(?:[\s,:–-]+(?:contact|kontakt|e-?mail(?: address|adresse)?))?[\s,:–-]*[.!]?$/iuD', trim($label))) {
                $role = 'provider';
            }
        }
        return $role;
    }

    private static function manualPlatformMailbox(array $lookup, string $domain): ?string
    {
        $source = $lookup['source'] ?? null;
        $contact = $lookup['contacts'][0] ?? [];
        $address = $contact['value'] ?? '';
        if (($lookup['domain'] ?? null) !== $domain || ($lookup['sourceChecked'] ?? false) !== true
            || !isset($lookup['expires']) || !ContactRouteService::suggestionCurrent($lookup)
            || PublishedContactPage::sitePage($source, $domain) === null || ($contact['channel'] ?? null) !== 'email'
            || !is_string($address) || RecipientDomainCheck::domain($address) === null
            || RecipientEvidence::manualPlatformQuote($contact, $address) === null) return null;
        return $address;
    }

    public static function caseHosts(Connection $db, array $cases): array
    {
        return $db->fetchFirstColumn('SELECT d.hostname FROM finding f JOIN domain d ON d.id=f.domain_id WHERE f.id IN (?)',
            [$cases], [ArrayParameterType::STRING]);
    }

    private static function hasTenantPattern(string $domain, array $hosts): bool
    {
        $labels = [];
        foreach ($hosts as $candidate) {
            if (!str_ends_with($candidate, '.'.$domain)) continue;
            $prefix = substr($candidate, 0, -strlen($domain)-1);
            $label = substr(strrchr('.'.$prefix, '.'), 1);
            if (in_array($label, ['www','m','dev','staging','test','preview','demo','img','cdn','shop'], true)
                || preg_match('/^[a-z]{2,3}(?:-[a-z]{2})?$/D', $label) && self::languageLabel($label)) continue;
            $labels[$label] = true;
            if (count($labels) >= 3) return true;
        }
        return false;
    }

    private static function languageLabel(string $label): bool
    {
        $language = explode('-', $label, 2)[0];
        return \Locale::getDisplayLanguage($language, 'en') !== $language;
    }

    public static function domainResearchSource(array $result, string $domain): bool
    {
        $source = $result['source'] ?? '';
        return is_string($source) && parse_url($source, PHP_URL_SCHEME) === 'https'
            && in_array(ContactSourceEvidence::host($source), [$domain, 'www.'.$domain], true)
            && (in_array(parse_url($source, PHP_URL_PATH), ['/.well-known/security.txt','/security.txt'], true)
                || ($result['metadata']['local_page'] ?? null) === 'imprint');
    }

    public function platformContact(array $run): ?array
    {
        $domain = $run['details']['platform'] ?? null;
        $lookup = $run['details']['platformResearch'] ?? [];
        if ($domain !== null && ($run['details']['manualBundle']['platform'] ?? null) === $domain) {
            if (!self::hasPlatformEvidence($run['details']['manualBundle']['evidence'] ?? [], $domain)) return null;
            $address = self::manualPlatformMailbox($lookup, $domain);
            if ($address === null) return null;
            return ['domain'=>$domain, 'source'=>$lookup['source'], 'operator'=>$lookup['metadata']['operator'],
                'destination'=>$address, 'revision'=>hash('sha256', ReportRoundCatalog::json($lookup))];
        }
        if ($domain === null || ($lookup['domain'] ?? null) !== $domain
            || ($lookup['sourceChecked'] ?? false) !== true || !ContactRouteService::suggestionCurrent($lookup)) return null;
        $source = $lookup['source'] ?? '';
        $redirectedFrom = $lookup['metadata']['redirected_from'] ?? '';
        if (!is_string($source)) return null;
        if (!self::domainResearchSource($lookup, $domain)
            && (!self::domainResearchSource(['source'=>$redirectedFrom], $domain)
                || SecurityTxtProvider::crossSiteSecurityTxt($source, $domain) !== $source)) return null;
        $imprint = ($lookup['metadata']['local_page'] ?? null) === 'imprint';
        foreach ($lookup['contacts'] ?? [] as $contact) {
            if (($contact['channel'] ?? null) !== 'email') continue;
            $address = preg_replace('/^mailto:/i', '', $contact['value'] ?? '');
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) continue;
            $host = strtolower(substr(strrchr($address, '@'), 1));
            if (str_ends_with($host, '.'.$domain)) continue;
            if ($imprint && ($host !== $domain || ContactSelection::roleMailbox($address))) continue;
            $name = $lookup['metadata']['operator'] ?? $this->scope($domain)['legalName'] ?? $domain;
            $name = preg_replace('/[\x00-\x1f\x7f]/u', '', $name) ?: $domain;
            return ['domain'=>$domain, 'source'=>$lookup['source'], 'operator'=>$name,
                'destination'=>$address, 'revision'=>hash('sha256', ReportRoundCatalog::json([$address,$lookup,$name]))];
        }
        return null;
    }

    public function reportGrouping(string $runId, Finding $finding, array $members): array
    {
        $row = $this->db->fetchAssociative('SELECT finding_id,details,state,reason FROM disclosure_stage_run WHERE id=?', [$runId]);
        if (!$row || $row['finding_id'] !== $finding->getId()
            || in_array($row['reason'], DisclosureStageGuard::CLOSED_REASONS, true)) {
            throw new \DomainException('Disclosure bundle changed.');
        }
        $run = ['details'=>json_decode($row['details'], true, flags: JSON_THROW_ON_ERROR)];
        if ($members !== array_keys($run['details']['members'] ?? [])) throw new \DomainException('Disclosure bundle changed.');
        $cases = $this->db->fetchAllAssociative('SELECT d.hostname, COALESCE(f.poc_url, f.url) AS poc
            FROM finding f JOIN domain d ON d.id=f.domain_id WHERE f.id IN (?)',
            [[$finding->getId(), ...$members]], [ArrayParameterType::STRING]);
        $hosts = array_column($cases, 'hostname');
        if (count($hosts) !== count($members) + 1) throw new \DomainException('Platform membership changed.');
        $status = self::boundPlatformStatus($this->db, $hosts, $run['details']);
        if ($status['hold'] !== null) throw new \DomainException($status['hold']);
        if ($status['platform'] !== ($run['details']['platform'] ?? null)) throw new \DomainException('Platform membership changed.');
        $result = ['evidenceLead'=>$run['details']['evidenceLead'] ?? null];
        if (isset($run['details']['platform'])) {
            foreach ($cases as $case) self::requirePlatformPocHost($case['poc'], $case['hostname']);
            $contact = $this->platformContact($run);
            if ($contact === null) throw new \DomainException('Platform contact is unavailable.');
            $result['platformContact'] = $contact;
            $result['platformBundle'] = [
                'evidence'=>$run['details']['manualBundle']['evidence'] ?? [],
                'contactSourceType'=>$run['details']['platformResearch']['source_type'] ?? ContactOrigin::type($contact['source']),
                'recipientQuote'=>RecipientEvidence::platform($run['details'], $contact['destination'], $contact['source'])['quote'] ?? '',
            ];
            if (isset($run['details']['manualBundle']['bundleNote'])) {
                $result['bundleNote'] = $run['details']['manualBundle']['bundleNote'];
            }
        } elseif (isset($run['details']['manualBundle'])) {
            $result['manualBundle'] = $run['details']['manualBundle'];
        }
        if (isset($run['details']['manualBundle']['bundleSequence'])) {
            $result['bundleSequence'] = $run['details']['manualBundle']['bundleSequence'];
        }
        return $result;
    }

    public static function requirePlatformPocHost(string $poc, string $host): void
    {
        $host = strtolower(rtrim($host, '.'));
        $wwwVariant = str_starts_with($host, 'www.') ? substr($host, 4) : 'www.'.$host;
        // Validate the authority alone. The stored path and query stay byte-for-byte as recorded.
        $pocHost = preg_match('~\Ahttps?://[^/?#]+~i', $poc, $authority)
            ? ContactSourceEvidence::host(strtolower($authority[0])) : null;
        if ($pocHost !== $host && $pocHost !== $wwwVariant) {
            throw new EmailPreparationException('platform_poc_host_mismatch', 'A platform member’s stored PoC URL does not match its verified host.');
        }
    }

    public function manualMemberContactCurrent(Finding $lead, Finding $member, string $destination, array $proof): bool
    {
        if ($proof['type'] === 'operator') {
            foreach ([$lead, $member] as $case) {
                $operator = $this->guard->operator($case->getDomain()->getHostname());
                if (($operator['evidenceHash'] ?? null) !== $proof['hash']) return false;
            }
            return true;
        }
        foreach (['lead'=>$lead, 'member'=>$member] as $role => $case) {
            $route = $this->db->fetchAssociative('SELECT channel, destination, revision, provenance FROM finding_contact_route WHERE finding_id=?',
                [$case->getId()]);
            if (($route['channel'] ?? null) !== 'email' || strcasecmp($route['destination'], $destination) !== 0
                || strcasecmp($proof[$role]['destination'], $destination) !== 0) return false;
            $route['provenance'] = json_decode($route['provenance'], true, flags: JSON_THROW_ON_ERROR);
            $current = $this->publishedMailbox($case, $destination, $route, $proof[$role]['attempt']);
            if (($current['hash'] ?? null) !== $proof[$role]['hash']) return false;
        }
        return true;
    }

    public function mailbox(string $finding): ?string
    {
        $address = $this->db->fetchOne("SELECT destination FROM finding_contact_route WHERE finding_id=? AND channel='email'", [$finding]);
        return is_string($address) ? strtolower($address) : null;
    }

    /** Independently published address for this exact case, backed by a current local contact result. */
    public function publishedMailbox(Finding $finding, string $destination, ?array $route, ?string $attempt = null): ?array
    {
        if ($route !== null && strcasecmp($route['destination'], $destination) !== 0) return null;
        $host = strtolower(rtrim($finding->getDomain()->getHostname(), '.'));
        $rows = $this->db->iterateAssociative("SELECT id,provider,result,fetched_at FROM contact_discovery
            WHERE finding_id=? AND provider IN ('security_txt','ai_web')
            AND json_extract(result,'$.status')='found' AND json_type(result,'$.metadata.reused_from') IS NULL
            AND (? IS NULL OR id=?) ORDER BY id IS ? DESC,fetched_at DESC,rowid DESC",
            [$finding->getId(), $attempt, $attempt, $route['provenance']['attempt_id'] ?? null]);
        foreach ($rows as $row) {
            $result = json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR);
            $result['expires'] ??= (new \DateTimeImmutable($row['fetched_at']))->modify('+7 days')->format(DATE_ATOM);
            if (!ContactRouteService::suggestionCurrent($result) || ($result['queried_domain'] ?? $host) !== $host
                || (($row['provider'] === 'ai_web' || isset($result['case_binding']))
                    && !ContactDiscoveryService::bindingCurrent($this->db, $finding, $result))) continue;
            $proof = $this->publishedMailboxProof($destination, $route, $host, $row, $result);
            if ($proof !== null) return $proof;
        }
        return null;
    }

    /** Check the publication itself after the caller has validated the research binding and freshness. */
    public function publishedMailboxProof(string $destination, ?array $route, string $host, array $row, array $result): ?array
    {
        if ($route !== null && strcasecmp($route['destination'], $destination) !== 0) return null;
        foreach ($result['contacts'] ?? [] as $index => $contact) {
            if (($contact['channel'] ?? null) !== 'email' || !is_string($contact['value'] ?? null)
                || strcasecmp(preg_replace('/^mailto:/i', '', $contact['value']), $destination) !== 0) continue;
            if ($row['provider'] === 'ai_web') {
                $source = $contact['ai_web']['source'] ?? null;
                if (!ContactSourceEvidence::webMailbox($contact, $destination, $host)) continue;
            } else {
                $source = $result['source'] ?? null;
                if (PublishedContactPage::sitePage($source, $host) === null
                    || (!in_array($result['metadata']['local_page'] ?? null, ['imprint','contact','contact_page'], true)
                        && !in_array(parse_url($source, PHP_URL_PATH), ['/security.txt','/.well-known/security.txt'], true))) continue;
            }
            return ['destination'=>$destination, 'source'=>$source, 'attempt'=>$row['id'], 'index'=>$index, 'revision'=>$route['revision'] ?? null,
                'hash'=>hash('sha256', $row['result']), 'expires'=>$result['expires']];
        }
        return null;
    }

    public function reuseResearch(Finding $finding, array $binding, string $provider, ?string $webRevision): ?string
    {
        $scope = $this->scope($binding['domain'], $finding->getId());
        if ($this->platformDomain($scope['host']) !== null) return null;
        $rows = $this->db->fetchAllAssociative("SELECT j.id,j.hostname,j.finding_id,d.result,d.fetched_at
            FROM contact_research_job j JOIN contact_discovery d ON d.id=j.id
            WHERE j.provider=? AND (j.hostname=? OR j.hostname LIKE ?) AND j.state='completed'
            AND (j.web_revision IS ? OR ? IS NULL) AND json_extract(d.result,'$.status') = 'found'
            AND json_type(d.result,'$.metadata.reused_from') IS NULL
            AND unixepoch(COALESCE(json_extract(d.result,'$.expires'),datetime(d.fetched_at,'+7 days')))>unixepoch()
            ORDER BY d.fetched_at DESC,d.rowid DESC",
            [$provider,$scope['domain'],'%.'.$scope['domain'],$webRevision,$webRevision]);
        foreach ($rows as $row) {
            if (!self::sameDomain($scope, $this->scope($row['hostname'], $row['finding_id']))) continue;
            $result = json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR);
            if (!self::domainResearchSource($result, $scope['domain'])) continue;
            $result['expires'] ??= (new \DateTimeImmutable($row['fetched_at']))->modify('+7 days')->format(DATE_ATOM);
            $result['binding_domain'] = $binding['domain'];
            $result['case_binding'] = $binding['fingerprint'];
            $result['metadata']['reused_from'] ??= $row['id'];
            $id = (string)Uuid::v7();
            $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
            $this->db->insert('contact_research_job', [
                'id'=>$id,'finding_id'=>$finding->getId(),'provider'=>$provider,'hostname'=>$binding['domain'],
                'case_binding'=>$binding['fingerprint'],'state'=>'completed','consent'=>0,'worklist_only'=>1,
                'web_revision'=>$webRevision,'created_at'=>$now,
            ]);
            $this->db->insert('contact_discovery', [
                'id'=>$id,'finding_id'=>$finding->getId(),'provider'=>$provider,'result'=>ReportRoundCatalog::json($result),
                'fetched_at'=>$row['fetched_at'],
            ]);
            return $id;
        }
        return null;
    }

    public function sent(array $run, ?array $bundleCases = null): bool
    {
        if (in_array($run['reason'], ['draft_sent','operator_contacted'], true)) return true;
        $cases = $bundleCases ?? [$run['finding_id'], ...array_keys($run['details']['members'] ?? [])];
        foreach ($cases as $id) {
            if ($this->db->fetchOne("SELECT 1 FROM finding f WHERE f.id=? AND (f.contacted_at IS NOT NULL OR f.reported_at IS NOT NULL
                OR f.notified_owner_at IS NOT NULL OR f.status IN ('contacted','reported')
                OR EXISTS (SELECT 1 FROM disclosure_activity a WHERE a.finding_id=f.id AND a.activity='reported'))", [$id])) return true;
            if (GmailDraftTracking::available($this->db) && $this->db->fetchOne(
                "SELECT 1 FROM gmail_draft_follow_up WHERE finding_id=? AND (status='sent' OR sent_at IS NOT NULL OR sent_message_id IS NOT NULL)", [$id])) return true;
        }
        if (!GmailReceiptSync::available($this->db)) return false;
        $sent = GmailReceiptSync::SENT_SQL;
        return (bool)$this->db->fetchOne("SELECT 1 FROM gmail_sync_receipt g WHERE $sent
            AND (g.finding_id IN (:cases) OR EXISTS (SELECT 1 FROM gmail_draft_attempt a WHERE a.finding_id IN (:cases)
                AND a.account=g.account AND (a.draft_id=g.draft_id OR a.message_id=g.message_id))) LIMIT 1",
            ['cases'=>$cases], ['cases'=>ArrayParameterType::STRING]);
    }
}
