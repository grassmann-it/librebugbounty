<?php

declare(strict_types=1);

namespace App\Service;

use App\Value\RegistrableDomain;

final class CarrierMailbox
{
    private const CONTEXT = '/\b(?:locaties?|locations?|Standorte?n?|vestiging(?:en)?|filia(?:al|len)|campus(?:es)?|parkeren|parkings?|partners?|klant(?:en)?|Kund(?:e|en)|customers?)\b/iu';
    private const PERSON = '\p{Lu}[\p{L}\x{2019}\x27-]+(?:\s+(?:(?:van|von|de|der|den|ten|ter|zu|da|di|del|della)\s+){0,2}\p{Lu}[\p{L}\x{2019}\x27-]+){1,2}';
    private const OWNER = 'Inhaber(?:in)?|Eigentümer(?:in)?|eigenaar|owner|proprietor';
    private const OPERATOR = 'Betreiber(?:in)?|Diensteanbieter(?:in)?|Anbieter(?:in)?|Herausgeber(?:in)?|Medieninhaber(?:in)?|exploitant|operator|legal\s+provider';

    public static function source(array $contact, array $result, string $provider): array
    {
        return match ($provider) {
            'security_txt', 'published_page' => [$result['source'] ?? null, $result['metadata']['local_page'] ?? null],
            ContactRouteService::OPERATOR_MANUAL => [$contact['source'] ?? null, PublishedContactPage::sourceType($contact['source'] ?? '')],
            'ai_web' => [$contact['ai_web']['source'] ?? null, $contact['ai_web']['source_type'] ?? null],
            default => [null, null],
        };
    }

    public static function assess(string $host, string $address, ?string $url, ?string $type, string $quote,
        ?array $page = null): array
    {
        $reject = static fn (string $reason, string $evidence = ''): array => ['exclusion'=>$reason, 'evidence'=>mb_substr($evidence, 0, 300)];
        if (!filter_var($address, FILTER_VALIDATE_EMAIL)) return $reject('not_email');
        $mailHost = strtolower(substr(strrchr($address, '@'), 1));
        $mailSite = RegistrableDomain::forHost($mailHost) ?? $mailHost;
        if ($mailSite === (RegistrableDomain::forHost($host) ?? $host)) return $reject('same_domain');
        $mailbox = strtolower($address);
        $mailboxBlocks = [$quote, ...($page['mailboxBlocks'][$mailbox] ?? [])];
        foreach ($mailboxBlocks as $block) {
            if (PublishedContactPage::credited($block, $mailbox, $host, mailboxContext: true)) {
                return $reject('agency_credit', $block);
            }
        }
        if (ContactSelection::freemail($mailSite)) return $reject('freemail');
        if (!in_array($type, ['contact_page', 'imprint'], true) || !($url = PublishedContactPage::sitePage($url, $host))) {
            return $reject('no_own_contact_page');
        }

        foreach ($mailboxBlocks as $block) {
            if (self::excluded($block)) {
                return $reject('contact_context', $block);
            }
        }
        if ($page !== null && !isset($page['emails'][$mailbox])) return $reject('address_not_on_page');

        $site = self::siteFromTitle($page['title'] ?? '', $host) ?? PublishedContactPage::siteName($page);
        $label = self::fold(explode('.', $mailSite)[0]);
        if ($type === 'imprint' && isset($page['imprintProvider'])) {
            [$heading, $providerBlock] = $page['imprintProvider'];
            $proof = self::imprintProvider($url, $heading, $providerBlock, $mailbox, $label, $site);
            if ($proof !== null) return $proof;
        }
        $blocks = array_unique([...($page['blocks'] ?? []), ...($quote !== '' ? [$quote] : [])]);
        foreach ($blocks as $raw) {
            $block = mb_substr($raw, 0, 300);
            if (self::excluded($block) || self::excluded($page['blockContexts'][$raw] ?? '')
                || PublishedContactPage::credited($block, $mailbox, $host)) continue;
            $links = $page['blockLinks'][$raw] ?? [];
            if (preg_match('/(?:^|[.!?]\s+)(?:'.self::OWNER.')\s*[:–-]?\s+(?<name>'.self::PERSON.')/iu', $block, $owner)
                && self::personMatches($owner['name'], $label)) {
                return self::proof($url, $type, $owner['name'], 'owner', $block, $site);
            }
            if (preg_match('/^(?:'.self::OPERATOR.')\s*:\s*(?<name>'.self::PERSON.')/iu', $block, $operator)
                && self::personMatches($operator['name'], $label)) {
                return self::proof($url, $type, $operator['name'], 'owner', $block, $site);
            }
            $relation = self::organisation($block, $host, $site, $type, $page['operator'] ?? null);
            if ($relation === null) continue;
            [$name, $role, $subject] = $relation;
            if (self::matches($name, $label, $mailSite, $links, $mailboxBlocks, $mailbox)) {
                return self::proof($url, $type, $name, $role, $block, $subject ?? $site);
            }
        }
        return $reject('no_carrier_evidence');
    }

    public static function stored(string $host, string $address, array $contact, array $result, string $provider): array
    {
        [$url, $type] = self::source($contact, $result, $provider);
        return $contact['carrier'] ?? self::assess($host, $address, $url, $type, self::quote($contact));
    }

    public static function quote(array $contact): string
    {
        return (string) ($contact['quote'] ?? $contact['ai_web']['quote'] ?? '');
    }

    public static function fromPage(string $host, array $contact, string $url, string $type, array $page): array
    {
        if ($contact['channel'] !== 'email') return $contact;
        $assessment = self::assess($host, $contact['value'], $url, $type, self::quote($contact), $page);
        $exclusion = $assessment['exclusion'] ?? null;
        if ($exclusion === 'agency_credit') return $contact + ['carrier'=>$assessment];
        if ($exclusion === 'same_domain' || !in_array($type, ['imprint', 'contact_page'], true)) return $contact;
        foreach ($page['addressBlocks'] ?? [] as $block) {
            if (PublishedContactPage::quoteContainsAddress($block, $contact['value'], freshPage: true)) {
                return $contact + ['contact_block'=>true, 'carrier'=>$assessment];
            }
        }
        foreach ($page['mailboxBlocks'][strtolower($contact['value'])] ?? [] as $block) {
            if (ContactSourceEvidence::contactBlockContext($block)) {
                return $contact + ['contact_block'=>true, 'carrier'=>$assessment];
            }
        }
        return $contact + ['carrier'=>$assessment];
    }

    private static function excluded(string $text): bool
    {
        // Ignore domains in the context, but keep role addresses such as parking@.
        $text = preg_replace('~https?://\S+|(?<=[\w.+-])@[a-z0-9.-]+~iu', '', $text) ?? '';
        return preg_match(self::CONTEXT, $text) === 1;
    }

    private static function imprintProvider(string $url, string $heading, string $block, string $address, string $label, ?string $site): ?array
    {
        if (self::excluded($block)) return null;
        $quote = mb_substr($heading.' '.$block, 0, 300);
        // The provider's own introductory address block can expand an abbreviated mailbox domain.
        preg_match_all('/[\w.+-]+@[a-z0-9.-]+\.[a-z]{2,63}\b/i', $quote, $emails);
        if (array_unique(array_map('strtolower', $emails[0])) !== [$address]) return null;
        if (preg_match('/^(\p{Lu}[^:;!?@\d]{2,110}?\b(?:gGmbH|GmbH|mbH|AG|GbR|KG|SE|Ltd|B\.V\.|Stiftung))(?=\s|$)/u', $block, $m)) {
            return self::proof($url, 'imprint', $m[1], 'operator', $quote, $site);
        }
        $person = preg_split('/\s+(?:e-?mail|tel|contact|kontakt|adres[se]*|\S+@)\b/i', $block, 2)[0];
        $person = trim($person, ' ,:;');
        return self::personMatches($person, $label) ? self::proof($url, 'imprint', $person, 'owner', $quote, $site) : null;
    }

    private static function organisation(string $block, string $host, ?string $site, string $type, ?string $imprintOperator): ?array
    {
        if (preg_match('/^(?:(?<subject>.+?)\s+is\s+)?(?:een\s+)?(?<name>[\p{L}\p{N}&. -]+?)\s+school[.!]?$/iu', $block, $m)
            && $m['subject'] !== '' && self::siteMatches($m['subject'], $host, $site)) {
            return [ucfirst(trim($m['name'])), 'school_board', $m['subject']];
        }
        $patterns = [
            'school_board'=>'schoolbestuur|school\s+board|Schulträger|(?:het\s+)?bestuur',
            'parent'=>'onderdeel\s+van|maakt\s+deel\s+uit\s+van|part\s+of|Teil\s+(?:der|des|von)|ein\s+Unternehmen\s+(?:der|von)|Träger(?:organisation)?',
            'operator'=>'operated\s+by|owned\s+by|betrieben\s+von|'.self::OPERATOR,
        ];
        foreach ($patterns as $role => $pattern) {
            if (!preg_match('/^(?:(?<subject>[^:;.!?]{1,80}?)\s+)?\b(?:'.$pattern.')\b\s*[:–-]?\s+(?<name>.+)$/iu', $block, $m)) continue;
            $subject = trim(preg_replace('/\s+(?:is|ist|wordt|wird|belongs\s+to)$/iu', '', $m['subject']));
            if ($subject !== '' && !self::siteMatches($subject, $host, $site)) continue;
            if (($name = self::name($m['name'])) !== null) return [$name, $role, $subject !== '' && self::siteMatches($subject, $host, null) && !self::genericSite($subject) ? $subject : null];
        }
        if (preg_match('/^(?:de\s+)?(?<name>Stichting\s+.+)$/iu', $block, $m) && ($name = self::name($m['name'])) !== null) {
            return [$name, self::isSchool($site, $host) ? 'school_board' : 'parent', null];
        }
        if ($type === 'imprint' && $imprintOperator !== null && mb_stripos($block, $imprintOperator) !== false) {
            return [$imprintOperator, 'operator', null];
        }
        return null;
    }

    private static function name(string $raw): ?string
    {
        $raw = preg_split('/\s*[,;:!?|]|\s+[–—]\s+|\.(?=\s|$)|\s+(?:https?:\/\/|www\.|[^\s]+@|\d{3,}|e-?mail\b|tel\b|address\b|adres\b|contact\b|aus\b|uit\b|and\b|which\b|that\b)/iu', $raw, 2)[0];
        $name = trim($raw);
        return preg_match('/^[\p{L}\p{N}][\p{L}\p{N}\s&.\x{2019}\x27()\-]{1,119}$/uD', $name) ? $name : null;
    }

    private static function matches(string $name, string $label, string $mailSite, array $links, array $mailboxBlocks, string $address): bool
    {
        $folded = self::fold($name);
        if (strlen($label) >= 3 && str_contains($folded, $label)) return true;
        foreach ($links as [$linkHost, $anchor]) {
            $anchor = self::fold($anchor);
            if ((RegistrableDomain::forHost($linkHost) ?? $linkHost) === $mailSite
                && (strlen($anchor) >= 3 && str_contains($folded, $anchor) || $anchor === self::fold($mailSite))) return true;
        }
        // The named organisation can also appear next to its address in a separate contact block.
        $adjacent = '/'.preg_quote($name, '/').'\s*[,;:–-]?\s*(?:(?:e-?mail(?:adres)?|contact|kontakt)\s*:?\s*)?\(?(?:mailto:)?'
            .preg_quote($address, '/').'(?![\w.-])/iu';
        foreach ($mailboxBlocks as $block) {
            if (preg_match($adjacent, $block)) return true;
        }
        return false;
    }

    private static function personMatches(string $person, string $label): bool
    {
        return preg_match('/^'.self::PERSON.'$/uD', $person) === 1 && self::fold($person) === $label
            && !preg_match('/\b(?:Stichting|Stiftung|Foundation|Group|Team|Media|Studio|Agency|GmbH|BV|AG|Ltd|Inc|LLC|eG|KG)\b/iu', $person);
    }

    private static function fold(string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtr(mb_strtolower($name), ['ä'=>'ae','ö'=>'oe','ü'=>'ue','ß'=>'ss','é'=>'e','è'=>'e','å'=>'a','ø'=>'o']));
    }

    private static function genericSite(string $subject): bool
    {
        return preg_match('/^(?:this\s+(?:site|website|school)|our\s+(?:site|website|school)|deze\s+(?:site|website|school)|onze\s+school|diese\s+(?:Website|Seite|Schule)|die\s+(?:Website|Schule)|wir|we)$/iuD', $subject) === 1;
    }

    private static function siteMatches(string $subject, string $host, ?string $site): bool
    {
        $label = self::fold(explode('.', RegistrableDomain::forHost($host) ?? $host)[0]);
        $name = self::fold(preg_replace('/^(?:basisschool|primary school|grundschule)\s+/iu', '', $subject));
        return self::genericSite($subject) || $name === $label || ($site !== null && self::fold($subject) === self::fold($site))
            || (strlen($name) >= 6 && str_starts_with($label, $name));
    }

    private static function siteFromTitle(string $title, string $host): ?string
    {
        foreach (preg_split('/\s+[|–—-]\s+/u', $title) as $part) {
            if (self::siteMatches($part, $host, null)) return trim($part);
        }
        return EmailWritingBlocks::brand($title, $host);
    }

    private static function isSchool(?string $site, string $host): bool
    {
        return preg_match('/school|college|\bsbo\b/iu', $site ?? $host) === 1;
    }

    private static function proof(string $url, string $type, string $name, string $role, string $evidence, ?string $site): array
    {
        return ['origin'=>['url'=>$url, 'type'=>$type, 'mailboxRole'=>$role === 'owner' ? 'owner' : 'parent',
            'mailboxOrg'=>$name, 'mailboxOrgName'=>$name, 'mailboxRelationship'=>$role, 'mailboxEvidence'=>$evidence,
            'carrierSite'=>$site] + ($role === 'owner' ? ['person'=>$name] : [])];
    }
}
