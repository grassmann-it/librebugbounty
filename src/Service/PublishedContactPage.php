<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Read only cited official contact, imprint or disclosure pages to corroborate search suggestions. */
final class PublishedContactPage
{
    private const EMAIL_LOCAL_CHAR = '[a-z0-9.!#$%&\x27*+\/=?^_`{|}~-]';
    private const EMAIL_LEFT_BOUNDARY = '(?<!'.self::EMAIL_LOCAL_CHAR.')';
    private const MASKED_EMAIL_LEFT_BOUNDARY = '(?<![^\s:(<,])';
    private const EMAIL_RIGHT_BOUNDARY = '(?![a-z0-9_-]|\.[a-z0-9-])';
    private const EMAIL_DOMAIN = '[a-z0-9.-]+\.[a-z]{2,63}';
    private const LITERAL_EMAIL = '/'.self::EMAIL_LEFT_BOUNDARY.self::EMAIL_LOCAL_CHAR.'+@'.self::EMAIL_DOMAIN.self::EMAIL_RIGHT_BOUNDARY.'/i';
    private const OPERATOR_HEADING = 'Betriebsanschrift|Betreiber(?:in|gesellschaft)?|Operator|Operated by';
    private const IMPRINT_HEADING = 'Impressum|Imprint|Legal Notice|Colofon|Anbieter(?:in)?|Diensteanbieter(?:in)?|'
        .'Herausgeber(?:in)?|Medieninhaber(?:in)?|Angaben gem(?:ä|ae)(?:ß|ss) §+ ?\d+(?: DDG| TMG)?';
    private const QUOTE_HEADING = 'Kontakt|Kontakta|Contact|Impressum|Imprint|Adresse|Adress|Address|Anbieter|Betreiber'
        .'|Postadress|Besöksadress|Bezoekadres|Om|Über|Info';
    private const BUSINESS_TYPE = 'Hotel|Restaurant|Pension|Gasthof|Gasthaus|Caf[eé]|Bistro|Praxis|Klinik|Autohaus|Apotheke|Bäckerei|Metzgerei|Werkstatt';
    private const COMPANY_WORD = '\p{Lu}[\p{L}0-9&.\'’+-]*';
    private const COMPANY_FORMS = 'AB|B\.V\.|BV|N\.V\.|AG|Ltd\.?|Limited|SA|S\.A\.|SAS|SARL|Sàrl|Oy|ApS|AS|ASA|SRL|S\.r\.l\.|S\.L\.|e\.\s?V\.|UG(?:\s*\(haftungsbeschränkt\))?|KG|OHG|Ges\.m\.b\.H\.';
    private const TITLE_SEPARATOR = '/\s+[|–—·-]\s+|\s*\|\s*/u';
    private const GUARDED_GMBH = 'g?GmbH(?:'.SalutationName::GMBH_KG_SUFFIX.'(?![\p{L}\p{N}])|(?!\s*&))';
    private const COMPANY_LINE_WRAP = "\x0B";

    private const PAGE_NAMES = [
        'contact_page' => [
            'contact','contacts','contact-us','contactus','contact-form','contact-details','contact-information','contact-info',
            'contactez-nous','contacto','contactos','contatti','contattaci','get-in-touch','contactpersonen','contactgegevens','contact-met-ons',
            'klantenservice','kundenservice','kundservice','kundeservice','yhteystiedot','ota-yhteytta','kontaktinformation','kontaktuppgifter',
            'kontakt','kontakte','kontaktformular','kontaktdaten','kontakt-oss','kontakt-oss-her','kontakta-oss','kontakt-os','kontaktieren-sie-uns',
        ],
        'imprint' => ['impressum','imprint','legal','legal-notice','legal-notices','legal-information','legal-disclosure','mentions-legales','aviso-legal','colofon'],
        'disclosure' => ['disclosure','responsible-disclosure','vulnerability-disclosure','vulnerability-disclosure-policy',
            'coordinated-vulnerability-disclosure','security','security-contact','security-policy','security-reporting'],
        'operator_page' => ['privacy','privacy-policy','about','about-us','over-ons','overons','ueber-uns','om-oss','om-os',
            'datenschutz','datenschutzerklaerung','datenschutzerklarung','privacyverklaring','privacybeleid','integritetspolicy','personvern','personuppgifter',
            'agb','allgemeine-geschaeftsbedingungen','algemene-voorwaarden','terms','terms-and-conditions','terms-of-service'],
    ];
    /**
     * Words that name a page kind inside a longer leaf such as "contact-met-ons-p1234-nl", "impressum_001",
     * "contact_en_informatie", "kontakter", "a-propos-contact" or "datenschutzhinweise". Security pages need an exact name.
     */
    private const PAGE_WORDS = [
        'imprint' => ['impressum','imprint','colofon','colophon','mentions','anbieterkennzeichnung','legal'],
        'contact_page' => ['contact','contacts','contacten','kontakt','kontakte','kontakter','kontakta','kontaktai','contatto','contatti','contattaci',
            'contacto','contactos','contactez','contacter','yhteystiedot','yhteys','contactgegevens','kundservice','kundenservice','klantenservice','kundeservice'],
        'operator_page' => ['privacy','datenschutz','datenschutzerklaerung','datenschutzerklarung','datenschutzhinweise','privacyverklaring','privacybeleid',
            'privacystatement','integritetspolicy','personvern','personuppgifter','dataskydd','tietosuoja','confidentialite'],
    ];
    /** German compounds that start with a page word, e.g. "impressumundagb", "kontaktformular2". */
    private const PAGE_PREFIXES = ['impressum'=>'imprint', 'kontakt'=>'contact_page', 'datenschutz'=>'operator_page'];
    /** Visible link texts that name an imprint, contact or privacy page whatever its path is ("Impressum" on /index.php?id=7). */
    private const LINK_TEXTS = [
        'imprint' => '/^(?:impressum|imprint|legal notice|legal|mentions l[ée]gales|colofon|colophon|anbieterkennzeichnung)$/iu',
        'contact_page' => '/^(?:kontakt|kontakt(?:a|e) oss|kontakt os|contact|contact us|contacts|contacteer ons|contactez-nous|contatti|contatto|contacto|yhteystiedot|ota yhteyttä|get in touch)$/iu',
        'operator_page' => '/^(?:datenschutz|datenschutzerkl(?:ä|ae)rung|privacy|privacy policy|privacybeleid|privacyverklaring|integritetspolicy|personvern|dataskydd|tietosuoja(?:seloste)?|about us|über uns|ueber uns|over ons|om oss|om os)$/iu',
    ];
    /** Fixed paths per country domain, tried only when the home page links no imprint or contact page. */
    private const FALLBACK_PATHS = [
        'de'=>['impressum','kontakt','impressum.html','kontakt.html','impressum.php','datenschutz'],
        'at'=>['impressum','kontakt','impressum.html','kontakt.html','impressum.php','datenschutz'],
        'ch'=>['impressum','kontakt','contact','impressum.html','mentions-legales','contatti'],
        'li'=>['impressum','kontakt','impressum.html','kontakt.html'],
        'nl'=>['contact','colofon','over-ons','contact.html','privacy','impressum'],
        'be'=>['contact','colofon','over-ons','contact.html','mentions-legales','impressum'],
        'se'=>['kontakt','kontakta-oss','om-oss','kontakt.html','contact'],
        'no'=>['kontakt','kontakt-oss','om-oss','kontakt.html','contact'],
        'dk'=>['kontakt','kontakt-os','om-os','kontakt.html','contact'],
        'fi'=>['yhteystiedot','ota-yhteytta','contact','kontakt'],
        'fr'=>['contact','mentions-legales','nous-contacter','contact.html'],
    ];
    private const LEGACY_PATHS = ['impressum','imprint','legal-notice','kontakt','contact','contact-us'];
    /** Shop and CMS home pages often exceed 256 KiB of markup; the links and footer address are near the end. */
    private const MAX_BYTES = 1048576;
    private const MAX_PAGES = 8;
    private const REQUEST_SECONDS = 5;
    private const TEXT_BREAK_ELEMENTS = [
        'address', 'article', 'aside', 'blockquote', 'body', 'br', 'caption', 'dd', 'details', 'dialog',
        'div', 'dl', 'dt', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5',
        'h6', 'header', 'hgroup', 'hr', 'legend', 'li', 'main', 'menu', 'nav', 'ol', 'p', 'pre',
        'section', 'summary', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'ul',
    ];

    public function __construct(private readonly HttpClientInterface $client) {}

    public static function url(mixed $url, string $domain): ?string
    {
        if (!is_string($url) || strlen($url) > 1000) return null;
        // Drop known citation decorations without forwarding queries or fragments.
        $url = preg_replace('~#[a-zA-Z0-9_-]{0,100}$~D', '', $url);
        $url = preg_replace('~\?utm_source=(?:chatgpt\.com|openai(?:\.com)?)$~D', '', $url);
        if (!preg_match('~^https://([a-zA-Z0-9.-]+)(/[a-zA-Z0-9_./-]*)?$~D', $url, $parts)) return null;
        $host = strtolower($parts[1]);
        if (!self::validHost($host) || ($host !== $domain && $host !== (str_starts_with($domain, 'www.') ? substr($domain, 4) : 'www.'.$domain))) return null;
        $path = $parts[2] ?? '/';
        if (str_contains($path, '//') || preg_match('~/(?:\.{1,2})(?:/|$)~', $path)) return null;
        $canonical = 'https://'.$host.$path;
        return self::sourceType($canonical) !== null ? $canonical : null;
    }

    /**
     * Any page of the researched site (host or its www variant) as a canonical https URL, also with a plain query such as
     * "/index.php?id=7". Search tools report such pages; they count as consulted, and the page itself is read before use.
     */
    public static function sitePage(mixed $url, string $domain): ?string
    {
        if (!is_string($url) || strlen($url) > 1000) return null;
        $url = preg_replace('~#[^#]{0,200}$~D', '', $url);
        $url = preg_replace('~[?&]utm_[a-z]+=[^&]*$~D', '', $url);
        if (!preg_match('~^https://([a-zA-Z0-9.-]+)(/(?:[a-zA-Z0-9_.\~!$\'()*+,;=:@/-]|%[0-9A-Fa-f]{2}){0,400})?(\?[a-zA-Z0-9_=&.,%+-]{1,200})?$~D', $url, $parts)) return null;
        $host = strtolower($parts[1]);
        $domain = strtolower($domain);
        $base = str_starts_with($domain, 'www.') ? substr($domain, 4) : $domain;
        if (!self::validHost($host) || ($host !== $domain && $host !== $base && $host !== 'www.'.$base)) return null;
        $path = ($parts[2] ?? '') === '' ? '/' : $parts[2];
        if (str_contains($path, '//') || preg_match('~/(?:\.{1,2})(?:/|$)|%2[eEfF]|%5[cC]|%00~', $path)) return null;
        return 'https://'.$host.$path.($parts[3] ?? '');
    }

    private static function validHost(string $host): bool
    {
        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && !str_ends_with($host, '.')
            && !ValidationService::hasAmbiguousIpv4Hostname($host);
    }

    public static function sourceType(string $url): ?string
    {
        $path = parse_url($url, PHP_URL_PATH) ?: '/';
        if (rtrim($path, '/') === '' || preg_match('~^/(?:de|en|fr|nl|no|nb|sv|da|fi|it|es)/?$~D', $path)) return 'operator_page';
        $leaf = basename(rtrim($path, '/'));
        if (preg_match('/^index\.(?:php|html?)$/iD', $leaf)) $leaf = basename(dirname($path));
        $leaf = str_replace('_', '-', preg_replace('/\.(?:html?|php|aspx?|asp|jsp|cfm)$/iD', '', strtolower(rawurldecode($leaf))));
        foreach (self::PAGE_NAMES as $type => $names) if (in_array($leaf, $names, true)) return $type;
        $words = preg_split('/[^\p{L}0-9]+/u', $leaf, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach (self::PAGE_WORDS as $type => $names) if (array_intersect($words, $names)) return $type;
        foreach (self::PAGE_PREFIXES as $prefix => $type) if (str_starts_with($leaf, $prefix)) return $type;
        return null;
    }

    /** The kind of a linked page from its path, else from its visible link text. */
    public static function linkType(string $url, string $text): ?string
    {
        $type = self::sourceType($url);
        if ($type !== null && $type !== 'disclosure' && rtrim((string) parse_url($url, PHP_URL_PATH), '/') !== '' && !preg_match('~^/(?:de|en|fr|nl|no|nb|sv|da|fi|it|es)/?$~D', (string) parse_url($url, PHP_URL_PATH))) return $type;
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '', " \t\n\r\0\x0B»›>|·•");
        foreach (self::LINK_TEXTS as $kind => $pattern) if (preg_match($pattern, $text)) return $kind;
        return null;
    }

    /** @return list<string> fixed page paths for a host without linked imprint or contact pages */
    public static function fallbackPaths(string $host): array
    {
        $tld = substr((string) strrchr($host, '.'), 1);
        return array_values(array_unique([...(self::FALLBACK_PATHS[$tld] ?? []), ...self::LEGACY_PATHS]));
    }

    /**
     * The provider an imprint names right after its legal heading ("Angaben gemäß § 5", "Anbieter", "Herausgeber", "Medieninhaber", ...):
     * a legal entity or public body. Anything else, such as a hoster or web agency further down, is not taken.
     */
    public static function operator(string $text, bool $guardOperatorNames = false, ?bool &$unclear = null): ?string
    {
        $forms = ($guardOperatorNames ? self::GUARDED_GMBH : 'gGmbH|GmbH\s*&\s*Co\.\s*KG|GmbH')
            .'|Ges\.\s?m\.\s?b\.\s?H\.|GesmbH|mbH|AG|UG(?:\s*\(haftungsbeschränkt\))?|KG|OHG|e\.\s?V\.|eG|GbR|SE|KöR|AöR|Stiftung';
        $words = $guardOperatorNames ? '{1,6}?' : '{0,6}?';
        $space = $guardOperatorNames ? '\h' : '\s';
        $patterns = [
            '/((?:[A-ZÄÖÜ0-9][\p{L}0-9&.\'’+\-]*'.$space.')'.$words.'(?:'.$forms.'))(?![\p{L}])/u',
            '/((?:Magistrat der |Kreisverwaltung |Verwaltung der )?(?:Stadt|Gemeinde|Landkreis|Markt|Bezirksamt|Landeshauptstadt|Universitätsstadt)\s(?:[A-ZÄÖÜ][\p{L}.\-]*\s?){1,4})/u',
        ];
        $operation = $guardOperatorNames ? '|\b(?:betrieben von|operated by)\b' : '';
        preg_match_all('/(?:Angaben gem(?:ä|ae)(?:ß|ss)\s*§+\s*\d+|Diensteanbieter|Anbieter(?:in)?|Herausgeber(?:in)?|Betreiber(?:in)?|Medieninhaber(?:in)?|Impressum\s*:|Verantwortlich(?:e Stelle)?\s*:'.$operation.')/iu',
            $text, $keys, PREG_OFFSET_CAPTURE);
        foreach (array_slice($keys[0], 0, 6) as [$key, $offset]) {
            $window = substr($text, $offset + strlen($key), 320);
            // Credits for design, hosting or photos name other companies; the provider statement ends there.
            $window = preg_split('/\b(?:Technische|Umsetzung|Webdesign|Design|Gestaltung|Realisierung|Programmierung|Hosting|Konzeption|Bildnachweis|Fotos?|Haftung|Datenschutz|Webentwicklung|Agentur)\b/iu', $window, 2)[0];
            if ($guardOperatorNames) {
                if (SalutationName::hasIncompleteCompanyForm($window)) continue;
                $window = self::stripOperatorLabels(ltrim($window, " \t\r\n:"));
            }
            foreach ($patterns as $pattern) {
                if (!preg_match($pattern, $window, $found)) continue;
                $name = trim(preg_replace('/\s+/u', ' ', $found[1]) ?? '', " ,;:-");
                if (!preg_match('/\.$/u', $found[1])) $name = rtrim($name, '.');
                // A public body's name ends where its postal address begins.
                $name = trim(preg_replace('/\s+\S*(?:stra(?:ß|ss)e|str\.|platz|gasse|weg|allee|ring|damm|ufer|markt)\b.*$/iu', '', $name) ?? $name);
                if ($guardOperatorNames && $name !== self::stripOperatorLabels($name)) continue;
                if (mb_strlen($name) >= 4 && mb_strlen($name) <= 100 && mb_check_encoding($name, 'UTF-8') && !preg_match('/@|https?:|www\./iu', $name)
                    && (!$guardOperatorNames || !SalutationName::isOperatorLabel($name))) {
                    return $guardOperatorNames ? SalutationName::distinctiveLegalName($name, $unclear) : $name;
                }
            }
        }
        return null;
    }

    /** The first legal company name in a mailbox quote. An unclear name must not fall back to a legacy extraction. */
    public static function legalName(string $quote, bool $guardOperatorNames = false, array $siteNames = [], ?bool &$unclear = null,
        bool $storedQuote = false, string $sourceHostLabel = ''): ?string
    {
        $forms = ($guardOperatorNames ? self::GUARDED_GMBH : 'gGmbH|GmbH(?:\s*&\s*Co\.\s*KG)?')
            .'|'.self::COMPANY_FORMS;
        $space = $guardOperatorNames ? '\h' : '\s';
        $storedLine = $guardOperatorNames && $storedQuote && preg_match('/\R/u', trim($quote)) === 0;
        $words = $storedLine ? '+' : '{1,5}';
        $pattern = '/((?<stem>(?:'.self::COMPANY_WORD.$space.')'.$words.')(?:'.$forms.'))(?![\p{L}])/u';
        $unclear = false;
        if ($guardOperatorNames) {
            if (SalutationName::hasIncompleteCompanyForm($quote)) {
                $unclear = true;
                return null;
            }
            $lines = array_map(
                static fn (string $line): string => self::stripOperatorLabels($line, includeQuoteHeadings: true),
                preg_split('/\R/u', $quote) ?: []);
            $siteNameKeys = self::siteNameKeys($siteNames);
            foreach ($lines as $index => $line) {
                // Keep the boundary when the site brand precedes the operator's own line.
                if (isset($lines[$index + 1], $siteNameKeys[self::siteNameKey($line)])
                    && preg_match($pattern, $lines[$index + 1])) {
                    $lines[$index] = '';
                }
            }
            $quote = $storedLine ? self::normalizeWhitespace(implode(' ', $lines)) : implode("\n", $lines);
        }
        if (!preg_match($pattern, $quote, $match, PREG_OFFSET_CAPTURE)) return null;
        $prefix = substr($quote, 0, $match[1][1]);
        $name = $match[1][0];
        $continued = false;
        if ($guardOperatorNames && preg_match('/\A(?:'.SalutationName::COMPANY_CONTINUATION.')\h/iu', $name)) {
            $continued = true;
            $lines = explode("\n", $prefix);
            $sameLinePrefix = array_pop($lines);
            $previous = end($lines);
            $name = $sameLinePrefix === '' && is_string($previous) ? self::completeCompanyLine($previous, $name) : null;
            if ($name === null) {
                $unclear = true;
                return null;
            }
        }
        // A capitalised word directly before the match on the same line means the word limit cut the name: unclear rather than shortened.
        if ($guardOperatorNames && !$storedLine && !$continued && preg_match('/(?:\A|[^\S\n])'.self::COMPANY_WORD.'\h+\z/u', $prefix)
            && !preg_match('/(?:\A|\n)\h*(?:'.self::OPERATOR_HEADING.'|'.self::IMPRINT_HEADING.')\h*:?\h*\z/iu', $prefix)) {
            $unclear = true;
            return null;
        }
        // A bare name fragment on the line above ("Gebrüder" / "Muster GmbH") may begin the legal name: unclear rather than shortened.
        if ($guardOperatorNames && !$storedLine && !$continued && preg_match('/(?:\A|\n)([^\n]*)\n\h*\z/u', $prefix, $above)) {
            $fragment = trim($above[1]);
            if ($fragment !== '' && preg_match('/\A\p{Lu}[\p{L}.\'’-]*(?:\h+\p{Lu}[\p{L}.\'’-]*){0,2}\z/u', $fragment)
                && !isset($siteNameKeys[self::siteNameKey($fragment)]) && !SalutationName::isOperatorLabel($fragment)
                && !preg_match('/\A(?i:'.self::BUSINESS_TYPE.')\h/u', $fragment)) {
                $unclear = true;
                return null;
            }
        }
        // A connector right before the match ("… der Wolken e.V.", "Nimbus Realestate & Co Ltd") means the name started earlier: unclear.
        if (preg_match('/(?:\b(?:der|des|von|van|of|und|and|en|et|zu|zum|zur)|[&+])'.$space.'*\z/iu', $prefix)) return null;
        if ($storedLine) {
            $name = self::storedQuoteOperator($name, rtrim($match['stem'][0]), $siteNameKeys, self::siteNameKey($sourceHostLabel));
            if ($name === null) {
                $unclear = true;
                return null;
            }
        }
        $name = $guardOperatorNames ? self::stripOperatorLabels(self::normalizeWhitespace($name), includeQuoteHeadings: true)
            : trim(preg_replace('/^(?:(?:'.self::QUOTE_HEADING.')\s+)+/iu', '', trim($name)));
        if (mb_strlen($name) < 4 || mb_strlen($name) > 80 || !preg_match('/\s/u', $name)) return null;
        return $guardOperatorNames ? SalutationName::distinctiveLegalName($name, $unclear) : $name;
    }

    private static function completeCompanyLine(string $previous, string $name): ?string
    {
        $headings = self::OPERATOR_HEADING.'|'.self::IMPRINT_HEADING.'|'.self::QUOTE_HEADING
            .'|Handelsregister|Registergericht|Geschäftsführung|Vertretung|Datenschutz|Unternehmen|Firma|Kontaktdaten|Rechtliche Hinweise';
        $word = '\p{Lu}[\p{L}\p{M}\p{N}.\'’+-]*';
        if (SalutationName::isOperatorLabel($previous) || preg_match('/\A(?:'.$headings.')\h*[:.!]?\z/iu', $previous)
            || self::companyNameKey($previous, true) !== null
            || !preg_match('/\A'.$word.'(?:\h+(?:(?:von|van|de|der|und|&)\h+)?'.$word.')*\z/u', $previous)) {
            return null;
        }
        $company = self::normalizeWhitespace($previous.' '.$name);
        return mb_strlen($company) <= 80 ? $company : null;
    }

    private static function storedQuoteOperator(string $name, string $stem, array $siteNameKeys, string $hostKey): ?string
    {
        if (isset($siteNameKeys[self::siteNameKey($stem)])) return $name;
        $brand = $stem;
        while (($boundary = strrpos($brand, ' ')) !== false) {
            $brand = substr($brand, 0, $boundary);
            $key = self::siteNameKey($brand);
            // The host can confirm the boundary of an explicit business-type name in the quote.
            $businessBrand = $key === $hostKey && preg_match('/\A(?i:'.self::BUSINESS_TYPE.') '.self::COMPANY_WORD.'/u', $brand);
            if (!isset($siteNameKeys[$key]) && !$businessBrand) continue;
            return SalutationName::hasDistinctiveCompanyWord(substr($stem, $boundary + 1)) ? substr($name, $boundary + 1) : $name;
        }
        // A flattened quote can have a business name followed by a separate company name.
        return preg_match('/\A(?i:'.self::BUSINESS_TYPE.') '.self::COMPANY_WORD.' (?<rest>.+)\z/u', $stem, $business)
            && SalutationName::hasDistinctiveCompanyWord($business['rest']) ? null : $name;
    }

    /** @return array<string, true> */
    private static function siteNameKeys(array $siteNames): array
    {
        $keys = [];
        foreach ($siteNames as $siteName) {
            if (!is_string($siteName)) continue;
            foreach ([$siteName, ...(preg_split(self::TITLE_SEPARATOR, $siteName) ?: [])] as $part) {
                $part = trim($part);
                preg_match('/(?<!\p{L})((?i:'.self::BUSINESS_TYPE.')(?:\h+'.self::COMPANY_WORD.')+)\z/u', $part, $business);
                foreach ([$part, self::siteName(['title'=>$part]) ?? '', $business[1] ?? ''] as $name) {
                    $key = self::siteNameKey($name);
                    if ($key !== '' && !preg_match('/\A(?:'.self::BUSINESS_TYPE.')\z/iu', $key)) $keys[$key] = true;
                }
            }
        }
        return $keys;
    }

    private static function siteNameKey(string $name): string
    {
        return preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtolower($name)) ?? '';
    }

    private static function stripOperatorLabels(string $name, bool $includeQuoteHeadings = false): string
    {
        $name = preg_split('/\b(?:betrieben\s+von|operated\s+by)\s*:?\s+/iu', $name, 2)[1] ?? $name;
        $labels = self::OPERATOR_HEADING.'|'.self::IMPRINT_HEADING.'|'.SalutationName::OPERATOR_LABEL;
        if ($includeQuoteHeadings) $labels .= '|'.self::QUOTE_HEADING;
        // Combined headings ("Medieninhaber und Herausgeber") are removed whole.
        return trim(preg_replace('/\A\s*(?:(?:(?:der|die|das|und|and|&|\/)\h+)?(?:'.$labels.')(?:\s*[:–-]\s*|\s+))+/iu',
            '', $name) ?? '');
    }

    /**
     * A name without a leftover operator label: one joined by a connector ("und Herausgeber …") or followed by a colon.
     * Words like "Contact" or "Imprint" can begin real company names and stay.
     */
    public static function withoutLeadingLabels(string $name): string
    {
        $labels = SalutationName::OPERATOR_LABEL;
        return trim(preg_replace('/\A\s*(?:(?:(?:und|and|&|\/)\h+(?:'.$labels.')\h*:?|(?:'.$labels.')\h*:|(?:'.$labels.')\h+(?=(?:und|and|&|\/)\h+(?:'.$labels.')))\h*)+/iu', '', $name) ?? '');
    }

    /** @return list<string> Names explicitly introduced as operators in a published quote or block. */
    public static function operatorDeclarations(string $text): array
    {
        $names = [];
        foreach (preg_split('/\h*[|·–—,;]\h*|\h+-\h+|\R/u', $text) ?: [] as $part) {
            if (preg_match('/^\h*(?:(?:Impressum|Imprint|Legal Notice|Colofon)\h+)?'
                .'(?:Betreiber(?:in)?|Diensteanbieter(?:in)?|Anbieter(?:in)?|Herausgeber(?:in)?|Medieninhaber(?:in)?|operator|operatore|exploitant)\h*:\h*(.+)$/iuD', $part, $operator)) {
                $names[] = trim(preg_replace('/\h+/u', ' ', $operator[1]));
            }
        }
        foreach (self::labelledCompanyBlocks($text, self::OPERATOR_HEADING) as $block) {
            if (!in_array($block['name'], $names, true)) $names[] = $block['name'];
        }
        return $names;
    }

    /** A key for a complete legal company name. Keep the company spelling and the legal form significant. */
    public static function companyNameKey(string $name, bool $guardOperatorNames = false): ?string
    {
        $name = mb_strtolower(self::normalizeWhitespace($name));
        $co = $guardOperatorNames ? 'co\.?' : 'co\.';
        $name = preg_replace([
            '/ (?:(g)?g\.?|ges\.?) *m\.? *b\.? *h\.?(?= *(?:& *'.$co.' *kg)?\z)/u',
            '/ *& *'.$co.' *kg\z/u',
            '/ e\. *v\.\z/u',
        ], [' ${1}gmbh', ' & co. kg', ' e.v.'], $name) ?? '';
        return preg_match('/\A[\p{L}\p{N}][\p{L}\p{M}\p{N} .,&+\'’()\/-]{2,119}\z/u', $name)
            && SalutationName::hasLegalForm($name) ? $name : null;
    }

    /** @return list<array{name:string,quote:string}> */
    private static function labelledCompanyBlocks(string $text, string $headings, bool $guardOperatorNames = false, array $siteNameKeys = []): array
    {
        $text = trim($text);
        $lines = preg_split('/\s*\R\s*/u', $text, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE) ?: [];
        $blocks = [];
        foreach ($lines as [$line, $offset]) {
            if (!preg_match('/\A(?:'.$headings.')\h*(?::\h*(.*))?\z/iu', $line, $match)) continue;
            $inline = self::normalizeWhitespace($match[1] ?? '');
            $fields = $inline.substr($text, $offset + strlen($line));
            $company = self::companyLines($fields, $guardOperatorNames, $siteNameKeys);
            if ($company === null) continue;
            $label = $inline === '' ? $line : substr($line, 0, (int) strpos($line, ':') + 1);
            $quote = self::normalizeWhitespace($label.' '.$company['quote']);
            if (mb_strlen($quote) <= 400) $blocks[] = ['name'=>$company['name'], 'quote'=>$quote];
        }
        return $blocks;
    }

    private static function companyLines(string $text, bool $guardOperatorNames = false, ?array $siteNameKeys = null): ?array
    {
        $parts = preg_split('/(\s*\R\s*)/u', trim($text), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $field = '';
        for ($i = 0, $count = count($parts); $i < $count; $i += 2) {
            if ($parts[$i] === '') continue;
            $line = self::normalizeWhitespace($parts[$i]);
            // Stray separators between blocks (a lone "," after a heading) carry no name.
            if ($line !== '' && preg_match('/\A[,;:·|\/-]+\z/u', $line)) continue;
            if (preg_match('/\A(?:'.self::OPERATOR_HEADING.'|'.self::IMPRINT_HEADING.')\h*(?::|\z)/iu', $line)) break;
            // A continuation can finish the company name before starting the contact details.
            [$line, $rest] = preg_split('~[·|]|(?<!\S)-(?!\S)|(?:\A|(?<=[ ,]))[<(]?(?:https?://|www\.|mailto:'
                .'|(?:anschrift|adresse|address|kontakt|contact|e-?mail|telefon|tel\.?|phone|fax|geschäftsführung|handelsregister)\h*:'
                .'|[^\s<>() ,:@∂]+\h*[@∂])~iu', $line, 2) + [1=>null];
            if ($rest !== null) $line = rtrim($line, ' ,');
            if ($line === '') break;

            if ($guardOperatorNames) {
                if (SalutationName::isOperatorLabel($line)) {
                    if ($field !== '') break;
                    continue;
                }
                // A full name in a new paragraph starts a company. A fragment can continue the preceding line in a declaration.
                if ($field !== '' && ($lineCompany = self::companyField($line, true)) !== null) {
                    if (self::companyField($field, true) !== null) return null;
                    // A known site brand or a business-type name before a complete operator name is the brand, even across a line wrap.
                    $brandBeforeOperator = SalutationName::distinctiveLegalName($lineCompany) !== null
                        && (($siteNameKeys !== null && isset($siteNameKeys[self::siteNameKey($field)]))
                            || preg_match('/\A(?i:'.self::BUSINESS_TYPE.') '.self::COMPANY_WORD.'/u', $field));
                    // A bare one-word fragment ("Gebrüder") in the paragraph above begins the name, as on a wrapped line.
                    $bareFragment = !$brandBeforeOperator && ($siteNameKeys === null || !isset($siteNameKeys[self::siteNameKey($field)]))
                        && preg_match('/\A\p{Lu}[\p{L}.\'’-]*\z/u', $field);
                    if ($bareFragment) {
                        // keep the fragment: the candidate below joins it with the operator line
                    } elseif ($brandBeforeOperator) {
                        $field = '';
                    } elseif (trim($parts[$i - 1] ?? '', " \t") !== self::COMPANY_LINE_WRAP
                        && ($siteNameKeys === null || isset($siteNameKeys[self::siteNameKey($field)])
                            || SalutationName::distinctiveLegalName($lineCompany) !== null
                            || self::completeCompanyLine($field, $lineCompany) === null)) {
                        $field = '';
                    }
                }
                $line = self::stripOperatorLabels($line);
            }
            $candidate = trim($field.' '.$line);
            if (mb_strlen($candidate) > 400) return null;
            $name = self::companyField($candidate, $guardOperatorNames);
            if ($name !== null && $name !== $candidate) return ['name'=>$name, 'quote'=>$name === $field ? $field : $candidate];
            // A line containing only a street or postcode ends the name.
            if (preg_match('/\A(?:(?:[A-Z]{1,3}[- ])?\d{4,5}\b|\d+[a-z]?\h+\p{L}'
                .'|[^,]+\h+\d+[a-z]?(?:\h*[,\/-]\h*\d+[a-z]?)?(?:,|\z))/iu', $line)
                && self::companyNameKey($line, $guardOperatorNames) === null) break;
            $field = $candidate;
            if ($rest !== null) break;
        }
        $name = self::companyField($field, $guardOperatorNames);
        return $name === null ? null : ['name'=>$name, 'quote'=>$field];
    }

    private static function companyField(string $field, bool $guardOperatorNames): ?string
    {
        $field = self::normalizeWhitespace($field);
        if ($guardOperatorNames && SalutationName::hasIncompleteCompanyForm($field)) return null;
        if (self::companyNameKey($field, $guardOperatorNames) !== null) return $field;
        // A comma or a street with a house number can start an inline address.
        [$name, $address] = preg_split('/,(?= *(?:\d|[\p{L}\p{M} .\'’-]+ \d|\z))'
            .'| (?=\S*(?:stra(?:ß|ss)e|str\.|platz|gasse|weg|allee|ring|damm|ufer|markt) \d)/iu', $field, 2) + [1=>null];
        if ($address === null || self::companyNameKey($name, $guardOperatorNames) === null) return null;
        foreach (explode(',', $address) as $line) {
            if (self::companyNameKey($line, $guardOperatorNames) !== null) return null;
        }
        return rtrim($name);
    }

    private static function imprintCompany(\DOMXPath $xpath, array $blocks, bool $guardOperatorNames = false): ?array
    {
        if (!$blocks) {
            $text = self::blockText($xpath, $xpath->document, true);
            return self::companyLines($text, $guardOperatorNames);
        }
        $companies = [];
        foreach ($blocks as $block) $companies[self::companyNameKey($block['name'], $guardOperatorNames)] = $block;
        return count($companies) === 1 ? reset($companies) : null;
    }

    private static function companyBlockText(\DOMXPath $xpath, \DOMElement $node, string $headings, bool $markCompanyWraps = false): string
    {
        $text = self::blockText($xpath, $node, true, $markCompanyWraps);
        if (!preg_match('/\A(?:'.$headings.')\h*(?::|\R|\z)/iu', $text)) return $text;
        // A heading can be wrapped in a layout div. Stay within its section and stop at the next heading.
        for ($block = $node; ; $block = $parent) {
            $siblings = $xpath->query('following-sibling::node()[self::* or self::text()[normalize-space()]]', $block);
            if ($siblings->length > 0) {
                $previousInline = false;
                $wraps = '';
                foreach ($siblings as $next) {
                    if (in_array($next->nodeName, ['section', 'article', 'aside', 'nav', 'header', 'footer', 'main', 'hr',
                        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'dt'], true)) break;
                    if ($markCompanyWraps && $next->nodeName === 'br') {
                        $wraps .= self::COMPANY_LINE_WRAP;
                        continue;
                    }
                    $piece = self::blockText($xpath, $next, true, $markCompanyWraps);
                    if (preg_match('/\A[\s,;:·|\/-]*\z/u', $piece)) continue;
                    $inline = $markCompanyWraps && !in_array($next->nodeName, self::TEXT_BREAK_ELEMENTS, true);
                    $text .= ($inline && $previousInline && $wraps !== '' ? $wraps : "\n").$piece;
                    $previousInline = $inline;
                    $wraps = '';
                    if (mb_strlen($text) > 400) break;
                }
                return $text;
            }
            $parent = $block->parentNode;
            if (!$parent instanceof \DOMElement || $parent->nodeName !== 'div' || self::blockText($xpath, $parent, true, $markCompanyWraps) !== $text) return $text;
        }
    }

    private static function label(string $value): ?string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        return $value !== '' && mb_strlen($value) <= 120 && !preg_match('/[<>@]|https?:/u', $value) ? $value : null;
    }

    /**
     * The site's name from its home page: og:site_name, else a home page title that is a name rather than a phrase
     * ("Månteatern Silverdal Molnby", "Molnby-Silverås Järnvägar"). Generic titles yield nothing.
     */
    public static function siteName(?array $home): ?string
    {
        if ($home === null) return null;
        $title = $home['siteName'] ?? $home['title'] ?? null;
        if ($title === null) return null;
        $first = trim(preg_split(self::TITLE_SEPARATOR, $title)[0]);
        // "Välkommen till ZX Förbundet" is a greeting, the name follows it.
        $first = trim(preg_replace('/^(?:välkommen\s+till|welkom\s+(?:bij|op)|willkommen\s+(?:bei|auf|im|in)|welcome\s+to|velkommen\s+til|tervetuloa|om|over|über|ueber|about|home|hem|start)\s+/iu', '', $first));
        // A name is mostly capitalised words; "De lichtste wolken en vliegers" is a slogan.
        $lower = preg_match_all('/(?:^|\s)(?!(?:och|og|und|van|von|der|de|den|het|en|&|of|the|zum|zur|im|am)\b)\p{Ll}/u', $first);
        // A name has a capital somewhere; "wolkendorf" is a slug.
        // "Horloge atelier" (a lowercase word after the first) is a description; "wolkendorf" is a slug.
        if ($lower > 0 || !preg_match('/\p{Lu}/u', $first)) return null;
        if (mb_strlen($first) < 3 || mb_strlen($first) > 60 || str_word_count($first) > 6 || preg_match('/[?!:]/u', $first)
            || preg_match('/^(?:home|start|startseite|startsida|hem|welkom|welcome|index|homepage|homepagina|hoofdpagina|forside|etusivu|startpagina)$/iu', $first)) return null;
        return $first;
    }

    /**
     * A private person's site: the copyright names two words without legal form, and the domain spells the surname.
     * Returns "Emil Musterbühler" for emilmusterbuehler.example with "© 2026 Emil Musterbühler"; anything weaker yields nothing.
     */
    public static function person(?array $home, string $host): ?string
    {
        if ($home === null) return null;
        $fold = static fn (string $v): string => preg_replace('/[^a-z]/', '', strtr(mb_strtolower($v), ['ä'=>'ae','ö'=>'oe','ü'=>'ue','ß'=>'ss','é'=>'e','è'=>'e','å'=>'a','ø'=>'o']));
        $label = $fold(explode('.', preg_replace('/^www\./i', '', $host))[0]);
        // Company evidence (a legal form on the home page) rules a person out; selling products alone does not.
        if (preg_match('/\b(?:GmbH|AG|UG|KG|OHG|AB|B\.V\.|BV|N\.V\.|Ltd|Inc|SA|S\.A\.|Oy|ApS|AS|e\.\s?V\.|e\.\s?K\.|KvK|Handelsregister|Org\.?\s?nr)\b/u',
            (string) ($home['text'] ?? '').' '.($home['title'] ?? ''))) return null;
        $named = static fn (?string $v): bool => is_string($v) && preg_match('/^\p{Lu}[\p{L}\'-]+\s+\p{Lu}[\p{L}\'-]+$/uD', trim($v)) === 1
            && !preg_match('/\b(?:Team|Group|Studio|Media|Design|Shop|Store|Verein)\b/iu', $v)
            // Organisation words: "Lunar Residence", "Nimbus Living", "Maan Kruis", "Kunstencentrum Wolkendam" are no persons.
            && !preg_match('/(?:centrum|center|centre|zentrum|residence|living|talent|kruis|kunst|hotel|camping|huis|haus|house|garden|tuin|mode|fashion|parts|service|bouw|auto|vakantie|reizen|travel|kado|kids|club|klub|stichting|stiftung|foundation|sport|yoga|beauty|wellness|praktijk|praxis|immobilien|architekt|leden|nederland|netherlands|holland|events|music|muziek|school|college|academy|akademie|gids|guide|national|beroep|vakantie|winkel|outlet|groep|group|verhuur|tent|fiets|bike|haven|hafen|marina|garage|bakker|slager|metzger|apotheek|apotheke|kliniek|klinik|theater|museum|kerk|kirche|antiek|antik|antique|antiquit|audio|sound|forum|news|notizie|nieuws|nyheter|noticias|funer|commerce|moments?\b|\bbio\b|mercearia|epicerie|épicerie|randonn|\bsim\b|simklubb|\binfo\b)/iu', $v)
            // An article in front ("La Lunallée", "Il Forno Lunare", "De Maanmolen") marks a name of a place or business, not a person.
            && !preg_match('/^(?:la|le|les|il|lo|gli|el|los|las|o|os|as|de|het|een|the|der|die|das|den|det)\h/iu', trim($v))
            && !preg_match('/^\p{Lu}{2,}\b/u', trim($v))
            // "Sir Cloudwick" or "Mister Moonframe" is a brand; a person's name has no title word in front.
            && !preg_match('/^(?:Sir|Mister|Mr|Mrs|Miss|Lady|Lord|Herr|Frau|Dr|Doctor|Dokter|Meneer|Mevrouw|Madame|Monsieur|Captain|King|Queen|Prince|Prins)\b/iu', trim($v));
        $holder = $home['copyrightHolder'] ?? null;
        if ($named($holder)) {
            [, $surname] = explode(' ', trim($holder), 2);
            if (strlen($fold($surname)) >= 3 && str_contains($label, $fold($surname))) return trim($holder);
        }
        // Without a copyright line: a home title that is exactly the name the domain spells ("Hendrik Voorbeeld" on hendrikvoorbeeld.example).
        $title = self::siteName($home);
        if ($named($title) && $fold($title) === $label) return trim($title);
        return null;
    }

    public function read(string $url, ?ContactResearchClaim $claim = null, bool $followRedirects = true, bool $preserveBlockBreaks = false,
        bool $includeSalutationOperator = false, array $salutationSiteNames = []): ?array
    {
        try {
            // Some hosters answer a narrow Accept header with 406, so ask like a browser does.
            // Redirects are followed only within the same site and to the same kind of page (e.g. /impressum to /impressum/);
            // a home page may move to its language start page or index file.
            $site = preg_replace('/^www\./i', '', (string) parse_url($url, PHP_URL_HOST));
            $url = self::sitePage($url, $site);
            if ($url === null) return null;
            $home = rtrim((string) parse_url($url, PHP_URL_PATH), '/') === '' && parse_url($url, PHP_URL_QUERY) === null;
            for ($hop = 0, $target = $url; ; ++$hop) {
                [$status, $headers, $html] = ContactResearchClaim::request($claim, self::REQUEST_SECONDS, fn () => $this->fetch($target));
                if ($status < 300 || $status >= 400) break;
                if (!$followRedirects) return null;
                $location = $headers['location'][0] ?? '';
                if (str_starts_with($location, '/') && !str_starts_with($location, '//')) $location = 'https://'.parse_url($target, PHP_URL_HOST).$location;
                $next = self::sitePage($location, $site);
                if ($next === null || $hop >= 2 || (!$home && self::sourceType($next) !== self::sourceType($url))) return null;
                $target = $next;
            }
            if ($html === null) return null;
            $html = self::utf8($html, $headers['content-type'][0] ?? '');
            if ($html === null || $html === '') return null;
            $xpath = self::pageXPath($html);
            if ($xpath === null) return null;
            $siteName = self::label((string) $xpath->evaluate('string(//meta[@property="og:site_name"]/@content)'));
            $title = self::label((string) $xpath->evaluate('string(//title)'));
            $emails = []; $identities = []; $evidence = []; $mailboxBlocks = [];
            $add = static function (string $email, string $quote, string $method, ?string $visibleText = null) use (&$emails, &$evidence): void {
                $email = trim($email);
                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || self::placeholder($email)) return;
                $mailbox = strtolower($email);
                $emails[$mailbox] = true;
                $evidence[$mailbox] ??= ['quote'=>self::excerpt($quote), 'method'=>$method];
                if ($visibleText !== null && !array_key_exists('literal_quote', $evidence[$mailbox])) {
                    $evidence[$mailbox]['literal_quote'] = self::literalAddressExcerpt($visibleText, $mailbox);
                }
            };
            self::removeHiddenElements($xpath);
            // A mailbox assembled from string parts ("info"+"@"+"example.org") is spelled for display against harvesting;
            // other script content, such as configuration or tracking values, is not published text.
            foreach ($xpath->query('//script[not(@src)]') as $node) {
                foreach (self::scriptAddresses($node->textContent) as [$email, $spelling]) $add($email, $spelling, 'script');
            }
            self::removeNonContentElements($xpath);
            $quoteText = self::normalizeQuoteWhitespace(self::blockText($xpath, $xpath->document, true));
            $text = self::normalizeWhitespace($quoteText);
            foreach ($xpath->query('//*[@data-cfemail] | //a[contains(@href, "/cdn-cgi/l/email-protection#")]') as $node) {
                // Cloudflare's email protection stores the visible address XOR-encoded in the page.
                $code = $node->hasAttribute('data-cfemail') ? $node->getAttribute('data-cfemail') : substr(strrchr($node->getAttribute('href'), '#'), 1);
                $email = self::cloudflare($code);
                if ($email !== null) {
                    $add($email, self::addressExcerpt(self::context($xpath, $node), $email), 'cfemail', $text);
                    $mailboxBlocks[strtolower($email)][] = self::blockContext($xpath, $node);
                }
            }
            $links = [];
            foreach ($xpath->query('//a[@href]') as $node) {
                $href = trim($node->getAttribute('href'));
                $anchor = trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
                $email = self::mailtoAddress($href);
                if ($email !== null) {
                    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || self::placeholder($email)) continue;
                    $mailbox = strtolower($email);
                    $add($email, self::addressExcerpt(self::context($xpath, $node), $mailbox, 'mailto:'), 'mailto', $text);
                    $mailboxBlocks[$mailbox][] = self::blockContext($xpath, $node);
                    if ($anchor !== '' && !preg_match('/^(?:e-?mail|mail|kontakt|contact|here)$/iD', $anchor)) $identities[$mailbox][] = ['name'=>$anchor, 'role'=>''];
                    // An imprint's director or legal representative is not automatically the mailbox owner.
                    $person = $xpath->query('ancestor::*[@itemtype="https://schema.org/Person" or @itemtype="http://schema.org/Person"][1]', $node)->item(0);
                    if ($person && $node->getAttribute('itemprop') === 'email') {
                        $name = trim((string) $xpath->evaluate('string(.//*[@itemprop="name"][1])', $person));
                        $role = trim((string) $xpath->evaluate('string(.//*[@itemprop="jobTitle"][1])', $person));
                        if ($name !== '') $identities[$mailbox][] = ['name'=>$name, 'role'=>$role];
                    }
                    continue;
                }
                if (count($links) >= 40) continue;
                $link = self::link($href, $url, $site);
                $kind = $link === null ? null : self::linkType($link, $anchor);
                if ($kind !== null && $link !== self::sitePage($url, $site)) $links[$link] ??= $kind;
            }
            // Use token boundaries so that a substring of an unusual mailbox cannot become a different proposal.
            preg_match_all(self::LITERAL_EMAIL, $quoteText, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [$email, $offset]) {
                $add($email, self::matchedExcerpt($quoteText, $email, $offset), 'text');
            }
            foreach (self::obfuscated($quoteText) as [$email, $quote]) $add($email, $quote, 'obfuscated');
            foreach (self::obfuscated($quoteText, maskedAt: true) as [$email, $quote]) {
                $mailbox = strtolower($email);
                if (isset($emails[$mailbox])) continue;
                $add($email, $quote, 'obfuscated');
                // Persist the result of the fresh check so older quotes retain their original meaning.
                if (isset($evidence[$mailbox])) $evidence[$mailbox]['masked_quote_address'] = $mailbox;
            }
            $hasForm = (bool) $xpath->evaluate('boolean(//form[.//textarea])');
            preg_match('/(?:©|\(c\)|Copyright)\s*(?:©\s*)?(?:\d{4}(?:\s*[-–]\s*\d{4})?\s*)?(?:by\s+)?(\p{Lu}[\p{L}\'-]+\s+\p{Lu}[\p{L}\'-]+)(?![\p{L}])/u', $text, $copyright);
            // Text per block (paragraph, list item, heading, cell, address): a name never runs across a block boundary.
            $blocks = $blockLinks = $blockSegments = $blockMailto = $blockContexts = $blockHeadings = $addressBlocks = $footerBlocks = [];
            $companyBlocks = ['operator'=>[], 'provider'=>[]];
            $salutationBlocks = $companyBlocks;
            $includeSalutationOperator = $includeSalutationOperator && self::sourceType($target) === 'imprint';
            $siteNameKeys = $includeSalutationOperator ? self::siteNameKeys([...$salutationSiteNames, $siteName, $title]) : [];
            $sectionHeadings = new \SplObjectStorage();
            // A footer can put its attribution directly next to a platform link.
            foreach ($xpath->query('//p|//li|//h1|//h2|//h3|//h4|//h5|//h6|//address|//td|//th|//dd|//dt|//figcaption|//span[not(*)]|//a[not(*)]|//footer[text()[normalize-space()]]|//div[not(.//p|.//li|.//div|.//h1|.//h2|.//h3|.//h4|.//h5|.//h6|.//address|.//table|.//dl|.//dt|.//dd|.//ul|.//ol|.//blockquote|.//pre|.//figure|.//section|.//article|.//main|.//nav|.//aside|.//header|.//footer|.//form)]') as $node) {
                $line = self::blockText($xpath, $node, $preserveBlockBreaks);
                if ($line === '') continue;
                if (in_array($node->nodeName, self::TEXT_BREAK_ELEMENTS, true)) {
                    foreach (['operator'=>self::OPERATOR_HEADING, 'provider'=>self::IMPRINT_HEADING] as $kind => $headings) {
                        if (!preg_match('/(?:^|\s)(?:'.$headings.')(?=\s|:|$)/iu', $line)) continue;
                        $declaration = self::companyBlockText($xpath, $node, $headings);
                        array_push($companyBlocks[$kind], ...self::labelledCompanyBlocks($declaration, $headings));
                        if ($includeSalutationOperator) {
                            $declaration = self::companyBlockText($xpath, $node, $headings, markCompanyWraps: true);
                            array_push($salutationBlocks[$kind], ...self::labelledCompanyBlocks($declaration, $headings, true, $siteNameKeys));
                        }
                    }
                }
                $sections = iterator_to_array($xpath->query(
                    'ancestor::*[self::html or self::body or self::main or self::section or self::article or self::aside or self::nav]', $node), false);
                $section = end($sections);
                if ($section !== false && preg_match('/^h([1-6])$/D', $node->nodeName, $headingMatch)) {
                    // A heading closes headings of the same or lower rank in its section.
                    $level = (int) $headingMatch[1];
                    $sectionHeadings[$section] = array_filter($sectionHeadings[$section] ?? [],
                        static fn (int $rank): bool => $rank < $level, ARRAY_FILTER_USE_KEY) + [$level=>$line];
                }
                if (str_contains($line, '@')) {
                    $mailboxContext = null;
                    foreach (array_keys($emails) as $mailbox) {
                        if (self::literalAddressOffset($line, $mailbox) !== null) {
                            $mailboxBlocks[$mailbox][] = $mailboxContext ??= self::blockContext($xpath, $node);
                        }
                    }
                }
                if (mb_strlen($line) > 400) continue;
                $blocks[$line] = $line;
                foreach (self::linkedSegments($node) as $segment => $segmentLinks) {
                    $blockSegments[$line][$segment] = [...($blockSegments[$line][$segment] ?? []), ...$segmentLinks];
                }
                if ($node->nodeName === 'address') $addressBlocks[] = $line;
                if ($xpath->evaluate('boolean(ancestor-or-self::*[self::footer or @role="contentinfo"])', $node)) $footerBlocks[$line] = true;
                $context = self::blockContext($xpath, $node, $preserveBlockBreaks, $contextHeading);
                $blockContexts[$line] = ($blockContexts[$line] ?? '').($preserveBlockBreaks ? "\n" : ' ').$context;
                if ($preserveBlockBreaks && $contextHeading !== null) $blockHeadings[$line][$contextHeading] = $contextHeading;
                foreach ($sections as $section) {
                    foreach ($sectionHeadings[$section] ?? [] as $heading) $blockHeadings[$line][$heading] = $heading;
                }
                foreach ($xpath->query('self::a[@href] | .//a[@href]', $node) as $anchor) {
                    $href = trim($anchor->getAttribute('href'));
                    $email = self::mailtoAddress($href);
                    if ($email !== null) $blockMailto[$line][strtolower($email)] = true;
                    $linkHost = ContactSourceEvidence::host(str_starts_with($href, '//') ? 'https:'.$href : $href);
                    if ($linkHost !== null) $blockLinks[$line][] = [$linkHost, self::blockText($xpath, $anchor)];
                }
                if (count($blocks) >= 400) break;
            }
            $imprintHeading = $xpath->query('//h1|//h2|//h3');
            $imprintProvider = null;
            foreach ($imprintHeading as $heading) {
                $label = self::blockText($xpath, $heading);
                if (!preg_match('/^(?:Impressum|Legal Notice|Colofon)$/iuD', $label)) continue;
                $first = $xpath->query('following::*[self::p or self::address][normalize-space()][1]', $heading)->item(0);
                if ($first !== null) $imprintProvider = [$label, self::blockText($xpath, $first)];
                break;
            }
            $operatorBlocks = $companyBlocks['operator'];
            $imprintCompany = self::imprintCompany($xpath, [...$companyBlocks['provider'], ...$operatorBlocks]);
            $operator = self::operator($text);
            if ($operator === null && $operatorBlocks && self::sourceType($target) === 'imprint') {
                $operator = $imprintCompany['name'] ?? null;
            }
            $salutationEvidence = [];
            if ($includeSalutationOperator) {
                $declared = $salutationBlocks['operator'] ?: $salutationBlocks['provider'];
                $company = self::imprintCompany($xpath, $declared, true);
                $unclear = false;
                $salutationEvidence['salutationOperator'] = isset($company['name'])
                    ? SalutationName::distinctiveLegalName($company['name'], $unclear)
                    : ($declared ? null : self::operator(self::blockText($xpath, $xpath->document, true), true, $unclear));
                if ($unclear) $salutationEvidence['salutationOperatorUnclear'] = true;
            }
            return ['url'=>$target, 'emails'=>$emails, 'identities'=>$identities, 'evidence'=>$evidence, 'links'=>$links, 'text'=>$text, 'form'=>$hasForm,
                'operator'=>$operator, 'operatorBlocks'=>$operatorBlocks, 'imprintCompany'=>$imprintCompany,
                'language'=>WriterContactDecision::pageLanguage($html), 'title'=>$title, 'siteName'=>$siteName, 'copyrightHolder'=>$copyright[1] ?? null,
                'blocks'=>array_values($blocks), 'blockLinks'=>$blockLinks, 'blockSegments'=>$blockSegments, 'blockMailto'=>$blockMailto,
                'blockContexts'=>$blockContexts, 'blockHeadings'=>$blockHeadings, 'footerBlocks'=>$footerBlocks,
                'mailboxBlocks'=>$mailboxBlocks, 'addressBlocks'=>$addressBlocks, 'imprintProvider'=>$imprintProvider] + $salutationEvidence;
        } catch (ContactResearchInterrupted $interruption) {
            throw $interruption;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function visibleText(string $html): string
    {
        $xpath = self::pageXPath($html);
        if ($xpath === null) return '';
        self::removeHiddenElements($xpath);
        self::removeNonContentElements($xpath);
        return self::pageText($xpath);
    }

    private static function pageXPath(string $html): ?\DOMXPath
    {
        $doc = new \DOMDocument();
        return $html !== '' && $doc->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
            ? new \DOMXPath($doc) : null;
    }

    private static function removeHiddenElements(\DOMXPath $xpath): void
    {
        foreach ($xpath->query('//*[@hidden or @aria-hidden="true" or @style]') as $node) {
            if ($node->hasAttribute('hidden') || $node->getAttribute('aria-hidden') === 'true'
                || self::hiddenByInlineStyle($node->getAttribute('style'))) {
                $node->parentNode?->removeChild($node);
            }
        }
    }

    private static function hiddenByInlineStyle(string $style): bool
    {
        $style = preg_replace('~/\*.*?\*/~s', '', strtolower($style)) ?? '';
        preg_match_all('/(?:^|;)\s*(display|visibility|content-visibility)\s*:\s*([^;!]+?)\s*(!\s*important\s*)?(?=;|$)/D',
            $style, $declarations, PREG_SET_ORDER);
        $values = $priorities = [];
        foreach ($declarations as $declaration) {
            [, $property, $value] = $declaration;
            $important = isset($declaration[3]);
            if (($priorities[$property] ?? false) && !$important) continue;
            $values[$property] = trim($value);
            $priorities[$property] = $important;
        }
        return ($values['display'] ?? null) === 'none'
            || in_array($values['visibility'] ?? null, ['hidden', 'collapse'], true)
            || ($values['content-visibility'] ?? null) === 'hidden';
    }

    private static function removeNonContentElements(\DOMXPath $xpath): void
    {
        foreach ($xpath->query('//script|//style|//template|//noscript|//head') as $node) $node->parentNode?->removeChild($node);
    }

    private static function pageText(\DOMXPath $xpath): string
    {
        $text = '';
        self::appendPageText($xpath->document, $text);
        return self::normalizeWhitespace($text);
    }

    private static function appendPageText(\DOMNode $node, string &$text, ?array &$anchors = null, bool $markCompanyWraps = false): void
    {
        if ($node instanceof \DOMText) {
            $text .= $anchors === null ? $node->textContent : (preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
            return;
        }
        if ($markCompanyWraps && $node instanceof \DOMElement && $node->tagName === 'br') {
            $text .= self::COMPANY_LINE_WRAP;
            return;
        }
        $break = $node instanceof \DOMElement && in_array($node->tagName, self::TEXT_BREAK_ELEMENTS, true);
        $separator = $anchors === null ? ' ' : "\n";
        if ($break) $text .= $separator;
        $start = strlen($text);
        foreach ($node->childNodes as $child) self::appendPageText($child, $text, $anchors, $markCompanyWraps);
        if ($anchors !== null && $node instanceof \DOMElement && $node->tagName === 'a' && $node->hasAttribute('href')) {
            $anchors[] = [$node, $start, strlen($text)];
        }
        if ($break) $text .= $separator;
    }

    private static function linkedSegments(\DOMNode $node): array
    {
        $text = '';
        $anchors = $segments = [];
        self::appendPageText($node, $text, $anchors);
        foreach (preg_split('/[|·•\n]/u', $text, -1, PREG_SPLIT_OFFSET_CAPTURE) ?: [] as [$part, $offset]) {
            $segment = trim(preg_replace('/\s+/u', ' ', $part) ?? '');
            if ($segment === '') continue;
            $segments[$segment] ??= [];
            foreach ($anchors as [$anchor, $start, $end]) {
                if ($start < $offset || $end > $offset + strlen($part)) continue;
                $href = trim($anchor->getAttribute('href'));
                $host = ContactSourceEvidence::host(str_starts_with($href, '//') ? 'https:'.$href : $href);
                if ($host === null || !preg_match('/\S/u', substr($text, $start, $end - $start), $first, PREG_OFFSET_CAPTURE)) continue;
                $label = trim(preg_replace('/\s+/u', ' ', substr($text, $start, $end - $start)) ?? '');
                $prefix = substr($text, $offset, $start + $first[0][1] - $offset);
                $labelStart = strlen(ltrim(preg_replace('/\s+/u', ' ', $prefix) ?? ''));
                $segments[$segment][] = [$host, $label, $labelStart];
            }
        }
        return $segments;
    }

    private function fetch(string $url): array
    {
        $response = $this->client->request('GET', $url, [
            'headers'=>['Accept'=>'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'], 'max_redirects'=>0,
            'timeout'=>4, 'max_duration'=>self::REQUEST_SECONDS, 'buffer'=>false,
            'on_progress'=>static function (int $received, int $size): void {
                if (max($received, $size) > self::MAX_BYTES) throw new \RuntimeException('oversize');
            },
        ]);
        try {
            $status = $response->getStatusCode();
            $headers = $response->getHeaders(false);
            $type = strtolower(trim(explode(';', $headers['content-type'][0] ?? '')[0]));
            if ($status !== 200 || !in_array($type, ['text/html', 'application/xhtml+xml'], true)) return [$status, $headers, null];
            $html = '';
            foreach ($this->client->stream($response, 4) as $chunk) {
                if ($chunk->isTimeout()) return [$status, $headers, null];
                $html .= $chunk->getContent();
                if (strlen($html) > self::MAX_BYTES) return [$status, $headers, null];
            }
            return [$status, $headers, $html];
        } finally {
            $response->cancel();
        }
    }

    /** UTF-8 text of a page; Latin-1 and Windows-1252 pages are converted, anything else that is not UTF-8 is refused. */
    private static function utf8(string $html, string $contentType): ?string
    {
        if (preg_match('/charset\s*=\s*["\']?([a-z0-9_-]+)/i', $contentType, $declared)
            || preg_match('/<meta[^>]+charset\s*=\s*["\']?([a-z0-9_-]+)/i', substr($html, 0, 4096), $declared)) {
            $charset = strtolower($declared[1]);
        }
        if (mb_check_encoding($html, 'UTF-8')) return $html;
        // A page declared as UTF-8 with a few stray bytes stays readable; the bytes are replaced.
        if (($charset ?? '') === 'utf-8') return mb_scrub($html, 'UTF-8');
        if (!in_array($charset ?? 'iso-8859-1', ['iso-8859-1','latin1','iso-8859-15','windows-1252','cp1252'], true)) return null;
        $html = mb_convert_encoding($html, 'UTF-8', ($charset ?? '') === 'iso-8859-15' ? 'ISO-8859-15' : 'Windows-1252');
        // The converted page must not tell the parser its old charset.
        return preg_replace('/(<meta[^>]+charset\s*=\s*["\']?)[a-z0-9_-]+/i', '${1}utf-8', $html, 1) ?? $html;
    }

    /** Compare an address with a page excerpt. Recognition of ∂ requires freshly fetched text. */
    public static function quoteContainsAddress(string $quote, string $address, bool $freshPage = false): bool
    {
        if (self::literalAddressOffset($quote, $address) !== null) return true;
        foreach ([...self::obfuscated($quote), ...self::scriptAddresses($quote)] as [$found]) {
            if (strcasecmp($found, $address) === 0) return true;
        }
        if ($freshPage) {
            foreach (self::obfuscated($quote, maskedAt: true) as [$found]) {
                if (strcasecmp($found, $address) === 0) return true;
            }
        }
        return false;
    }

    private static function literalAddressOffset(string $text, string $address, bool $requireRightBoundary = false,
        bool $caseSensitiveLocalPart = false): ?int
    {
        $mailbox = $caseSensitiveLocalPart ? self::exactMailboxPattern($address) : '(?i:'.preg_quote($address, '/').')';
        if ($mailbox === null) return null;
        return preg_match('/'.self::literalAddressPattern($mailbox, $requireRightBoundary).'/',
            $text, $match, PREG_OFFSET_CAPTURE) === 1 ? $match[0][1] : null;
    }

    /** @return array{string, string}|null The normalized quote and the mailbox as published. */
    public static function literalQuoteMatch(string $quote, string $address, ?string $text = null): ?array
    {
        $quote = self::normalizeWhitespace($quote);
        $mailbox = self::exactMailboxPattern($address);
        if ($mailbox === null || preg_match('/\p{Cc}/u', $quote)) return null;
        $pattern = self::literalAddressPattern($mailbox);
        if (preg_match('/'.$pattern.'/', $quote, $match, PREG_OFFSET_CAPTURE) !== 1) return null;
        [$spelling, $offset] = $match[0];
        if ($text === null) return [$quote, $spelling];

        $prefix = substr($quote, 0, $offset);
        $suffix = substr($quote, $offset + strlen($spelling));
        $text = self::normalizeWhitespace($text);
        for ($start = 0; ($position = stripos($text, $quote, $start)) !== false; $start = $position + 1) {
            $mailboxOffset = $position + $offset;
            if (substr($text, $position, $offset) === $prefix
                && substr($text, $mailboxOffset + strlen($spelling), strlen($suffix)) === $suffix
                && preg_match('/\G'.$pattern.'/', $text, $match, offset: $mailboxOffset) === 1) {
                return [substr($text, $position, strlen($quote)), $match[0]];
            }
        }
        return null;
    }

    private static function exactMailboxPattern(string $address): ?string
    {
        $at = strrpos($address, '@');
        if ($at === false) return null;
        return preg_quote(substr($address, 0, $at + 1), '/').'(?i:'.preg_quote(substr($address, $at + 1), '/').')';
    }

    private static function literalAddressPattern(string $mailbox, bool $requireRightBoundary = false): string
    {
        // A truncated page can end at the address or at the dot before another domain label.
        $boundary = $requireRightBoundary ? '(?=\.*[^a-z0-9_.-])' : self::EMAIL_RIGHT_BOUNDARY;
        return '(?i:'.self::EMAIL_LEFT_BOUNDARY.')'.$mailbox.'(?i:'.$boundary.')';
    }

    private static function normalizeWhitespace(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '', ' ');
    }

    private static function normalizeQuoteWhitespace(string $text): string
    {
        return trim(preg_replace(['/\h*\n(?:\h*\n)*\h*/u', '/\h+/u'], ["\n", ' '], $text) ?? '');
    }

    public static function literalAddressExcerpt(string $text, string $address, bool $requireRightBoundary = false,
        bool $caseSensitiveLocalPart = false): ?string
    {
        $text = self::normalizeWhitespace($text);
        $offset = self::literalAddressOffset($text, $address, $requireRightBoundary, $caseSensitiveLocalPart);
        if ($offset === null) return null;
        return mb_strlen($text, 'UTF-8') <= 320 ? $text : self::matchedExcerpt($text, $address, $offset);
    }

    private static function scriptAddresses(string $text): array
    {
        preg_match_all('/(["\'])([a-z0-9._%+-]{1,64})\1\s*\+\s*(["\'])@\3\s*\+\s*(["\'])([a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,24})\4/i', $text, $parts, PREG_SET_ORDER);
        return array_map(static fn (array $part): array => [$part[2].'@'.$part[5], $part[0]], array_slice($parts, 0, 5));
    }

    /** An address spelled out against harvesting: "info (at) example (dot) org", "info[at]example.org", "info [ät] example [punkt] de". */
    private static function obfuscated(string $text, bool $maskedAt = false): array
    {
        if ($maskedAt && !str_contains($text, '∂')) return [];
        $at = $maskedAt ? '\s*∂\s*'
            : '(?:\s*[\[\(\{]\s*(?:at|ät|@|ad)\s*[\]\)\}]\s*|\s+(?:at|AT)\s+(?=[a-z0-9-]+\s+(?:dot|DOT|punkt|Punkt)\s))';
        $dot = '(?:\s*[\[\(\{]\s*(?:dot|punkt|punto|point|\.)\s*[\]\)\}]\s*|\s+(?:dot|DOT|punkt|Punkt)\s+|\.)';
        $local = $maskedAt ? self::EMAIL_LOCAL_CHAR : '[a-z0-9._%+-]';
        $left = $maskedAt ? self::MASKED_EMAIL_LEFT_BOUNDARY : '(?<!'.$local.')';
        // Masked addresses must end at a real boundary: no letter (incl. umlauts), digit or hyphen, and no further domain label.
        $right = $maskedAt ? '(?![\p{L}\p{N}_-]|\.[\p{L}\p{N}])' : '(?![a-z0-9-])';
        preg_match_all('/'.$left.'('.$local.'{1,64})'.$at.'((?:[a-z0-9-]{1,63}'.$dot.'){1,4}[a-z]{2,24})'.$right.'/iu',
            $text, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $emails = [];
        foreach (array_slice($found, 0, 10) as $match) {
            [$whole, $offset] = $match[0];
            $domain = preg_replace('/'.$dot.'/iu', '.', $match[2][0]);
            $email = $match[1][0].'@'.$domain;
            // Words alone ("we are at home dot ...") need a common top-level domain; brackets already mark the spelling.
            if (!preg_match('/[\[\(\{]/', $whole) && !preg_match('/\.(?:de|at|ch|li|lu|nl|be|se|no|dk|fi|is|fr|it|es|eu|uk|com|org|net|info|biz|io)$/iD', $domain)) continue;
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) $emails[] = [$email, self::matchedExcerpt($text, $whole, $offset)];
        }
        return $emails;
    }

    private static function cloudflare(string $code): ?string
    {
        if (!preg_match('/^(?:[0-9a-f]{2}){4,128}$/iD', $code)) return null;
        $key = hexdec(substr($code, 0, 2));
        $email = '';
        for ($i = 2; $i < strlen($code); $i += 2) $email .= chr(hexdec(substr($code, $i, 2)) ^ $key);
        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /** Sample addresses of forms and templates ("ihre@email.example", "name@example.com") are no contact. */
    private static function placeholder(string $email): bool
    {
        [$local, $domain] = explode('@', strtolower($email), 2) + [1 => ''];
        return (bool) preg_match('/(?:^|\.)(?:beispiel|domain|yourdomain|ihredomain|deinedomain|mustermann|email|e-mail|sentry|wixpress|sentry-next)\.[a-z]+$/D', $domain)
            || preg_match('/\.(?:png|jpe?g|gif|webp|svg|css|js)$/D', $domain)
            || in_array($local, ['your','yourname','you','ihre','ihrname','deine','name','vorname.nachname','max.mustermann','firstname.lastname','user','username'], true);
    }

    /** The text around an element: its block's text, so that the quote shows how the page presents the address. */
    private static function context(\DOMXPath $xpath, \DOMNode $node): string
    {
        for ($block = $node, $depth = 0; $block->parentNode !== null && $depth < 3 && mb_strlen(trim($block->textContent)) < 40; ++$depth) $block = $block->parentNode;
        return self::blockText($xpath, $block, true);
    }

    private static function mailtoAddress(string $href): ?string
    {
        return strncasecmp($href, 'mailto:', 7) === 0 ? rawurldecode(explode('?', substr($href, 7), 2)[0]) : null;
    }

    private static function blockText(\DOMXPath $xpath, \DOMNode $node, bool $preserveBreaks = false, bool $markCompanyWraps = false): string
    {
        if ($preserveBreaks) {
            $text = '';
            $anchors = [];
            self::appendPageText($node, $text, $anchors, $markCompanyWraps);
            return trim(preg_replace('/[^\S\n\x0B]+/u', ' ', $text) ?? '');
        }
        $parts = array_map(static fn (\DOMNode $part): string => $part->textContent, iterator_to_array($xpath->query('.//text()', $node)));
        return trim(preg_replace('/\s+/u', ' ', implode(' ', $parts)) ?? '');
    }

    private static function blockContext(\DOMXPath $xpath, \DOMNode $node, bool $preserveBreaks = false, ?string &$headingText = null): string
    {
        $block = $xpath->query('ancestor-or-self::*[self::p or self::li or self::address or self::dd or self::td or self::div][1]', $node)->item(0) ?? $node;
        $context = self::blockText($xpath, $block, $preserveBreaks);
        $headingText = null;
        for ($container = $block, $depth = 0; $container instanceof \DOMElement && $depth < 3; $container = $container->parentNode, ++$depth) {
            if (in_array($container->nodeName, ['main', 'body', 'html'], true)) break;
            $heading = $xpath->query('preceding-sibling::*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6 or self::dt][1]', $container)->item(0);
            if ($heading !== null) {
                $headingText = self::blockText($xpath, $heading);
                return $preserveBreaks ? $context : $headingText.' '.$context;
            }
        }
        return $context;
    }

    private static function addressExcerpt(string $context, string $address, string $prefix = ''): string
    {
        $proof = $prefix.$address;
        $context = self::normalizeQuoteWhitespace($context);
        $end = max(0, 237 - mb_strlen($proof, 'UTF-8'));
        return self::excerptSlice($context, 0, $end).' ('.$proof.')';
    }

    private static function excerpt(string $value): string
    {
        $value = self::normalizeQuoteWhitespace(mb_scrub($value, 'UTF-8'));
        return mb_strlen($value, 'UTF-8') > 240 ? self::excerptSlice($value, 0, 240).'…' : $value;
    }

    private static function matchedExcerpt(string $text, string $match, int $byteOffset): string
    {
        $start = max(0, mb_strlen(substr($text, 0, $byteOffset), 'UTF-8') - 100);
        return self::excerptSlice($text, $start, $start + mb_strlen($match, 'UTF-8') + 200);
    }

    private static function excerptSlice(string $text, int $start, int $end): string
    {
        // Translate character boundaries to byte offsets for the entity regex and final slice.
        $startByte = strlen(mb_substr($text, 0, $start, 'UTF-8'));
        $endByte = strlen(mb_substr($text, 0, $end, 'UTF-8'));
        $startByte = self::entityAcross($text, $startByte)[1] ?? $startByte;
        $endByte = self::entityAcross($text, $endByte)[0] ?? $endByte;
        return trim(substr($text, $startByte, max(0, $endByte - $startByte)));
    }

    private static function entityAcross(string $text, int $cut): ?array
    {
        $start = strrpos(substr($text, 0, $cut), '&');
        if ($start === false || !preg_match('/\G&(?:[a-zA-Z0-9]+|#[0-9]+|#[xX][0-9a-fA-F]+);/', $text, $entity, 0, $start)) {
            return null;
        }
        $end = $start + strlen($entity[0]);
        return $end > $cut ? [$start, $end] : null;
    }

    /** A same-site https link (http links of the site are read over https), without fragment. */
    private static function link(string $href, string $base, string $site): ?string
    {
        if ($href === '' || strlen($href) > 1000 || preg_match('/^(?:javascript|tel|data|ftp):/i', $href) || str_starts_with($href, '#')) return null;
        $href = strtok($href, '#');
        if ($href === false || $href === '') return null;
        if (preg_match('~^https?://~i', $href)) $absolute = preg_replace('~^http://~i', 'https://', $href);
        elseif (str_starts_with($href, '//')) $absolute = 'https:'.$href;
        elseif (str_starts_with($href, '/')) $absolute = 'https://'.parse_url($base, PHP_URL_HOST).$href;
        else {
            $dir = (string) parse_url($base, PHP_URL_PATH);
            $dir = str_ends_with($dir, '/') ? $dir : (str_contains($dir, '/') ? substr($dir, 0, strrpos($dir, '/') + 1) : '/');
            $path = $dir.preg_replace('~^\./~', '', $href);
            // Resolve "../" segments of relative links before the page check refuses them.
            for ($previous = ''; $previous !== $path; ) { $previous = $path; $path = preg_replace('~/(?!\.\./)[^/]+/\.\./~', '/', $path, 1); }
            $absolute = 'https://'.parse_url($base, PHP_URL_HOST).$path;
        }
        return self::sitePage($absolute, $site);
    }

    /**
     * The site's own imprint, contact and privacy pages: those its home page links (by path or link text), else fixed paths.
     * Each page is read once; addresses keep their page and a quote. Requests: the home page, at most four linked pages,
     * then fixed paths of the country domain, together at most eight pages.
     * Pages are read lazily, so a caller that stops at the first address sends no further request.
     *
     * @return \Generator<int, array{url:string,type:string,page:array,siteNames:list<string>}>
     */
    public function ownPages(string $hostname, ?ContactResearchClaim $claim = null): \Generator
    {
        if (!self::validHost($hostname)) return;
        $start = 'https://'.$hostname.'/';
        $home = $this->read($start, $claim);
        $homeNames = array_values(array_filter([$home['siteName'] ?? null, $home['title'] ?? null]));
        $linked = [];
        foreach (['imprint'=>2, 'contact_page'=>2, 'operator_page'=>1] as $kind => $limit) {
            $pages = array_keys(array_filter($home['links'] ?? [], static fn (string $type): bool => $type === $kind));
            foreach (array_slice($pages, 0, $limit) as $page) $linked[$page] = $kind;
        }
        $linked = array_slice($linked, 0, 4, true);
        $fallbacks = [];
        foreach (self::fallbackPaths($hostname) as $path) $fallbacks['https://'.$hostname.'/'.$path] = self::sourceType('https://'.$hostname.'/'.$path) ?? 'operator_page';
        // A contact page or imprint outranks privacy, including when the home page links only to privacy.
        $linked = array_slice($linked + $fallbacks, 0, self::MAX_PAGES, true);
        uasort($linked, static fn (string $a, string $b): int => ContactSelection::sourceRank($a) <=> ContactSelection::sourceRank($b));
        foreach ($linked as $page => $kind) {
            $content = $this->read($page, $claim);
            if ($content !== null) {
                $siteNames = array_values(array_unique(array_filter([$content['siteName'], $content['title'], ...$homeNames])));
                yield ['url'=>$content['url'], 'type'=>$kind, 'page'=>$content, 'siteNames'=>$siteNames];
            }
        }
        if ($home !== null) yield ['url'=>$home['url'], 'type'=>'operator_page', 'page'=>$home, 'siteNames'=>$homeNames];
    }

    /**
     * Addresses an imprint credits to its web agency, hoster or photographer, unless they are on the site's own domain.
     * The quote before the address names the credit ("Webdesign: Agentur GmbH, info@agentur.example").
     */
    public static function credited(string $quote, string $email, string $host, bool $mailboxContext = false): bool
    {
        $site = \App\Value\RegistrableDomain::forHost(preg_replace('/^www\./', '', $host)) ?? $host;
        $mail = strtolower(substr(strrchr($email, '@'), 1));
        if ((\App\Value\RegistrableDomain::forHost($mail) ?? $mail) === $site) return false;
        $credit = '\\b(?:Web[ -]?design|Umsetzung|Realisierung|Programmierung|Hosting|Gehostet|Konzeption|Gestaltung|Bildnachweis|Fotos?|Fotografie|Design(?:ed)? by|Technische Umsetzung|Webagentur|Agentur|Datenschutzbeauftragte[rn]?|Aufsichtsbehörde|Webbureau|ontwerp|gemaakt door|Webbyrå)\\b';
        $before = mb_substr($quote, 0, (int) mb_stripos($quote, explode('@', $email)[0]));
        if (preg_match('/'.$credit.'/iu', mb_substr($before, -120))) return true;

        if (!$mailboxContext) {
            $offset = self::literalAddressOffset($quote, $email);
            if ($offset === null) return false;
            // A parenthetical right after the address ("(nur für Webdesign)") also marks it as a credit.
            if (preg_match('/^\s*(?:\(|[–—:-])[^)\n]{0,80}'.$credit.'/iu', substr($quote, $offset + strlen($email)))) return true;
            return preg_match('/'.$credit.'/iu', mb_substr(substr($quote, 0, $offset), -120)) === 1;
        }

        // Mailbox-specific evidence can be a heading without a literal address, for example beside a mailto link.
        preg_match_all(self::LITERAL_EMAIL, $quote, $addresses, PREG_OFFSET_CAPTURE);
        if (!$addresses[0]) return preg_match('/'.$credit.'/iu', $quote) === 1;
        $start = 0;
        foreach ($addresses[0] as [$address, $offset]) {
            $end = $offset + strlen($address);
            if (strcasecmp($address, $email) === 0 && (preg_match('/'.$credit.'/iu', substr($quote, $start, $offset - $start))
                || preg_match('/^\s*(?:\(|[–—:-])[^)\n]{0,80}'.$credit.'/iu', substr($quote, $end)))) return true;
            $start = $end;
        }
        return false;
    }
}
