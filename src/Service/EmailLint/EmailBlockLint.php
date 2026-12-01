<?php

declare(strict_types=1);

namespace App\Service\EmailLint;

use App\Pipeline\Operator\ExactHost;
use App\Service\EmailPreparationService;
use App\Service\EmailWritingBlocks;
use App\Service\FunctionEvidence;
use App\Service\WriterCaseLocation;
use App\Service\WriterRules;

final class EmailBlockLint
{
    public const BASE_VERSION = '3';
    public const VERSION = '13';
    private const PLATFORM_HOST_TLDS = 'com|net|org|info|biz|eu|io|co|app|dev|shop|online|site|store|xyz|me|tv|de|at|ch|nl|be|lu|fr|it|es|pt|se|no|dk|fi|is|uk|ie|pl|cz';
    private const URL_SCHEME = '[a-z][a-z0-9+.-]*://';
    private const PATH_REFERENCE = '~["„“](/[^"„“”\r\n]*)["“”]|\b(?:at|under|unter)\s+(/[^\s"„“”]+)~iu';
    private const LOCATION_REQUIRED = 'Include the approved path or supported home-page location in the affected sentence.';
    public const RULES = ['X00', 'S01', 'A01', 'A02', 'A03', 'A04', 'K01', 'F01', 'F02', 'F03', 'P01', 'R01', 'T01', 'T02', 'T03', 'ORT', 'SLUG', 'WURZEL', 'BELEG', 'VAGE', 'FORMULAR',
        'ANREDE', 'ROLLE', 'PERSPEKTIVE', 'SPRACHE', 'ABDECKUNG', 'PLATTFORM', 'XSS-POC', 'SLOT', 'N01', 'N02', 'WEICH'];

    /** Legacy phrases that the draft lint flags for removal. */
    public const RETIRED_PHRASES = [
        'irreführendes Formular anzeigen',
        'Ob sich darüber Cookies, Konten oder Sitzungsdaten erreichen lassen, bleibt offen.',
        'Die Schwachstelle ist bestätigt.',
    ];

    /** SHA-256 digests of the normalized English sentences previously flagged by this rule. */
    private static array $retiredEnglishSentenceHashes = [
        'a5500f0624b8dbd45089d5387f34647d8dba7492f4e93f558b5ad952b1431b43',
        '1e49b0142f3a5b435d3ee8d0d0ecebe1eba156bf166c41de6d95820492174ab5',
    ];
    private const RETIRED_GERMAN_SENTENCE_HASHES = [
        '3816c441ff97f1171517bed6b853ee6fe78bde9cf42e8b89d210d173a6a26c71',
    ];

    public static function retiredPhrase(string $body): ?string
    {
        foreach (self::RETIRED_PHRASES as $phrase) if (str_contains($body, $phrase)) return $phrase;
        $sentences = preg_split('~\R\h*\R|(?<=[.!?])\s+|(?<=[.!?]["\'“”’»])\s+~u', $body) ?: [];
        $lines = preg_split('/\R/u', $body) ?: [];
        $quotes = ['„'=>'"', '“'=>'"', '”'=>'"', '«'=>'"', '»'=>'"', '‘'=>"'", '’'=>"'"];
        foreach ([...$sentences, ...$lines] as $sentence) {
            $normalized = trim(preg_replace('/\s+/u', ' ', strtr($sentence, $quotes)) ?? '', " \"'");
            $normalized = preg_replace('/\A(?:[-*+•◦▪‣–—]|\d+[.)]) +/u', '', $normalized);
            $digest = hash('sha256', mb_strtolower(trim($normalized, " \"'"), 'UTF-8'));
            if (in_array($digest, self::$retiredEnglishSentenceHashes, true) || in_array($digest, self::RETIRED_GERMAN_SENTENCE_HASHES, true)) {
                return trim($sentence);
            }
        }
        // A numbered finding heading without a second finding is a leftover of the bundle layout.
        if (preg_match('/^(?:Finding|Befund) 1 ·[^\n]*$/mu', $body, $first) && !preg_match('/^(?:Finding|Befund) 2\b/mu', $body)) return $first[0];
        // A navigation label next to a separator can indicate a copied page-title fragment.
        foreach ($lines as $line) {
            if (preg_match('~https?://~i', $line)) continue;
            if (preg_match('/\b(?:Impressum|Imprint|Kontakt|Contact|Startseite|Home|Datenschutz|Privacy)\h*[•|·»«]|[•|·»«]\h*(?:Impressum|Imprint|Kontakt|Contact|Startseite|Home|Datenschutz|Privacy)\b/u', $line, $match)) {
                return trim($match[0]);
            }
        }
        return null;
    }

    /** @return list<array{rule:string,block:string,quote:string,summary:string,severity:string}> */
    public function inspect(array $draft, array $context = []): array
    {
        $body = $draft['body'] ?? '';
        $slotHits = self::technicalSlots($draft['slot_check'] ?? [], is_string($body) ? $body : '');
        if (!is_string($body) || trim($body) === '') {
            return [self::hit('X00', 'email', '', 'The final email could not be verified.'), ...$slotHits];
        }
        $host = $context['host'] ?? '';
        $language = $draft['language'] ?? 'en';
        $platform = !empty($context['platformBundle']);
        if ($platform) $body = self::lineEndings($body);
        $paragraphs = preg_split('/\R[\t ]*\R/u', $body) ?: [];
        $salutation = $context['salutation'] ?? (preg_match('/^(?:Guten Tag|Sehr geehrt|Hallo|Dear|Hello)\b/u', $paragraphs[0] ?? '') ? $paragraphs[0] : '');
        $operatorSentence = $context['operatorForwardingSentence'] ?? null;
        $requireOperatorForwarding = !empty($context['requireOperatorForwarding']);
        $intro = $context['intro'] ?? self::intro($paragraphs, $operatorSentence);
        $quotes = ['„'=>'"', '“'=>'"', '”'=>'"'];
        if (!str_contains(strtr($body, $quotes), strtr($intro['reason'], $quotes))) {
            $intro['reason'] = self::intro($paragraphs, $operatorSentence)['reason'];
        }
        $opening = $context['opening'] ?? '';
        if ($opening === '' || !str_contains($body, $opening)) {
            $opening = self::firstMatching($paragraphs, '/^(?:Betroffen (?:ist|sind)|The issue affects)\b/i');
        }
        $thirdParty = $context['thirdParty'] ?? match (true) {
            preg_match('/\b(?:your website|Ihrer Website)\b/iu', $intro['statement']) === 1 => false,
            preg_match('/\b(?:the website|der Website)\b/iu', $intro['statement']) === 1 => true,
            default => null,
        };

        $writerRules = isset($context['writerRules']);
        $version = $context[EmailWritingBlocks::TEMPLATE_V4] ?? null;
        $approvedReason = EmailWritingBlocks::isBundleTemplateVersion($version)
            ? ($context['expectedReason'] ?? '') : '';
        $multiFindingV4 = !empty($version) && EmailWritingBlocks::isMultiFinding($context['caseMembers'] ?? []);
        $bullet = $version === EmailWritingBlocks::TEMPLATE_V4_BUNDLE_FOLLOWUP ? '(?:- )?' : '';
        $evidenceBody = $platform ? preg_replace_callback('~^(?:- [^\n]*? — | {2}'.$bullet.'(?:\([^\n]*?\) — )?)(https?://[^\n]+)$~mi',
            static fn (array $row): string => $version === EmailWritingBlocks::TEMPLATE_V4_BUNDLE_FOLLOWUP ? $row[1]
                : preg_replace('~ \| (?:\([^\n]*?\) — )?(?=https?://)~i', "\n", $row[1]), $body) : $body;
        $retired = self::retiredPhrase($body);
        $forwarding = $writerRules || $requireOperatorForwarding
            ? self::forwarding($body, $context['technical'] ?? '', (int) ($context['needsForwarding'] ?? 0),
                operatorSentence: $operatorSentence, requireOperatorForwarding: $requireOperatorForwarding)
            : null;
        return [
            ...($retired === null ? [] : [self::hit('WEICH', 'email', $retired, 'Remove retired soft phrasing; use the current impact text.')]),
            ...($multiFindingV4 ? self::findingNumber(self::editorialProse($body, $evidenceBody, $context)) : []),
            ...$slotHits,
            ...$this->subject((string) ($draft['subject'] ?? ''), $host, $language, $context['components'] ?? null, $context['bundleSites'] ?? [],
                $writerRules, $context['bundleMemberCount'] ?? null, $context['platformSubject'] ?? $context['bundleSubject'] ?? null),
            ...($writerRules && ($context['expectedSalutation'] ?? '') === $salutation ? [] : $this->salutation($salutation)),
            ...$this->contactReason($intro, $host, !empty($context['multiHost'])),
            ...($platform ? $this->platformBundle($body, (string) ($draft['subject'] ?? ''), $context)
                : $this->contactReasonUrls($intro['reason'], array_slice($paragraphs, 0, 5), $approvedReason)),
            ...($writerRules ? $this->caseMembers($body, $opening, $language, $context, $evidenceBody, $multiFindingV4)
                : (empty($context['bundleSites']) ? $this->affectedLocation($opening, $language, $host, $context['parameters'] ?? null, $context['parameterLocation'] ?? null) : [])),
            ...($writerRules ? $this->contactDecision($body, $salutation, $language, $context) : $this->evidence($evidenceBody, $context['originals'] ?? [])),
            ...($forwarding === null ? [] : [$forwarding]),
            ...$this->receiptRetest($paragraphs, $thirdParty),
            ...$this->securityTxtAdvice($paragraphs, $context),
            ...(!empty($context['legacyBundleWithoutOutline'])
                ? [self::memberHit('ABDECKUNG', null, 'findings', 'Build a new draft from the current selected findings.')] : []),
            ...(!empty($context['legacyEvidenceMissing'])
                ? [self::memberHit('BELEG', null, 'affected_location', 'Build a new draft with the confirmed affected parameters.')] : []),
        ];
    }

    private static function editorialProse(string $body, string $evidenceBody, array $context): string
    {
        $body = self::lineEndings($body);
        $technical = self::lineEndings($context['technical'] ?? '');
        // Match the complete response excerpts from the rendered technical block used for evidence validation.
        $excerpt = '~^(?<indent> {0,2})(?:Excerpt from the response(?: to the listed request)?|Request and excerpt from the response'
            .'|Auszug aus der Antwort(?: zum angegebenen Aufruf)?|Aufruf und Auszug aus der Antwort):'
            .'(?:\n\k<indent>https?://[^\n]+)?(?:\n\k<indent>(?:“[^\n]*”|„[^\n]*“))+$~mu';
        preg_match_all($excerpt, $technical, $matches);
        $approvedExcerpts = array_fill_keys($matches[0] ?? [], '.');
        $body = preg_replace_callback($excerpt, static fn (array $match): string => $approvedExcerpts[$match[0]] ?? $match[0], $body) ?? $body;

        $approvedCopy = implode("\n\n", [$technical, ...($context['sharedBlocks'] ?? []), $context['platformStatement'] ?? '']);
        preg_match_all('~(?:message box containing |(?:Meldungsfenster|Messagebox) mit dem Text |states: |steht: )'
            .'(?:“[^\n]*?”|„[^\n]*?“)~u', self::lineEndings($approvedCopy), $quotes);
        $evidence = array_fill_keys($quotes[0] ?? [], '.');

        // Use the same lines and hashes as the PoC check, including URLs grouped in platform rows.
        $proofHashes = array_fill_keys(array_column($context['caseMembers'], 'proofSha256'), true);
        foreach (explode("\n", self::lineEndings($evidenceBody)) as $line) {
            if ($line !== '' && isset($proofHashes[hash('sha256', $line)])) $evidence[$line] = '.';
        }
        return strtr($body, $evidence);
    }

    private static function findingNumber(string $body): array
    {
        $pattern = '/\b(?:the\s+issue\s+has|the\s+parameter\s+value\s+is|where\s+the\s+value\s+is|this\s+issue\s+and\s+similar'
            .'|die\s+Schwachstelle\s+behoben|der\s+Parameterwert\s+(?:ist|wird)|dass\s+der\s+Parameterwert'
            .'|an\s+welcher\s+Stelle\s+die\s+Anwendung\s+den\s+Parameterwert|(?:wo|an\s+der)\s+der\s+Wert'
            .'|wenn\s+der\s+Browser\s+den\s+Wert|(?:diese\s+Schwachstelle|dieses\s+Problem)\s+und\s+ähnliche)\b/iu';
        preg_match_all($pattern, $body, $matches);
        return array_map(static fn (string $quote): array =>
            self::hit('ABDECKUNG', 'finding_wording', $quote, 'Use plural wording for multiple findings.'), array_values(array_unique($matches[0])));
    }

    public static function technicalSlots(array $checks, string $body): array
    {
        $hits = [];
        foreach (EmailWritingBlocks::checkTechnicalSlots($checks, $body)['slots'] ?? [] as $name => $slot) {
            if ($slot['required'] && !$slot['present']) {
                $count = array_sum(array_column($slot['expected'], 'count'));
                $summary = match (true) {
                    $count > 1 => 'The required technical slot occurs more than once.',
                    $count === 1 => 'The required technical slot could not be verified at its expected position.',
                    default => 'The required technical slot is missing or differs from its rendered variant.',
                };
                $hits[] = self::hit('SLOT', $name, '', $summary);
            }
        }
        return $hits;
    }

    private function subject(string $subject, string $host, string $language, ?array $components, array $bundle, bool $writerRules, ?int $members, ?string $expectedSubject): array
    {
        // Exports can omit the case class. When present, use the same generator as the renderer.
        $valid = trim($subject) !== '' && !preg_match('/\R/u', $subject);
        if ($expectedSubject !== null) {
            $valid = $valid && $subject === $expectedSubject;
        } elseif ($bundle) {
            $valid = $valid && $subject === EmailPreparationService::bundleSubject($bundle, $language,
                $writerRules || $members !== null ? $components : null, $members);
        } elseif ($components !== null) {
            $valid = $valid && $subject === EmailPreparationService::subject($components, $host, $language);
        } else {
            $prefix = $language === 'de' ? 'Sicherheitsmeldung: ' : 'Security report: ';
            $suffix = ($language === 'de' ? ' auf ' : ' on ').$host;
            $class = substr($subject, strlen($prefix), strlen($subject) - strlen($prefix) - strlen($suffix));
            $valid = $valid && str_starts_with($subject, $prefix) && str_ends_with($subject, $suffix) && trim($class) !== ''
                && !self::mentionsHost($class, $host) && (!preg_match('/\bXSS\b/i', $class) || !preg_match('/\b(?:dringend\w*|urgent\w*|kritisch\w*|critical)\b/iu', $class));
        }
        return $valid ? [] : [self::hit('S01', 'subject', $subject, 'Use the single-line generated subject for the case class and affected host.')];
    }

    private function platformBundle(string $body, string $subject, array $context): array
    {
        $hits = [];
        $statement = $context['platformStatement'] ?? '';
        if ($statement === '' || !str_starts_with($body, $context['opening']."\n\n") || self::countBlock($body, $statement) !== 1) {
            $hits[] = self::memberHit('PLATTFORM', null, 'platform_attribution', 'Keep the introduction and its published evidence.');
        }
        $block = self::lineEndings($context['platformTechnical'] ?? '');
        $approved = self::lineEndings($context['platformBody'] ?? '');
        if ($block === '' || self::countBlock($body, $block) !== 1 || self::countBlock($approved, $block) !== 1) {
            $hits[] = self::memberHit('PLATTFORM', null, 'platform_findings', 'Keep the complete approved technical block intact.');
            return $hits;
        }
        $outside = self::outsideBlock($body, $block);
        $approvedOutside = self::outsideBlock($approved, $block);
        if (array_intersect(explode("\n\n", $outside), explode("\n\n", $block))) {
            $hits[] = self::memberHit('PLATTFORM', null, 'platform_findings', 'Keep technical paragraphs inside the approved technical block.');
        }
        $editedSubject = $subject === ($context['platformSubject'] ?? null) ? '' : $subject;
        if (self::platformUrls($outside) !== self::platformUrls($approvedOutside) || self::platformUrls($editedSubject)
            || self::hasUnapprovedHost($editedSubject, $outside, $approvedOutside, $context['bundleSites'])) {
            $hits[] = self::memberHit('PLATTFORM', null, 'platform_installations', 'Use only selected installations and approved reference text.');
        }
        return $hits;
    }

    public static function isMandatoryPlatformHit(array $hit, array $context): bool
    {
        return !empty($context['platformBundle']) && ($hit['rule'] === 'X00'
            || ($hit['rule'] === 'PLATTFORM' && in_array($hit['block'], ['platform_findings', 'platform_installations'], true)));
    }

    private static function lineEndings(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    private static function outsideBlock(string $body, string $block): string
    {
        return str_replace("\n\n".$block."\n\n", "\n\n", "\n\n".$body."\n\n");
    }

    private static function hasUnapprovedHost(string $subject, string $outside, string $approved, array $sites): bool
    {
        $members = [];
        foreach ($sites as $site) {
            $host = ExactHost::normalize($site);
            $members[$host] = true;
            $members[str_starts_with($host, 'www.') ? substr($host, 4) : 'www.'.$host] = true;
        }
        // Published citations can name other domains. Only exempt their original paragraphs, once each.
        $approvedParagraphs = array_count_values(explode("\n\n", $approved));
        $paragraphs = [];
        foreach (explode("\n\n", $outside) as $paragraph) {
            if (!empty($approvedParagraphs[$paragraph])) {
                --$approvedParagraphs[$paragraph];
            } else {
                $paragraphs[] = $paragraph;
            }
        }
        $text = strtr($subject."\n\n".implode("\n\n", $paragraphs), ['。'=>'.', '．'=>'.', '｡'=>'.']);
        $label = '[\p{L}\p{N}][\p{L}\p{M}\p{N}-]*';
        $host = '(?:'.$label.'\.)+'.$label.'|\[[a-f0-9:.]+:[a-f0-9:.]+\]';
        $localPart = '[\p{L}\p{M}\p{N}._%+-]+@';
        if (preg_match_all('~(?<![\p{L}\p{M}\p{N}_.-])(?<scheme>'.self::URL_SCHEME.')?(?:'.$localPart.')?'
            .'(?<host>'.$host.')(?![\p{L}\p{M}\p{N}_-]|\.[\p{L}\p{N}])~iu',
            $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) return true;
        foreach ($matches as $match) {
            $offset = $match[0][1];
            $host = $match['host'][0];
            if ($offset > 0 && $text[$offset - 1] === '/') continue;
            if ($match['scheme'][0] === '' && strncasecmp($host, 'www.', 4) !== 0
                && !preg_match('~\.(?:'.self::PLATFORM_HOST_TLDS.')$~iD', $host)) continue;
            if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) return true;
            try {
                if (!isset($members[ExactHost::normalize($host)])) return true;
            } catch (\InvalidArgumentException) {
                continue;
            }
        }
        return false;
    }

    private static function platformUrls(string $text): array
    {
        // Bound against the rendered revision so published citations and remediation links are covered too.
        $labels = '(?:[\p{L}\p{N}][\p{L}\p{M}\p{N}-]*[.。．｡])+';
        $host = $labels.'[\p{L}\p{N}][\p{L}\p{M}\p{N}-]*';
        preg_match_all('~(?:'.self::URL_SCHEME.'|(?<![\w:/])//(?='.$host.'|\[[a-f0-9:.]+:[a-f0-9:.]+\])'
            .'|(?<![\w@./])(?:www[.。．｡]|'.$labels.'(?:'.self::PLATFORM_HOST_TLDS.')(?=/)))[^\s<>"“”„«»]+~iu', $text, $urls);
        $counts = array_count_values($urls[0]);
        ksort($counts, SORT_STRING);
        return $counts;
    }

    private function caseMembers(string $body, string $opening, string $language, array $context, string $evidenceBody, bool $multiFindingV4): array
    {
        $members = $context['caseMembers'];
        $sections = $context['bundleSections'];
        $hits = [];
        $proofCounts = [];
        $lineCounts = self::lineHashes($evidenceBody);
        foreach ($members as $member) {
            $proof = $member['proofSha256'];
            $proofCounts[$proof] = ($proofCounts[$proof] ?? 0) + 1;
        }
        $technical = $context['technical'];
        $bundle = !empty($context['bundleSites']);
        $memberCount = count($members);
        if (!$members || ($bundle && empty($context['platformBundle']) && (count($sections) !== $memberCount || $technical === null
                || ($context['bundleMemberCount'] ?? $memberCount) !== $memberCount))
            || ($technical !== null && self::countBlock($body, $technical) !== 1)) {
            $hits[] = self::memberHit('ABDECKUNG', null, 'findings', 'The final sections do not match the selected findings.');
        }

        foreach ($members as $reference => $member) {
            $proof = $member['proofSha256'];
            if (($lineCounts[$proof] ?? 0) !== $proofCounts[$proof]) {
                $hits[] = self::memberHit('ABDECKUNG', $reference, 'evidence', 'The exact stored evidence line must occur once for each selected member.');
            }
            if (WriterCaseLocation::missingRequiredInput($member)) {
                $hits[] = self::memberHit('BELEG', $reference, 'affected_location', 'The affected parameter needs confirmation in the case.');
            }
            if (!$bundle) array_push($hits, ...$this->memberOpening($reference, $opening, $language, $member));
        }

        $seen = [];
        $numbered = isset($context['bundleMemberCount']);
        $revised = $multiFindingV4 && EmailWritingBlocks::usesRevisedMultiFindingBlocks($context);
        foreach ($sections as $index => $section) {
            $reference = $section['reference'];
            $member = $members[$reference] ?? null;
            $header = "\n\n".$section['heading'].($numbered ? "\n" : "\n\n");
            $offset = strpos($body, $header);
            $text = $offset === false ? '' : substr($body, $offset + strlen($header), $section['length']);
            $uniqueHeader = substr_count($body, $header) === 1;
            if ($member === null || isset($seen[$reference]) || $member['host'] !== $section['host']
                || $member['parameters'] !== $section['parameters'] || $member['components'] !== $section['components']
                || !$uniqueHeader || hash('sha256', $text) !== $section['sha256']
                || !isset(self::lineHashes($text)[$member['proofSha256']])) {
                $hits[] = self::memberHit('ABDECKUNG', $reference, 'findings', 'The member, host, class, parameters or evidence differ from the selected finding.');
            } else {
                array_push($hits, ...$this->memberOpening($reference, $section['opening'], $language, $member, $numbered));
            }
            if ($numbered && $member !== null && EmailPreparationService::hasConfirmedXss($member['components'])) {
                $types = EmailPreparationService::subjectTypes($member['components'], $language, explicitXss: true);
                $affected = WriterCaseLocation::bundleOpening($member['parameters'], $member['path'], $language, $types,
                    WriterCaseLocation::pathSegment($member));
                if (EmailWritingBlocks::isBundleTemplateVersion($context[EmailWritingBlocks::TEMPLATE_V4] ?? null)
                    || ($multiFindingV4 && $language === 'en')) {
                    $affected = WriterCaseLocation::underQuotedPath($affected, $language);
                }
                [$label, $proof] = array_pad(explode("\n", $text, 3), 2, '');
                if (!$uniqueHeader || $section['heading'] !== ($index + 1).'. '.$affected
                    || $label !== EmailPreparationService::bundleProofLabel($member['components'], $language, $revised)
                    || hash('sha256', $proof) !== $member['proofSha256']) {
                    $hits[] = self::memberHit('XSS-POC', $reference, 'evidence', 'The numbered XSS finding must identify its exact proof-of-concept URL.');
                }
            }
            $seen[$reference] = true;
        }

        foreach (array_unique($context['sharedBlocks']) as $block) {
            if (self::countBlock($body, $block) !== 1) {
                $hits[] = self::memberHit('ABDECKUNG', null, 'shared_blocks', 'Each rendered shared block must appear once.');
            }
        }
        return $hits;
    }

    private static function countBlock(string $body, string $block): int
    {
        $body = "\n\n".$body."\n\n";
        $match = "\n\n".$block."\n\n";
        $count = $offset = 0;
        while (($position = strpos($body, $match, $offset)) !== false) {
            ++$count;
            $offset = $position + strlen($match) - 2;
        }
        return $count;
    }

    private static function lineHashes(string $body): array
    {
        return array_count_values(array_map(static fn (string $line): string => hash('sha256', $line), explode("\n", self::lineEndings($body))));
    }

    private function memberOpening(string $reference, string $opening, string $language, array $member, bool $numbered = false): array
    {
        if (($segment = WriterCaseLocation::pathSegment($member)) !== null) {
            $expected = $numbered
                ? WriterCaseLocation::bundleOpening([], null, $language,
                    EmailPreparationService::subjectTypes($member['components'], $language, explicitXss: true), $segment)
                : WriterCaseLocation::opening([], null, $language, $segment);
            return $opening === $expected ? []
                : [self::memberHit('BELEG', $reference, 'affected_location', 'Use the approved path segment location.')];
        }
        $hits = [];
        if (preg_match('/\b(?:auf einer Inhaltsseite|on a content page)\b/iu', $opening)) {
            $hits[] = self::memberHit('VAGE', $reference, 'affected_location', self::LOCATION_REQUIRED);
        }
        $home = preg_match('/\b(?:auf der Startseite|on the home ?page)\b/iu', $opening) === 1;
        if ($home && empty($member['homePage'])) {
            $hits[] = self::memberHit('WURZEL', $reference, 'affected_location', 'The evidence does not identify the root as a home page.');
        }
        if (preg_match($language === 'de' ? '/^The issue affects\b/i' : '/^Betroffen (?:ist|sind)\b/i', $opening)) {
            $hits[] = self::memberHit('SPRACHE', $reference, 'affected_location', 'The affected sentence uses a different language from the selected contact route.');
        }
        if (!$member['parameters']) return $hits;
        // An evidence-backed function at the root path legitimately names no path (writer rule); only a bare parameter needs one.
        $boundRootFunction = $member['path'] === '/' && count(array_filter($member['functionEvidence'], static fn (array $control): bool =>
            isset($control['kind']) && !in_array($control['kind'], ['nav', 'anchor'], true))) === count($member['parameters'])
            && preg_match('/^(?:Betroffen (?:ist|sind) (?:der|die) (?:URL[- ]?)?Parameter|The issue affects the (?:URL |query )?parameters?)\b/iu', $opening) !== 1;
        // Without an approved path the writer rule asks for the parameter alone; only demand a location when one is known.
        if ($member['path'] !== null && !$boundRootFunction && !$this->hasParameterLocation($opening, $numbered)) {
            $hits[] = self::memberHit('BELEG', $reference, 'affected_location', self::LOCATION_REQUIRED);
            return $hits;
        }

        $path = $member['path'];
        $parameterHit = $this->parameterList($opening, $language, $member['host'], $member['parameters'], $path, writerRules: true);
        if ($parameterHit !== null) {
            $hits[] = self::memberHit('BELEG', $reference, 'affected_location', $parameterHit['summary']);
        }
        preg_match_all(self::PATH_REFERENCE, $opening, $matches, PREG_SET_ORDER);
        $paths = array_map(static fn (array $match): string => $match[1] !== '' ? $match[1] : rtrim($match[2], '.'), $matches);
        $neutral = preg_match('/^(?:Betroffen (?:ist|sind) (?:der|die) (?:URL[- ]?)?Parameter|The issue affects the (?:URL |query )?parameters?)\b/iu', $opening) === 1;
        $hasBoundFunction = count(array_filter($member['functionEvidence'], static fn (array $control): bool =>
            isset($control['kind']) && !in_array($control['kind'], ['nav', 'anchor'], true))) === count($member['parameters']);
        $rootException = $path === '/' && ($home || (!$neutral && $paths === [] && $hasBoundFunction));
        if (($path === null && $paths !== []) || ($path !== null && !$rootException && $paths !== [$path])) {
            $rule = 'ORT';
            foreach ($member['locations'] as $location) {
                if (isset($location['discarded']) && in_array($location['discarded'], $paths, true)) $rule = 'SLUG';
            }
            $hits[] = self::memberHit($rule, $reference, 'affected_location', 'The affected sentence must use the full approved path exactly.');
        }

        $prose = preg_replace(self::PATH_REFERENCE, ' ', $opening);
        foreach ($member['parameters'] as $parameter) {
            $prose = preg_replace('/["„“]'.preg_quote($parameter, '/').'["“”]/u', ' ', $prose);
        }
        $newsletter = FunctionEvidence::newsletterAction($prose);
        if ($newsletter !== null) {
            foreach ($member['parameters'] as $parameter) {
                $supported = $member['functionEvidence'][$parameter]['action_kind'] ?? null;
                if ($supported !== $newsletter) {
                    $hits[] = self::memberHit($supported === null ? 'BELEG' : 'FORMULAR', $reference, 'affected_location',
                        'The newsletter action needs the matching submit control for each affected parameter.');
                    break;
                }
            }
        }
        if (preg_match('/\b(?:pagination|Paginierung|Blättern|paging through)\b/iu', $prose)) {
            foreach ($member['parameters'] as $parameter) {
                if (empty($member['functionEvidence'][$parameter]['pagination'])) {
                    $hits[] = self::memberHit('BELEG', $reference, 'affected_location', 'The page number does not have a documented change.');
                    break;
                }
            }
        }
        return $hits;
    }

    private function contactDecision(string $body, string $salutation, string $language, array $context): array
    {
        $hits = [];
        $decision = $context['languageDecision'];
        if (!empty($decision['conflict']) || (isset($decision['language']) && $language !== $decision['language'])) {
            $hits[] = self::memberHit('SPRACHE', null, 'email', 'The selected contact route needs a compatible language decision.');
        }
        $expected = $context['expectedSalutation'];
        if ($expected !== '' && ($expected !== $salutation || !str_starts_with($body, $expected."\n"))) {
            $hits[] = self::memberHit('ANREDE', null, 'salutation', 'Use the approved recipient name and salutation.');
        }
        $reason = $context['expectedReason'];
        $quotes = ['„'=>'"', '“'=>'"', '”'=>'"'];
        if (($reason === '' && !empty($context['needsContactReason']))
            || ($reason !== '' && substr_count(strtr($body, $quotes), strtr($reason, $quotes)) !== 1)) {
            $hits[] = self::memberHit('ROLLE', null, 'contact_reason', 'Use the published contact reason, including its role and sources.');
        }
        return $hits;
    }

    public static function forwarding(string $body, string $technical, int $expected, bool $missingOnly = false, ?string $operatorSentence = null,
        bool $requireOperatorForwarding = false): ?array
    {
        $prose = str_replace($technical, '', $body);
        $count = EmailWritingBlocks::forwardingCount($prose, $operatorSentence);
        $requiredCount = $requireOperatorForwarding ? EmailWritingBlocks::forwardingCount($prose, $operatorSentence, operatorOnly: true) : $count;
        if (($requiredCount === $expected && $count === $expected) || ($missingOnly && $requiredCount !== 0)) return null;
        return self::memberHit('PERSPEKTIVE', null, 'forwarding', 'The forwarding request must match the recipient relation.');
    }

    private static function memberHit(string $rule, ?string $reference, string $block, string $reason): array
    {
        return self::hit($rule, $block, '', $reason) + ($reference === null ? [] : ['member'=>$reference]);
    }

    private function salutation(string $salutation): array
    {
        $name = match (true) {
            preg_match('/^(?:Guten Tag an das Team (?:von|der|des) (.+)|Dear (.+) team),$/u', $salutation, $team) === 1 => $team[2] ?? $team[1],
            preg_match('/^(?:Guten Tag (?:an das )?|Dear |Hello |Hallo )(.+),$/u', $salutation, $greeting) === 1 => $greeting[1],
            default => '',
        };
        return array_values(array_filter([
            isset($team[1]) ? $this->slugTeamName($name, $salutation) : null,
            $this->navigationTitle($name, $salutation),
            $this->salutationSymbols($salutation),
            $this->soleTraderTeamName($name, $salutation, isset($team[2])),
        ]));
    }

    private function slugTeamName(string $name, string $salutation): ?array
    {
        if (!preg_match('/^(?:[\p{Ll}\p{N}]+[-_])*\p{Ll}[\p{Ll}\p{N}_-]*$/uD', $name)
            || in_array($name, ['team', 'security', 'technical', 'privacy', 'support', 'abuse'], true)) return null;
        return self::hit('A01', 'salutation', $salutation, 'Use a supported team name or the full host without www.');
    }

    private function navigationTitle(string $name, string $salutation): ?array
    {
        return preg_match('/(?:^[-–—|:·]|[|]|\s[–—·]\s)|^(?:home(?:\s?page|pagina)?|startseite|accueil|startpagina|welkom|kontakt|contact)$/iuD', $name)
            ? self::hit('A02', 'salutation', $salutation, 'Remove navigation labels and page-title separators.') : null;
    }

    private function salutationSymbols(string $salutation): ?array
    {
        return preg_match('/[&©®]/u', $salutation)
            ? self::hit('A03', 'salutation', $salutation, 'Remove ampersands and copyright or registered trademark signs from the greeting.') : null;
    }

    private function soleTraderTeamName(string $name, string $salutation, bool $englishTeam): ?array
    {
        return (str_starts_with($salutation, 'Guten Tag an das Team von ') || $englishTeam)
            && preg_match('/\s'.EmailWritingBlocks::SOLE_TRADER_SUFFIX.'$/iuD', $name)
            ? self::hit('A04', 'salutation', $salutation, 'Omit the sole-trader legal suffix in a team greeting.') : null;
    }

    private function contactReason(array $intro, string $host, bool $multiHost): array
    {
        $reason = $intro['reason'];
        $prose = preg_replace('~(?:https?://|www\.(?=[^\s<>]*[/\?#]))[^\s<>“”"„]+~iu', '', $reason);
        if (!$multiHost && self::mentionsHost($intro['statement'], $host) && self::mentionsHost($prose ?? '', $host)) {
            return [self::hit('K01', 'contact_reason', $reason, 'The contact reason repeats the host already named in the finding statement.', 'warning')];
        }
        return [];
    }

    private function contactReasonUrls(string $reason, array $paragraphs, string $approved = ''): array
    {
        if ($reason === $approved) $reason = '';
        // A changed or exported body may no longer carry the reason recorded in the rendering context.
        foreach ($paragraphs as $paragraph) {
            if ($paragraph === $approved) continue;
            if (preg_match('~(?:^|[.!?]\h+)(?:I am writing to you because|Ich wende mich an Sie, weil'
                .'|(?:auf der Seite|on the page)\h+[„“"](?:https?://|/)[^"“”\r\n]+["“”][^\r\n]*\b(?:address|contact|mailbox|Adresse|Kontakt|Postfach)\b'
                .'|(?:the|your|die|das|ihre?)\h+[^\r\n]+\b(?:lists|names|nennt|verweist)\b)[^\r\n]*~iu', $paragraph, $match)) {
                $reason .= "\n".$match[0];
            }
        }
        $hits = [];
        if (preg_match('~\b(?:the page|die Seite|auf der Seite|on the page)\h+[„“"](?:https?://|/)[^\r\n"“”]+["“”]~iu', $reason)) {
            $hits[] = self::hit('N01', 'contact_reason', '', 'Name the contact source by page type and host.', 'warning');
        }
        if (preg_match('~(?:https?://|\bwww\.(?=[^\s<>]*[/\?#]))[^\s<>"„“”]+~iu', $reason)) {
            $hits[] = self::hit('N02', 'contact_reason', '', 'Omit full URLs from the contact reason.', 'warning');
        }
        return $hits;
    }

    private function affectedLocation(string $opening, string $language, string $host, ?array $parameters, ?string $parameterLocation): array
    {
        return array_values(array_filter([
            $this->pageSlug($opening),
            $this->scriptAsPage($opening),
            $this->parameterList($opening, $language, $host, $parameters, $parameterLocation),
            $parameterLocation !== null && $parameterLocation !== ''
                && preg_match('/^(?:Betroffen (?:ist|sind)|The issue affects)\b[^\r\n]*\bparameter(?:n|s)?\b/iu', $opening)
                && !$this->hasParameterLocation($opening) ? self::memberHit('BELEG', null, 'affected_location', self::LOCATION_REQUIRED) : null,
        ]));
    }

    private function hasParameterLocation(string $opening, bool $numbered = false): bool
    {
        // Any quoted or bare path in the first sentence counts; the exact-path comparison afterwards decides whether it is right.
        $quoted = '["„“][^"„“”\r\n]*["“”]';
        $sentence = preg_split('~'.$quoted.'(*SKIP)(*F)|[.!?](?=\s|$)|\R~u', $opening, 2)[0] ?? '';
        return preg_match('~["„“]/[^"„“”\r\n]*["“”]|(?<![\w"„“])/(?!/)[\w%./-]*|\b(?:auf der Startseite|on the home ?page)\b~iu', $sentence) === 1;
    }

    private function pageSlug(string $opening): ?array
    {
        if (preg_match('/\b(?:Seite|the page)\s+["„“]([^"„“”\r\n]+)["“”]/iu', $opening, $page)
            && preg_match('/^[\p{Ll}\p{N}]+(?:-[\p{Ll}\p{N}]+)*$/uD', $page[1])) {
            return self::hit('F01', 'affected_location', $opening, 'Use the supported function or generic location instead of the page slug.');
        }
        return null;
    }

    private function scriptAsPage(string $opening): ?array
    {
        $script = '(?:[\w./-]+\.(?:php\d*|phtml|aspx?|jsp|cgi|pl|cfm))';
        if (preg_match('~\b(?:Seite|page)\s+(?:(?:at|unter)\s+)?["„“]?'.$script.'(?:["“”]|(?=\s|[.,;]|$))~iu', $opening)
            || preg_match('~^(?:Betroffen (?:ist|sind)|The issue affects)\s+(?:(?:die|das|der|the)\s+)?["„“]?'.$script.'(?:["“”]|(?=\s|[.,;]|$))~iu', $opening)) {
            return self::hit('F02', 'affected_location', $opening, 'Use the script path only as a location after naming the parameter.');
        }
        return null;
    }

    private function parameterList(string $opening, string $language, string $host, ?array $parameters, ?string $parameterLocation,
        bool $writerRules = false): ?array
    {
        $expected = array_values(array_unique($parameters ?? [], SORT_STRING));
        sort($expected, SORT_STRING);
        $quote = $language === 'de' ? '„([^“\r\n]+)“' : '“([^”\r\n]+)”';
        $mentions = [];
        $prose = $opening;
        if ($writerRules) {
            $prose = preg_replace_callback('/'.$quote.'/u', static function (array $match) use (&$mentions): string {
                if (str_starts_with($match[1], '/')) return $match[0];
                $mentions[] = $match[1];
                return ' ';
            }, $opening) ?? $opening;
        } elseif (preg_match('/\b(?:URL[- ]?Parameter(?:n|s)?|query parameters?)\s+/iu', $opening, $marker, PREG_OFFSET_CAPTURE)) {
            $offset = $marker[0][1] + strlen($marker[0][0]);
            $tail = substr($opening, $offset);
            $separator = '(?:\s*,\s*(?:(?:and|und|sowie)\s+)?|\s+(?:and|und|sowie)\s+)';
            if (preg_match('/^'.$quote.'(?:'.$separator.$quote.')*/u', $tail, $list)) {
                preg_match_all('/'.$quote.'/u', $list[0], $keys);
                $mentions = $keys[1];
                $prose = substr($opening, 0, $offset).substr($tail, strlen($list[0]));
            }
        }
        $mentions = array_values(array_unique($mentions, SORT_STRING));
        sort($mentions, SORT_STRING);
        if ($parameterLocation !== null && $parameterLocation !== '/') {
            $path = $language === 'de' ? '„'.$parameterLocation.'“' : '“'.$parameterLocation.'”';
            $prose = str_replace($path, '', $prose);
        }
        $url = '~\b[a-z][a-z0-9+.-]*://\S+|(?:^|[\s"„“])//\S+|/[^\s"“”]*[?\#][^\s"“”]+~iu';
        $record = '~/(?:\d+|[a-f\d]{8}-[a-f\d]{4}-[a-f\d-]{22,}|[a-f\d]{16,})(?=[/\s"”“,.]|$)'
            .'|\b(?:ID|Kennung|record|item|Datensatz)\s*[:=#]?\s*\d+\b~iu';
        if (($parameters !== null && $mentions !== $expected) || self::mentionsHost($opening, $host)
            || preg_match($url, $prose) || preg_match($record, $prose)) {
            return self::hit('F03', 'affected_location', $opening, 'Name exactly the quoted writer parameters and omit full URLs, host names and record identifiers.');
        }
        return null;
    }

    private function evidence(string $body, array $originals): array
    {
        if (!$originals) return [];
        // Split on line endings only. Spaces, encoding and every other byte must match the recorded value.
        $counts = array_count_values(preg_split('/\r\n|\n|\r/', $body));
        $hits = [];
        foreach (array_count_values($originals) as $original => $expected) {
            $actual = $counts[$original] ?? 0;
            if ($actual !== $expected) {
                $hits[] = self::hit('P01', 'evidence', $actual > $expected ? '[Repeated original PoC line]' : '[Original PoC line missing or altered]', 'Each member needs its exact original PoC on a line of its own.');
            }
        }
        return $hits;
    }

    private function receiptRetest(array $paragraphs, ?bool $thirdParty): array
    {
        if ($thirdParty !== false) return [];
        foreach ($paragraphs as $receipt) {
            if (preg_match('/\b(?:confirm receipt|acknowledg\w*|retest|erneut (?:prüfen|testen)|prüfe .{0,65} erneut|Eingang der Meldung)\b/iu', $receipt)
                && preg_match('/\b(?:those responsible|(?:die|den|der) (?:zuständigen )?Verantwortlichen(?: der Website)?)\b/iu', $receipt)) {
                return [self::hit('R01', 'receipt_retest', $receipt, 'Refer to separate responsible parties only when addressing a third party.')];
            }
        }
        return [];
    }

    private function securityTxtAdvice(array $paragraphs, array $context): array
    {
        $recommendation = EmailWritingBlocks::SECURITY_TXT_RECOMMENDATION_PATTERN;
        $advice = self::firstMatching($paragraphs, $recommendation);
        $linkPattern = 'https?://(?:www\.)?(?:bsi\.bund\.de|securitytxt\.org)(?:/[^\s<>]*|(?=\s|$))';
        $bareLink = '~\A'.$linkPattern.'\s*\z~i';
        $linkLead = EmailWritingBlocks::SECURITY_TXT_GUIDE_LEAD_PATTERN;
        $sharedBlocks = ($context[EmailWritingBlocks::TEMPLATE_V4] ?? null) === EmailWritingBlocks::TEMPLATE_V4_SECURITY_ADVICE
            ? ($context['sharedBlocks'] ?? []) : [];
        $hits = [];
        foreach ($paragraphs as $index => $paragraph) {
            if (!preg_match('~\A\h*(?:'.$linkLead.')(?:\s*('.$linkPattern.'))?\s*\z~iu', $paragraph, $match)) continue;
            $link = $match[1] ?? '';
            if ($link === '' && !preg_match($bareLink, $paragraphs[$index + 1] ?? '', $match)) continue;
            if (!preg_match($recommendation, $paragraphs[$index - 1] ?? '')
                && !self::securityTxtGuideInRecommendedBlock($paragraphs, $index, $sharedBlocks)) {
                $hits[] = self::hit('T03', 'security_txt', $link === '' ? trim($paragraph)."\n\n".$match[0] : $paragraph,
                    'Include the recommendation to publish a security.txt file before its guide link.');
            }
        }
        preg_match_all('~'.$linkPattern.'~i', $advice, $inline);
        $links = [...$inline[0], ...array_values(preg_grep($bareLink, $paragraphs))];
        if ($advice === '' && !$links) return $hits;
        if (!empty($context['publishedSecurityTxt']) || EmailWritingBlocks::isSecurityTxt($context['contactSource'] ?? null)) {
            return [...$hits, self::hit('T01', 'security_txt', $advice !== '' ? $advice : $links[0], 'Omit the recommendation when security.txt is already published or supplied the contact.')];
        }
        return [...$hits, ...$this->securityTxtLink($links, $context['operatorCountry'] ?? null)];
    }

    private static function securityTxtGuideInRecommendedBlock(array $paragraphs, int $guideIndex, array $blocks): bool
    {
        foreach ($blocks as $block) {
            $parts = preg_split('/\R[\t ]*\R/u', $block) ?: [];
            if (self::firstMatching($parts, EmailWritingBlocks::SECURITY_TXT_RECOMMENDATION_PATTERN) === '') continue;
            foreach (array_keys($parts, $paragraphs[$guideIndex], true) as $index) {
                $start = $guideIndex - $index;
                if ($start >= 0 && array_slice($paragraphs, $start, count($parts)) === $parts) return true;
            }
        }
        return false;
    }

    private function securityTxtLink(array $links, ?string $country): array
    {
        if ($country === null || !$links) return [];
        $dach = in_array(strtoupper($country), ['DE', 'AT', 'CH'], true);
        foreach ($links as $link) {
            if ($dach !== (preg_match('~^https?://(?:www\.)?bsi\.bund\.de(?:/|$)~i', $link) === 1)) {
                return [self::hit('T02', 'security_txt', $link, 'Use the BSI link for a documented DE, AT or CH operator seat and the international link for other documented seats.')];
            }
        }
        return [];
    }

    /** Recognize the opening paragraph of existing plain-text exports. */
    public static function intro(array $paragraphs, ?string $operatorSentence = null): array
    {
        foreach (array_slice($paragraphs, 0, 3) as $paragraph) {
            if (preg_match('/\A((?:I found|I would like to report|ich habe|ich möchte Ihnen vertraulich)\b.*?(?:[.!?](?=\s|$)|$))\s*(.*)/isu', $paragraph, $parts)) {
                $reason = preg_split(EmailWritingBlocks::forwardingPattern($operatorSentence), $parts[2], 2)[0];
                return ['statement' => $parts[1], 'reason' => trim($reason)];
            }
        }
        return ['statement' => '', 'reason' => ''];
    }

    private static function firstMatching(array $paragraphs, string $pattern): string
    {
        foreach ($paragraphs as $paragraph) {
            if (preg_match($pattern, $paragraph)) return $paragraph;
        }
        return '';
    }

    private static function mentionsHost(string $text, string $host): bool
    {
        $host = preg_replace('/^www\./i', '', $host);
        return $host !== '' && preg_match('/(?<![\w.@-])(?:www\.)?'.preg_quote($host, '/').'(?![\w-]|\.[\w-])/iu', $text) === 1;
    }

    private static function hit(string $rule, string $block, string $quote, string $summary, string $severity = 'error'): array
    {
        // The quote should locate the issue without copying original proof URLs into audit metadata.
        $quote = preg_replace('~https?://[^\s“”"„]+[?\#][^\s“”"„]*~iu', '[URL with query or fragment]', $quote) ?? '';
        $checkId = WriterRules::checkId($rule);
        return ['rule' => $rule, 'block' => $block, 'quote' => mb_substr($quote, 0, 350), 'summary' => $summary, 'severity' => $severity]
            + ($checkId === null ? [] : ['check_id'=>$checkId, 'source'=>WriterRules::SOURCE]);
    }
}
