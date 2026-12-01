<?php

declare(strict_types=1);

namespace App\Service;

final class WriterRules
{
    public const VERSION = 'writer-rules-v2';
    public const SOURCE = 'code_core';

    public const AFFECTED_SENTENCE = 'Use the selected language and each finding’s approved parameters and location. '
        .'Copy the full approved path exactly, including capitalization, the filename and any trailing slash. Quote the path and each parameter. '
        .'The neutral path form is always valid. When no path is supported, give the parameters alone. Omit hosts, queries, fragments and discarded segments. '
        .'Name an action and its scope only when a matching visible control supports them for every named parameter. '
        .'Search requires a labelled search field. Sorting requires a visible sorting control. Filtering and selection require visible options. '
        .'A form heading, field type, parameter name or function hint alone is insufficient. Use the neutral form for navigation, anchors and conflicting controls. '
        .'Pagination requires a page-number parameter and an observed change to that number. Newsletter actions require the submit control of the same form as the affected field. '
        .'Use a home-page label only when the basis establishes it. Omit the root path when naming a supported action there. '
        .'Keep each location with its own bundle member. The renderer provides each member’s affected sentence when a bundle outline is present. '
        .'Preserve the required JSON fields and leave locally rendered fields to the renderer.';

    /** Stable audit categories and the primary owner of the correction. */
    public const CHECKS = [
        'ORT' => ['basis', 'Copy the full approved location with its original spelling.'],
        'SLUG' => ['basis', 'Use the common location proven for the affected control.'],
        'WURZEL' => ['writer', 'Use the neutral root path when only that path is supported.'],
        'BELEG' => ['writer', 'Name only an action supported for the specific affected parameter.'],
        'UMFANG' => ['writer', 'Name the supported scope or use the approved path form.'],
        'VAGE' => ['writer', 'Give the approved path when available and otherwise name the affected parameter.'],
        'FORMULAR' => ['writer', 'Use the action of the submit control bound to the affected field.'],
        'ANREDE' => ['renderer', 'Render the approved addressee and greeting.'],
        'ROLLE' => ['contact', 'Record the published purpose and account for it in the contact reason.'],
        'PERSPEKTIVE' => ['renderer', 'Use the same contact relation for the greeting, forwarding and retest.'],
        'SPRACHE' => ['contact', 'Use the language selected for the published route.'],
        'HINWEIS' => ['renderer', 'Keep the security.txt recommendation and choose its guide using the documented operator seat.'],
        'ABDECKUNG' => ['renderer', 'Render each selected finding and its proof exactly once.'],
        'PLATTFORM' => ['bundle', 'Establish the shared platform route for each member.'],
        'SAMMELZIEL' => ['bundle', 'Establish the same responsible contact for all members.'],
    ];

    private const ALIASES = [
        'X00' => 'ABDECKUNG', 'S01' => 'ABDECKUNG', 'A01' => 'ANREDE', 'A02' => 'ANREDE', 'A03' => 'ANREDE', 'A04' => 'ANREDE',
        'K01' => 'ROLLE', 'N01' => 'ROLLE', 'N02' => 'ROLLE', 'F01' => 'SLUG', 'F02' => 'BELEG', 'F03' => 'BELEG', 'P01' => 'ABDECKUNG',
        'R01' => 'PERSPEKTIVE', 'T01' => 'HINWEIS', 'T02' => 'HINWEIS', 'T03' => 'HINWEIS', 'XSS-POC' => 'ABDECKUNG',
        'function_not_record_path' => 'ORT', 'affected_function_supported' => 'BELEG', 'parameters_match_poc' => 'BELEG',
        'each_parameter_supported' => 'BELEG', 'operator_identity_supported' => 'ANREDE', 'contact_role_supported' => 'ROLLE',
        'ownership_and_language_supported' => 'PERSPEKTIVE', 'contact_reason_sourced' => 'ROLLE',
        'contact_language_conflict' => 'SPRACHE', 'writer_parameter_missing' => 'BELEG', 'bundle_contact' => 'SAMMELZIEL',
        'platform_contact_missing' => 'PLATTFORM', 'platform_mixed_group' => 'PLATTFORM', 'platform_suspected' => 'PLATTFORM',
        'platform_poc_host_mismatch' => 'PLATTFORM',
    ];

    public static function checkId(string $rule): ?string
    {
        return self::ALIASES[$rule] ?? (isset(self::CHECKS[$rule]) ? $rule : null);
    }
}
