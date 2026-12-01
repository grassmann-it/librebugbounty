<?php

declare(strict_types=1);

namespace App\Service\EmailLint;

use App\Pipeline\Operator\OperatorDirectory;
use App\Service\EmailPreparationService;
use App\Service\EmailWritingBlocks;
use App\Service\RecipientEvidence;
use App\Service\ReportRoundService;
use App\Service\WriterContactDecision;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final class EmailLintContext
{
    public static function fromRevision(Connection $db, string $finding, array $basis, array $config, array $rendered): array
    {
        preg_match_all('/^(?:Affected website|Betroffene Website): ([^\r\n]+)$/m', $basis['technical'], $headings);
        $bundle = $basis['bundleSites'] ?? [];
        $host = $bundle[0] ?? $headings[1][0] ?? throw new \DomainException('The final email has no stored affected host.');
        if (isset($basis['writerRules'])) {
            $originals = [];
        } elseif ($bundle) {
            $originals = $db->fetchFirstColumn('SELECT COALESCE(poc_url,url) FROM finding WHERE id IN (?)',
                [[...isset($basis['evidenceLead']) ? [] : [$finding], ...array_keys($basis['bundle'] ?? [])]], [ArrayParameterType::STRING]);
        } else {
            $originals = [];
            foreach (preg_split('/^(?:Affected website|Betroffene Website): /m', $basis['technical'], -1, PREG_SPLIT_NO_EMPTY) as $member) {
                // The technical renderer places each original on its own line before links to further reading.
                if (preg_match('~^https?://[^\r\n]+$~mi', $member, $original)) $originals[] = $original[0];
            }
        }
        $contactSource = $basis['platformContact']['source'] ?? $config['lintContactSource'] ?? $db->fetchOne('SELECT source FROM finding_contact_route WHERE finding_id=? AND revision=?',
            [$finding, $basis['emailContact']['revision'] ?? null]);
        $blockValues = $config['blockValues'] ?? [];
        $analysis = ReportRoundService::modelInput($basis)['finding_analysis'] ?? [];
        $context = [
            'host' => $host,
            'components' => $basis['selected_findings'],
            'multiHost' => count(array_unique($bundle ?: $headings[1])) > 1,
            'bundleSites' => $bundle,
            'originals' => $originals,
            'contactSource' => is_string($contactSource) ? $contactSource : null,
            'publishedSecurityTxt' => isset($blockValues[EmailWritingBlocks::OMIT_SECURITY_TXT])
                || (isset($basis['platformContact']) ? EmailWritingBlocks::isSecurityTxt($contactSource) : WriterContactDecision::publishedSecurityTxt($db, $finding)),
            'operatorCountry' => isset($basis['writerRules']) ? null : self::operatorCountry($db, $basis['platformContact']['domain'] ?? $host),
            'parameters' => $analysis['parameter'] ?? null,
            'parameterLocation' => $analysis['parameter_location'] ?? null,
            'thirdParty' => $basis['bundleExternal'] ?? (isset($rendered['intro']) || $blockValues
                ? isset($blockValues[EmailWritingBlocks::THIRD_PARTY])
                : (isset($basis['emailContact']['relation']) ? $basis['emailContact']['relation'] === 'third_party' : null)),
        ];
        if (!isset($basis['writerRules']) && ReportRoundService::supportsWriterRules($db)) {
            $context['legacyBundleWithoutOutline'] = $bundle !== [] && !isset($basis['bundleOutline']);
            $context['legacyEvidenceMissing'] = $bundle === [] && empty($analysis['parameter'])
                && EmailPreparationService::requiresParameter($basis['selected_findings']);
        }
        if (isset($basis['writerRules'])) {
            $contact = $basis['contactDecision'] ?? [];
            $routes = $contact['routes'] ?? [];
            $route = reset($routes) ?: [];
            $context['operatorCountry'] = $route['country'] ?? null;
            $context['thirdParty'] = $blockValues
                ? isset($blockValues[EmailWritingBlocks::THIRD_PARTY]) : ($basis['emailContact']['relation'] ?? null) === 'third_party';
            $context['writerRules'] = $basis['writerRules'];
            $context['languageDecision'] = $contact;
            $context['caseMembers'] = $basis['caseMembers'];
            $context['bundleSections'] = $rendered['bundleSections'] ?? $basis['bundleSections'] ?? [];
            if (isset($basis['emailContact']) && ($basis['outputKind'] ?? null) !== 'form_text' && !empty($config[EmailWritingBlocks::TEMPLATE_V4])) {
                $context[EmailWritingBlocks::TEMPLATE_V4] = $config[EmailWritingBlocks::TEMPLATE_V4];
            }
            $context['sharedBlocks'] = $rendered['sharedBlocks'] ?? [];
            $context['technical'] = $rendered['technical'] ?? null;
            $context['expectedSalutation'] = $blockValues['{salutation}'] ?? '';
            $context['expectedReason'] = $blockValues['{contact_reason}'] ?? '';
            $context['needsForwarding'] = $rendered['expectedForwarding'] ?? 0;
            $context['needsContactReason'] = $context['thirdParty'] || count(array_unique(array_column($routes, 'source'))) > 1
                || (bool) array_filter($routes, static fn (array $route): bool => $route['purpose'] !== '');
            if (!EmailWritingBlocks::revisionAllowsContactReason($basis, $config)) {
                $context['expectedReason'] = '';
                $context['needsContactReason'] = false;
            }
            $context['publishedSecurityTxt'] = $context['publishedSecurityTxt'] || WriterContactDecision::routesPublishSecurityTxt($routes);
        }
        if (isset($basis['platformBundle'])) {
            $context['platformBundle'] = true;
            $context['platformBody'] = $rendered['body'];
            $context['platformTechnical'] = $rendered['platformTechnical'] ?? '';
            $context['technical'] = $rendered['technical'];
            $context['platformSubject'] = EmailPreparationService::roundSubject($basis, $host, $config);
            $context['platformStatement'] = $rendered['intro']['statement'];
            $context['expectedSalutation'] = $rendered['salutation'];
            $context['expectedReason'] = $rendered['intro']['reason'];
            $context['needsForwarding'] = $rendered['expectedForwarding'];
            $context['thirdParty'] = false;
        }
        if (EmailWritingBlocks::usesBundleTemplate($basis, $config)) {
            $context['contactSource'] = RecipientEvidence::bundleSource($basis);
            $context['expectedSalutation'] = $rendered['salutation'];
            $context['expectedReason'] = $rendered['intro']['reason'];
            $context['thirdParty'] = !isset($basis['platformBundle'])
                && (RecipientEvidence::bundleRoute($basis)['relation'] ?? $basis['emailContact']['relation'] ?? null) === 'third_party';
            if (!isset($context['platformSubject']) && ($config[EmailWritingBlocks::TEMPLATE_V4] ?? null) === EmailWritingBlocks::TEMPLATE_V4_BUNDLE_FOLLOWUP) {
                $context['bundleSubject'] = EmailPreparationService::roundSubject($basis, $host, $config);
            }
        }
        if (!empty($rendered['requireOperatorForwarding'])) {
            $context['requireOperatorForwarding'] = true;
            $context['needsForwarding'] = $rendered['expectedForwarding'];
            $context['technical'] = $rendered['technical'];
        }
        return $context + array_intersect_key($basis, ['bundleMemberCount'=>true])
            + array_intersect_key($rendered, ['intro' => true, 'opening' => true, 'salutation' => true, 'operatorForwardingSentence'=>true]);
    }

    private static function operatorCountry(Connection $db, string $host): ?string
    {
        if (!$db->fetchOne("SELECT 1 FROM sqlite_master WHERE type='table' AND name='operator_host'")) return null;
        try {
            return (new OperatorDirectory($db))->resolve($host, null, new \DateTimeImmutable())['territory'] ?? null;
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
