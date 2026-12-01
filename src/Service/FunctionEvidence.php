<?php

declare(strict_types=1);

namespace App\Service;

use DOMDocument;
use DOMElement;
use DOMText;
use DOMXPath;

final class FunctionEvidence
{
    private const JSON_LIMIT = 600;
    private const PAGER_TEXT = '/^\s*[«‹←›»→]*\s*(?:volgende|vorige|next|previous|weiter|zurück|nästa|næste)\s*[«‹←›»→]*\s*$/iu';

    /** @return array<string, array> Evidence keyed by the affected form or query parameter. */
    public static function extract(string $html, string|array|null $parameters, bool $requireBoundAction = false,
        ?string $scopeHost = null): array
    {
        $names = array_fill_keys(array_filter((array) $parameters, static fn ($name) =>
            is_string($name) && FindingAnalysis::safeParameter($name)), []);
        if (!$names || trim($html) === '') return [];

        $document = new DOMDocument();
        if (!@$document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) return [];
        $xpath = new DOMXPath($document);
        $visible = '[not(ancestor::template or ancestor::noscript or ancestor::svg)]';
        $labels = [];
        foreach ($xpath->query('//label[@for]'.$visible) as $label) {
            $labels[$label->getAttribute('for')] ??= self::nodeText($label);
        }

        $evidence = $names;
        $links = $numeric = $anchors = $pageValues = $fields = [];
        $heading = '';
        $formHeadings = new \SplObjectStorage();
        $formActions = new \SplObjectStorage();
        foreach ($xpath->query('(//h1 | //h2 | //h3 | //a[@href] | //form | //input[@name] | //select[@name] | //textarea[@name])'.$visible) as $node) {
            if (in_array($node->tagName, ['h1', 'h2', 'h3'], true)) {
                $heading = self::nodeText($node);
            } elseif ($node->tagName === 'form') {
                $formHeadings[$node] = $heading;
            } elseif ($node->tagName === 'a') {
                if ($requireBoundAction && !self::sameHost($node->getAttribute('href'), $scopeHost)) continue;
                foreach (self::queryValues($node, $names) as $name => $value) {
                    $label = self::nodeText($node);
                    if ($label === '') $label = self::clean($node->getAttribute('aria-label'));
                    if ($label === '') continue;
                    $evidence[$name]['heading'] ??= $heading;
                    if (str_contains($node->getAttribute('href'), '#')) $anchors[$name] = true;
                    if ($requireBoundAction && self::pageParameter($name) && ctype_digit($value)
                        && (ctype_digit($label) || preg_match(self::PAGER_TEXT, $label))) {
                        $key = self::pageLinkGroup($node->getAttribute('href'), $name);
                        $pageValues[$name][$key][ltrim($value, '0') ?: '0'] = true;
                    }
                    if (ctype_digit($value) && ctype_digit($label)) {
                        $numeric[$name][$label] = ($numeric[$name][$label] ?? 0) + 1;
                        $evidence[$name]['pagination'] = true;
                    } else {
                        $links[$name][$label] = ($links[$name][$label] ?? 0) + 1;
                        if (preg_match(self::PAGER_TEXT, $label)) $evidence[$name]['pagination'] = true;
                    }
                }
            } else {
                $name = $node->getAttribute('name');
                if (!array_key_exists($name, $names) || strtolower($node->getAttribute('type')) === 'hidden') continue;
                $field = self::field($node, $xpath, $labels);
                $form = $node->hasAttribute('form') ? $document->getElementById($node->getAttribute('form')) : $xpath->query('ancestor::form[1]', $node)->item(0);
                if ($requireBoundAction) {
                    if ($xpath->query('ancestor-or-self::*[@hidden or @disabled or @aria-hidden="true"]', $node)->length > 0) continue;
                    $entry = ['field'=>$field];
                    if ($form?->tagName === 'form') {
                        if (!$formActions->contains($form)) {
                            $formActions[$form] = self::sameHost($form->getAttribute('action'), $scopeHost)
                                ? self::submitAction($form, $xpath, $scopeHost) : ['ambiguous'=>true];
                        }
                        $entry = $formActions[$form] + $entry;
                    }
                    $fields[$name][ReportRoundCatalog::json($entry)] = $entry;
                    continue;
                }
                if (count($field) <= count($evidence[$name]['field'] ?? [])) continue;
                $action = $form?->tagName === 'form' ? self::actionPath($form->getAttribute('action')) : null;
                $evidence[$name]['field'] = $field;
                unset($evidence[$name]['action']);
                if ($action !== null && $action !== '') $evidence[$name]['action'] = $action;
                $evidence[$name]['heading'] = $form === null ? $heading : ($formHeadings[$form] ?? $heading);
            }
        }

        foreach ($evidence as $name => &$entry) {
            if ($requireBoundAction) {
                unset($entry['pagination'], $entry['heading']);
                foreach ($pageValues[$name] ?? [] as $values) {
                    if (count($values) > 1) $entry['pagination'] = true;
                }
                $matches = $fields[$name] ?? [];
                if (count($matches) === 1) $entry += reset($matches);
                if (count($matches) > 1 || !empty($entry['ambiguous'])) {
                    $entry = ['ambiguous'=>true];
                    continue;
                }
            }
            $groups = [];
            if (isset($numeric[$name])) {
                $groups[] = ['text' => implode(' / ', array_slice(array_keys($numeric[$name]), 0, 4)), 'count' => array_sum($numeric[$name])];
            }
            $linkCounts = $links[$name] ?? [];
            // Keep navigation words near the front even when a template repeats another link more often.
            uksort($linkCounts, static fn ($a, $b) => preg_match(self::PAGER_TEXT, (string) $b) <=> preg_match(self::PAGER_TEXT, (string) $a));
            foreach (array_slice($linkCounts, 0, 3, true) as $label => $count) {
                $groups[] = ['text' => (string) $label, 'count' => $count];
            }
            if ($groups) $entry['links'] = $groups;
            $kind = self::kind($entry, array_keys($links[$name] ?? []), isset($anchors[$name]));
            if ($kind !== null) $entry = ['kind' => $kind] + $entry;
            if ($requireBoundAction && $kind === 'search') {
                $text = implode(' ', array_intersect_key($entry['field'] ?? [], array_flip(['label', 'aria-label', 'placeholder', 'title'])));
                $entry['scope'] = match (true) {
                    preg_match('/\b(?:archiv\w*|archive\w*|arkiv\w*)\b/iu', $text) === 1 => 'archive',
                    preg_match('/\b(?:produkt\w*|product\w*|artikel\w*|articles)\b/iu', $text) === 1 => 'products',
                    default => null,
                };
            }
        }
        unset($entry);

        $bounded = [];
        $keys = $requireBoundAction ? ['ambiguous', 'kind', 'pagination', 'action_kind', 'submit', 'scope', 'field', 'action', 'links']
            : ['kind', 'pagination', 'field', 'links', 'action', 'heading'];
        foreach ($keys as $key) {
            foreach ($evidence as $name => $entry) {
                if (!isset($entry[$key]) || ($entry[$key] === '' && $key !== 'action')) continue;
                $bounded[$name][$key] = $entry[$key];
                while ($key === 'links' && count($bounded[$name][$key]) > 1 && strlen(ReportRoundCatalog::json($bounded)) > self::JSON_LIMIT) {
                    array_pop($bounded[$name][$key]);
                }
                if (strlen(ReportRoundCatalog::json($bounded)) > self::JSON_LIMIT) {
                    unset($bounded[$name][$key]);
                    if (!$bounded[$name]) unset($bounded[$name]);
                }
            }
        }
        return $bounded;
    }

    private static function pageParameter(string $name): bool
    {
        return preg_match('/^(?:page|paged|p|pagina|seite|sida|sivu|pageno|page_number|page_no|page_index|seitenzahl)$/iD', $name) === 1;
    }

    private static function pageLinkGroup(string $href, string $parameter): string
    {
        $url = parse_url($href);
        $other = [];
        foreach (explode('&', $url['query'] ?? '') as $pair) {
            if (urldecode(explode('=', $pair, 2)[0]) !== $parameter) $other[] = $pair;
        }
        sort($other, SORT_STRING);
        return ReportRoundCatalog::json([$url['scheme'] ?? '', $url['host'] ?? '', $url['port'] ?? '', $url['path'] ?? '', $other]);
    }

    private static function sameHost(string $url, ?string $scopeHost): bool
    {
        $parts = parse_url($url);
        if ($parts === false || (isset($parts['scheme']) && !in_array(strtolower($parts['scheme']), ['http', 'https'], true))) return false;
        return !isset($parts['host']) || ($scopeHost !== null && strcasecmp($parts['host'], $scopeHost) === 0);
    }

    private static function submitAction(DOMElement $form, DOMXPath $xpath, ?string $scopeHost): array
    {
        $submits = [];
        $default = self::actionPath($form->getAttribute('action'));
        foreach ($xpath->query('//button | //input[@type="submit"] | //input[@type="image"]') as $node) {
            if ($xpath->query('ancestor-or-self::*[@hidden or @disabled or @aria-hidden="true" or self::template or self::noscript]', $node)->length > 0) continue;
            if ($node->tagName === 'button' && !in_array(strtolower($node->getAttribute('type')), ['', 'submit'], true)) continue;
            $owner = $node->hasAttribute('form') ? $node->ownerDocument->getElementById($node->getAttribute('form'))
                : $xpath->query('ancestor::form[1]', $node)->item(0);
            if ($owner !== $form) continue;
            $label = self::clean($node->getAttribute('aria-label') ?: ($node->tagName === 'input' ? $node->getAttribute('value') : self::nodeText($node)));
            $override = $node->getAttribute('formaction');
            if (!self::sameHost($override, $scopeHost)) return ['ambiguous'=>true];
            $action = $node->hasAttribute('formaction') ? self::actionPath($override) : $default;
            $key = ReportRoundCatalog::json([$label, $action]);
            $submits[$key] = ['submit'=>$label, 'action'=>$action];
        }
        if (count($submits) > 1) return ['ambiguous'=>true];
        $submit = $submits ? reset($submits) : [];
        $target = $submits ? $submit['action'] : $default;
        if ($target === null) return ['ambiguous'=>true];
        $labels = [];
        foreach ($xpath->query('.//legend | .//h1 | .//h2 | .//h3', $form) as $heading) {
            $labels[] = self::nodeText($heading);
        }
        $newsletterContext = self::mentionsNewsletter($target.' '.implode(' ', $labels));
        $kind = self::newsletterAction($submit['submit'] ?? '', $newsletterContext);
        $targetKind = self::newsletterAction($target, $newsletterContext);
        if ($kind !== null && $targetKind !== null && $kind !== $targetKind) return ['ambiguous'=>true];
        return ['action'=>$target] + array_filter($submit + ['action_kind'=>$kind]);
    }

    private static function mentionsNewsletter(string $text): bool
    {
        return preg_match('/newsletter|mailing[ -]?list|nieuwsbrief/iu', $text) === 1;
    }

    public static function newsletterAction(string $text, bool $newsletterContext = false): ?string
    {
        if (!$newsletterContext && !self::mentionsNewsletter($text)) return null;
        if (preg_match('/abmeld|unsubscribe|uitschrijf|afmeld|désabonn/iu', $text)) return 'unsubscribe';
        if (preg_match('/anmeld|subscribe|inschrijf|aanmeld|abonn/iu', $text)) return 'subscribe';
        return null;
    }

    private const NAV_WORDS = '/^(?:home|start|startseite|startpagina|contact|kontakt|warenkorb|winkelwagen|cart|basket|profiel|profil|profile|account|over ons|about|about us|anfahrt|route|archief|archiv|archive|nieuws|news|neues|aktuelles|agenda|impressum|login|inloggen)$/iu';

    /** The kind of control the parameter belongs to: nav, pagination, search, filter, select, form or anchor; null when unclear. */
    private static function kind(array $entry, array $labels, bool $anchor): ?string
    {
        if (!empty($entry['pagination'])) return 'pagination';
        $field = $entry['field'] ?? [];
        if ($field) {
            $type = strtolower((string) ($field['type'] ?? ''));
            $text = mb_strtolower(implode(' ', array_filter([$field['label'] ?? '', $field['placeholder'] ?? '', $field['aria-label'] ?? '', $field['title'] ?? '', $entry['action'] ?? ''], 'is_string')));
            if ($type === 'select') return 'select';
            if (in_array($type, ['radio', 'checkbox'], true)) return 'filter';
            if ($type === 'search' || preg_match('/zoek|such|search|sök|søg|haku|recherche|cerca|buscar/u', $text)) return 'search';
            return 'form';
        }
        if ($anchor) return 'anchor';
        if (count($labels) >= 2) {
            $nav = count(array_filter($labels, static fn ($l) => preg_match(self::NAV_WORDS, trim((string) $l))));
            return $nav > 0 ? 'nav' : 'select';
        }
        return null;
    }

    private static function queryValues(DOMElement $link, array $names): array
    {
        $href = parse_url($link->getAttribute('href'));
        if (!isset($href['query']) || (isset($href['scheme']) && !in_array(strtolower($href['scheme']), ['http', 'https'], true))) return [];
        $matched = [];
        foreach (explode('&', $href['query']) as $pair) {
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            $name = urldecode($name);
            if (array_key_exists($name, $names)) $matched[$name] = urldecode($value);
        }
        return $matched;
    }

    private static function field(DOMElement $node, DOMXPath $xpath, array $labels): array
    {
        $type = $node->tagName;
        if ($type === 'input') {
            $requested = strtolower($node->getAttribute('type'));
            $type = in_array($requested, ['search', 'checkbox', 'radio', 'number', 'email', 'tel', 'url', 'password', 'date',
                'datetime-local', 'month', 'week', 'time', 'color', 'range', 'file', 'button', 'submit', 'reset', 'image'], true) ? $requested : 'text';
        }
        $field = ['type' => $type];
        $wrapper = $xpath->query('ancestor::label[1]', $node)->item(0);
        $label = $labels[$node->getAttribute('id')] ?? '';
        if ($label === '' && $wrapper) $label = self::nodeText($wrapper, $node);
        if ($label !== '') $field['label'] = $label;
        foreach (['placeholder', 'aria-label', 'title'] as $attribute) {
            $value = self::clean($node->getAttribute($attribute));
            if ($value !== '') $field[$attribute] = $value;
        }
        if ($node->tagName === 'select') {
            foreach ($node->getElementsByTagName('option') as $option) {
                $text = self::clean($option->getAttribute('label'), 32);
                if ($text === '') $text = self::clean(self::nodeText($option), 32);
                if ($text !== '') $field['options'][] = $text;
                if (count($field['options'] ?? []) === 4) break;
            }
        }
        return $field;
    }

    private static function actionPath(string $action): ?string
    {
        if ($action === '') return '';
        $url = parse_url($action);
        if ($url === false || (isset($url['scheme']) && !in_array(strtolower($url['scheme']), ['http', 'https'], true))) return null;
        $path = $url['path'] ?? (isset($url['host']) ? '/' : null);
        if ($path === null) return null;
        // Use the published path but discard encoded markup and marker suffixes at the same boundary.
        $decoded = rawurldecode($path);
        return self::clean($decoded, 80) === $decoded && strlen($path) <= 100 ? $path : null;
    }

    private static function nodeText(DOMElement $node, ?DOMElement $field = null): string
    {
        $text = '';
        $pending = [$node->firstChild];
        while ($pending) {
            $child = array_pop($pending);
            if ($child === null) continue;
            $pending[] = $child->nextSibling;
            if ($child instanceof DOMText) {
                $text .= $child->data;
            } elseif ($child === $field) {
                continue;
            } elseif ($child instanceof DOMElement && in_array($child->tagName, ['span', 'b', 'strong', 'em', 'i', 'small', 'u'], true)) {
                $pending[] = $child->firstChild;
            } else {
                break;
            }
        }
        return self::clean($text);
    }

    private static function clean(string $value, int $bytes = 80): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_split('/[<>"\'`]|-->|OPENBUGBOUNTY|%(?:25)*(?:3[ce]|22|27|60)/iu', $value, 2)[0] ?? '';
        $value = trim(preg_replace('/[\s\p{C}]+/u', ' ', $value) ?? '');
        if (preg_match('/https?:|@/iu', $value)) return '';
        return rtrim(mb_strcut($value, 0, $bytes, 'UTF-8'));
    }
}
