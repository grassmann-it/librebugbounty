<?php

declare(strict_types=1);

namespace App\Service;

use App\Value\RegistrableDomain;

/** Guards only the name in the salutation selected by the existing renderer. */
final class SalutationName
{
    public const GMBH_KG_SUFFIX = '\s*&\s*Co\.?\s*KG';
    public const COMPANY_CONTINUATION = 'Betriebs?|Betriebsgesellschaft|Verwaltungs?|Verwaltungsgesellschaft|Holding|Services?|'
        .'Management|Dienstleistungs(?:gesellschaft|en)?|Beteiligungs(?:gesellschaft)?|Besitz(?:gesellschaft)?';
    public const OPERATOR_LABEL = 'Herausgeber(?:in)?|Medieninhaber(?:in)?|(?:Dienste)?Anbieter(?:in)?|Betreiber(?:in|gesellschaft)?'
        .'|Verantwortlich(?:e[rs]?(?:\h+Stelle)?)?|Kontakt|Impressum|(?:Ober)?bürgermeister(?:in)?|Vorstand';
    private const FEMININE = 'Gesellschaft|Stiftung|Genossenschaft|Gemeinde|Stadt|Schule|Akademie|Universität|Hochschule|Bibliothek|Klinik|Kammer|Kirche|Bank';
    private const ADJECTIVE = '(?:alt|älter|jung|neu|groß|klein|rot|grün|blau|weiß|schwarz|deutsch|international|frei|privat|[\p{L}-]+(?:isch|lich|ig|ell|iv))(?:e|er|es)';
    private const LEGAL_FORM = 'g?GmbH(?:\h*&\h*Co\.\h*KG)?|Ges\.\h?m\.\h?b\.\h?H\.|GesmbH|mbH|AG|UG(?:\h*\(haftungsbeschränkt\))?|KG|OHG|eG|GbR|SE|e\.\h?V\.|B\.?V\.?|N\.V\.|AB|ApS|A\/S|AS|ASA|Oy|Oyj|Ltd\.?|Limited|Inc\.?|LLC|SA|S\.A\.|SAS|S\.L\.|SARL|Sàrl|SRL|S\.r\.l\.';
    private const GUARDED_LEGAL_FORM = 'g?GmbH'.self::GMBH_KG_SUFFIX.'|'.self::LEGAL_FORM;
    private const COMPANY_QUALIFIER = self::COMPANY_CONTINUATION.'|Betriebe|Holdings|Groups?|Gruppen?|Unternehmensgruppe|Company|Companies'
        .'|International|Global|Logistik|Logistics|(?:&\h*)?Co\.?|the|and|und';
    private const NAVIGATION = 'home(?:\h?page|pagina)?|start(?:seite|pagina|sida)?|accueil|contact(?:\h+us)?|kontakt|contatti|reviews?|bewertungen|adverteren|advertise|(?:platform\h+)?(?:navigation|menu)|impressum|imprint|login|privacy|datenschutz|about\h+us|over\h+ons';
    private const BUSINESS_CATEGORY = '(?:[\p{L}-]*agentur|agenzia|agence|agencia|agency|akademie|academy|académie|accademia|academia|marketing)';

    public function __construct(private readonly string $host, private readonly ?string $source,
        private readonly string $pagePath, private readonly bool $de, private readonly bool $polish = true,
        private readonly bool $guardJunkNames = false, private readonly bool $preferSiteForFreemail = false,
        private readonly bool $guardOperatorNames = false) {}

    public static function isOperatorLabel(?string $name): bool
    {
        return $name !== null && preg_match('/\A\s*(?:(?:der|die|das)\h+)?(?:'.self::OPERATOR_LABEL.')\s*[:.!]?\s*\z/iu', $name) === 1;
    }

    public static function hasIncompleteCompanyForm(string $text): bool
    {
        return preg_match('/\bg?GmbH(?=\s*&)(?!'.self::GMBH_KG_SUFFIX.'(?![\p{L}\p{N}]))/iu', $text) === 1;
    }

    public static function distinctiveLegalName(?string $name, ?bool &$unclear = null): ?string
    {
        if ($name === null) return null;
        $normalized = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $stem = preg_replace('/(?:\A|,?\h+)(?:'.self::GUARDED_LEGAL_FORM.'|ry|KöR|AöR|Stiftung|'.EmailWritingBlocks::SOLE_TRADER_SUFFIX.')\z/iu',
            '', $normalized);
        if (!self::hasDistinctiveCompanyWord($stem ?? '')) {
            $unclear = true;
            return null;
        }
        return $name;
    }

    public static function hasDistinctiveCompanyWord(string $stem): bool
    {
        static $qualifiers;
        if ($qualifiers === null) {
            $regions = ['APAC', 'Benelux', 'DACH', 'EEA', 'EMEA', 'EU', 'LATAM', 'Nordic', 'Nordics', 'North America',
                'Scandinavia', 'Skandinavien', 'USA', 'U.S.', 'U.K.', 'United States of America', 'Bayern', 'Bavaria',
                'Nordrhein-Westfalen', 'NRW'];
            if (class_exists(\ResourceBundle::class)) {
                foreach (['en', 'de', 'nl', 'sv', 'da', 'nb', 'fi', 'fr', 'it', 'es', 'cs'] as $locale) {
                    $bundle = \ResourceBundle::create($locale, 'ICUDATA-region');
                    foreach (['Countries', 'Countries%short', 'Countries%variant'] as $table) {
                        foreach ($bundle?->get($table) ?? [] as $region) $regions[] = $region;
                    }
                }
            }
            $regions = array_unique($regions);
            usort($regions, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
            $regionPattern = implode('|', array_map(static fn (string $region): string => preg_quote($region, '/'), $regions));
            $qualifiers = '/(?<![\p{L}\p{M}\p{N}])(?:'.$regionPattern.'|'.self::COMPANY_QUALIFIER.'|'.self::GUARDED_LEGAL_FORM
                .')(?![\p{L}\p{M}\p{N}])/iu';
        }
        $remaining = preg_replace($qualifiers, ' ', $stem);
        return $remaining !== null && preg_match('/\p{L}/u', $remaining) === 1;
    }

    public function rejectsJunkName(?string $name): bool
    {
        if ($name === null || (!$this->guardJunkNames && !$this->guardOperatorNames)) return false;
        $name = trim(preg_replace('/\h+/u', ' ', str_replace(['®', '™'], '', $name)) ?? '');
        if ($this->guardOperatorNames && (self::isOperatorLabel($name) || self::hasIncompleteCompanyForm($name)
            || ($name !== '' && self::distinctiveLegalName($name) === null))) return true;
        if (!$this->guardJunkNames) return false;
        return preg_match('/copyright|©|\(c\)/iu', $name) === 1
            || preg_match('/\A(?:'.self::LEGAL_FORM.'|ry|KöR|AöR|'.EmailWritingBlocks::SOLE_TRADER_SUFFIX.')\z/iu', $name) === 1
            || preg_match('/\A(?:Willkommen|Welcome|Bienvenue|Welkom|Home|Startseite|News|Nyheter|Senaste Nytt|Aktuelles|Impressum|Imprint|Kontakt|Contact)\z/iu', $name) === 1
            || preg_match('/\A(?:\p{Nd}+'
                .'|(?:[A-Z]{1,2}-)?(?:[0-9]{4,5}|[0-9]{3} [0-9]{2}|[0-9]{4} ?[A-Z]{2}|[0-9]{2}-[0-9]{3}|[0-9]{4,5}-[0-9]{3,4})'
                .'|[A-Z]{1,2}[0-9][A-Z0-9]? ?[0-9][A-Z]{2}|[A-Z][0-9][A-Z] ?[0-9][A-Z][0-9])\z/iu', $name) === 1;
    }

    /**
     * @param list<?string> $candidates Names in order of preference.
     * @param list<string> $declarations Names explicitly labelled as operators in the publication.
     * @param list<?string> $operatorNames Names attested by the operator directory or the selected publication.
     */
    public function team(array $candidates, array $declarations, callable $ofOperator, string $mailbox = '', array $operatorNames = []): string
    {
        foreach ($candidates as $candidate) {
            $attested = in_array($candidate, $operatorNames, true);
            $name = $this->name($candidate, $declarations, $mailbox, $attested);
            if ($name !== null) return $this->namedTeam($name, $ofOperator, $mailbox, $attested || in_array($name, $declarations, true));
        }
        return $this->hostTeam($mailbox);
    }

    public static function existingTeamGreeting(string $name, bool $de): ?string
    {
        if (!preg_match('/(?:^|[\h-])(?:teams?|équipe|equipo)$|(?:^|[\h-])team\h+(?:der|des|von)\h+\S/iuD', $name)) return null;
        return $de ? 'Guten Tag an das '.preg_replace('/^(?:die|der|das)\h+/iu', '', $name).','
            : 'Dear '.preg_replace('/^the\h+/iu', '', $name).',';
    }

    private function namedTeam(string $name, callable $ofOperator, string $mailbox, bool $attested): string
    {
        if (($salutation = self::existingTeamGreeting($name, $this->de)) !== null) return $salutation;
        if (!$this->de) return 'Dear '.(self::hasLegalForm($name, $this->guardOperatorNames) ? $name : preg_replace('/^the\s+/i', '', $name)).' team,';

        $core = preg_replace('/^(?:Die|Der|Das)\h+/i', '', $name);
        $possessor = $ofOperator($name);
        if (!$this->polish && !$attested && !self::needsOperatorEvidence($name)) return 'Guten Tag an das Team '.$possessor.',';
        if (preg_match('/\b(?:[\p{L}-]*(?:'.self::FEMININE.'))\b/iu', $core)
            || preg_match('/\b(?:g?GmbH|mbH|AG|UG|KG|OHG|eG|GbR|SE)(?:\h*\(haftungsbeschränkt\))?$/uD', $core)) {
            $core = preg_replace('/^('.self::ADJECTIVE.')(?<=e)\h/iu', '$1n ', $core);
            return 'Guten Tag an das Team der '.$core.',';
        }
        if (str_starts_with($possessor, 'von ') && !$attested && !self::needsOperatorEvidence($name) && !self::hasLegalForm($name)
            && !preg_match('/^(?:Studio\h+\p{Lu}.*|[\p{L}\p{N}][\p{L}\p{N}\p{M}\'-]*)$/uD', $name)) {
            return $this->hostTeam($mailbox);
        }
        return 'Guten Tag an das Team '.$possessor.',';
    }

    public function person(string $name): ?string
    {
        return $this->isPageLabel($name, '') ? null : $name;
    }

    /** @param list<string> $declarations */
    public function name(?string $name, array $declarations, string $mailbox = '', bool $hasOperatorEvidence = false): ?string
    {
        if ($name === null || preg_match('/[\x00-\x1f\x7f]/', $name) || $this->rejectsJunkName($name)) return null;
        // A name in non-Latin script (Greek, Cyrillic, ...) cannot be checked before sending; fall back to the host.
        if (preg_match('/[^\p{Latin}\p{Common}\p{Inherited}]/u', $name)) return null;
        $name = trim(preg_replace('/\h+/u', ' ', str_replace(['®', '™'], '', $name)) ?? '');
        if (strcasecmp($name, $this->host) === 0 || strcasecmp($name, $this->fallbackHost($mailbox)) === 0) return null;
        $name = preg_replace('/\h+'.EmailWritingBlocks::SOLE_TRADER_SUFFIX.'$/iuD', '', $name);
        if (!$this->isOrganisation($name)) return null;

        $hostLabel = $this->hostLabel($mailbox);
        $hasOperatorEvidence = $hasOperatorEvidence || (
            preg_match('/^'.self::ADJECTIVE.'\h+((?:'.self::BUSINESS_CATEGORY.')\h+.+)$/iuD', $name, $category)
            && self::nameKey($category[1]) === $hostLabel
        );

        // An explicit operator declaration can corroborate a name or complete a fragment.
        $longer = [];
        $truncated = false;
        foreach ($declarations as $part) {
            if (mb_strtolower($part) === mb_strtolower($name)) $hasOperatorEvidence = true;
            if (!preg_match('/^(?i:'.preg_quote($name, '/').')(?=\p{Ll}|\h+(?:[\p{Lu}\p{N}]|e\.\h?V\.))/u', $part)) continue;
            $truncated = true;
            if (preg_match('/^[\p{L}\p{N}][\p{L}\p{M}\p{N}.\'-]*(?:\h+[\p{Lu}\p{N}][\p{L}\p{M}\p{N}.\'-]*)*(?:\h+e\.\h?V\.)?$/uD', $part)) {
                $longer[$part] = true;
            }
        }
        if ($hasOperatorEvidence) return $name;
        if ($this->isPageLabel($name, $mailbox)) return null;
        if ($truncated) {
            $complete = count($longer) === 1 ? array_key_first($longer) : null;
            return $complete !== null && !$this->rejectsJunkName($complete) && $this->isOrganisation($complete) ? $complete : null;
        }
        if (self::needsOperatorEvidence($name) || self::isHostFragment($name, $hostLabel)) return null;
        if ($this->de && $this->polish && preg_match('/^(?:(?:Die|Der|Das)\h+)?'.self::ADJECTIVE.'\h/iu', $name)) return null;
        return $name;
    }

    public static function hasLegalForm(string $name, bool $guardOperatorNames = false): bool
    {
        $forms = $guardOperatorNames ? self::GUARDED_LEGAL_FORM : self::LEGAL_FORM;
        return preg_match('/\h(?:'.$forms.')$/iuD', $name) === 1;
    }

    public static function needsOperatorEvidence(string $name): bool
    {
        return preg_match('/\b'.self::BUSINESS_CATEGORY.'\b/iu', $name) === 1;
    }

    private function isOrganisation(string $name): bool
    {
        if (mb_strlen($name) > 120 || !preg_match('/^[\p{L}\p{N}][\p{L}\p{M}\p{N} .&+\'’(),\/-]*$/uD', $name)
            || preg_match('/\h+-\h+|[-&+,\/]$|\b(?:copyright|lorem|ipsum|(?:company|site)[ -]*name|all rights reserved)\b/iu', $name)
            || preg_match('/^(?:welcome\h+to|willkommen\h+(?:bei|auf)|welkom\h+bij)\b/iu', $name)
            || preg_match_all('/\b(?:'.self::NAVIGATION.')\b/iu', $name) > 1) return false;
        // A joined name such as YourBrand can be a brand when the domain confirms its spelling.
        if (preg_match('/\byour[ -]*(?:company|program|site|website|business|brand|name)\b/iu', $name)
            && !(preg_match('/^Your\p{Lu}\p{Ll}+$/uD', $name) && mb_strtolower($name) === $this->hostLabel())) return false;

        $forms = $this->guardOperatorNames ? self::GUARDED_LEGAL_FORM : self::LEGAL_FORM;
        $core = preg_replace('/(?:,?\h+|^)(?:'.$forms.')$/iuD', '', $name);
        if ($this->guardOperatorNames && self::isOperatorLabel($core)) return false;
        $core = preg_replace('/^(?:the|an?|der|die|das|ein(?:e)?|de|het|een|le|la|les|un|une)\h+(?=[\p{L}\p{N}])/iu', '', $core);
        if ((!self::hasLegalForm($name) && mb_strlen(self::nameKey($core)) < 2) || !preg_match('/\p{L}/u', $core)
            || preg_match('~,|(?<!\d)/|/(?!\d)|\b(?:and|of|for|by|und|von|van|en|och)$~iuD', $core)) return false;
        return !preg_match('/^(?:'.self::NAVIGATION.'|the|der|die|das|de|het|le|la|new|old|neu(?:e[rs]?)?|nieuwe?|'
            .'pension|hotel|restaurant|(?:army|online|web|official|fan|outlet)?\h*(?:shop|store)|website|webseite|portal|platform|plattform|teams?|équipe|equipo|company|unternehmen)$/iuD', $core);
    }

    private static function isHostFragment(string $name, string $hostLabel): bool
    {
        $words = explode(' ', $name);
        $key = self::nameKey($name);
        if (count($words) < 2 || strlen($key) < 8 || $key === $hostLabel) return false;
        if (str_starts_with($hostLabel, $key)) return true;

        // The host may omit trailing words. Compare whole-word prefixes to detect a missing letter.
        $prefix = '';
        foreach ($words as $word) {
            $prefix .= self::nameKey($word);
            if ($prefix === $hostLabel) return false;
            if (strlen($prefix) >= strlen($hostLabel)) break;
            if (strlen($prefix) === strlen($hostLabel) - 1 && levenshtein($prefix, $hostLabel) === 1) return true;
        }
        return false;
    }

    private function hostLabel(string $mailbox = ''): string
    {
        $host = $this->fallbackHost($mailbox);
        return self::nameKey(explode('.', RegistrableDomain::forHost($host) ?? $host)[0]);
    }

    private static function nameKey(string $value): string
    {
        return preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtolower($value)) ?? '';
    }

    private function isPageLabel(string $name, string $mailbox): bool
    {
        $sourcePath = (string) parse_url($this->source ?? '', PHP_URL_PATH);
        $paths = [...explode('/', $sourcePath), ...explode('/', $this->pagePath)];
        $host = $this->fallbackHost($mailbox);
        $site = RegistrableDomain::forHost($host) ?? $host;
        $subdomains = explode('.', substr($host, 0, max(0, strlen($host) - strlen($site) - 1)));
        $labels = array_map(static fn (string $part): string => self::nameKey(pathinfo(rawurldecode($part), PATHINFO_FILENAME)), [...$subdomains, ...$paths]);
        $normalized = self::nameKey($name);
        return $normalized === '' || in_array($normalized, $labels, true)
            || preg_match('/^(?:(?:army|online|web|official|fan|outlet)?(?:shop|store)|home(?:page)?|startseite|website|webseite|portal|contact|kontakt|impressum)$/D', $normalized);
    }

    public function hostTeam(string $mailbox = '', bool $registrable = false): string
    {
        $host = $this->fallbackHost($mailbox);
        if (str_contains($mailbox, '@') && ($registrable || $this->preferSiteForFreemail)) {
            $domain = RegistrableDomain::forHost($host) ?? $host;
            if ($this->preferSiteForFreemail && (ContactSelection::freemail($host) || ContactSelection::freemail($domain))) {
                $host = $this->fallbackHost('');
            } elseif ($registrable) {
                $host = $domain;
            }
        }
        return $this->de ? "Guten Tag an das Team von $host," : "Dear $host team,";
    }

    private function fallbackHost(string $mailbox): string
    {
        return str_contains($mailbox, '@') ? strtolower(substr(strrchr($mailbox, '@'), 1)) : preg_replace('/^www\./i', '', $this->host);
    }
}
