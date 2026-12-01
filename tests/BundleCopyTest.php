<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\EmailPreparationService;
use App\Service\EmailWritingBlocks;
use App\Service\EmailWritingProfileService;
use App\Service\ReportRoundService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class BundleCopyTest extends TestCase
{
    public function testBundleOutlineRendersEveryMemberAndOneSharedEnvelope(): void
    {
        $sites = ['alpha.invalid'];
        $cases = [
            self::member($sites[0], "Opaque A\n\nOpaque A continuation"),
            self::member($sites[0], 'Opaque B'),
        ];
        $basis = [
            'language' => 'de',
            'bundleSites' => $sites,
            'bundleExternal' => false,
            'technical' => EmailPreparationService::bundleTechnical($cases, 'de'),
        ];
        $bundle = EmailPreparationService::bundleText($cases, 'de', bundleExternal: false);
        $editorial = [
            'bundleOutline' => $bundle['outline'],
            'technical' => $bundle['technical'],
        ];
        $round = ['editorial_context' => json_encode($editorial, JSON_THROW_ON_ERROR)];
        $rendered = EmailWritingBlocks::renderRevision(
            ReportRoundService::withEditorialTechnical($basis, $round),
            self::draft(),
            [],
            new EmailWritingProfileService($this->createMock(Connection::class)),
        );

        self::assertSame(implode("\n\n", [
            'Guten Tag,',
            'ich möchte Ihnen vertraulich mehrere Sicherheitsbefunde auf alpha.invalid melden. Bitte geben Sie diesen Bericht an das Team oder den Dienstleister weiter, der Ihre Website betreut.',
            'Shared explanation A.',
            'Website: alpha.invalid',
            'Befund 1',
            "Opaque A\n\nOpaque A continuation",
            'Repeated individual paragraph.',
            'Befund 2',
            'Opaque B',
            'Repeated individual paragraph.',
            'Shared remediation A.',
            'Vielen Dank für Ihre Unterstützung.',
        ]), $rendered['body']);
        self::assertSame('Guten Tag,', $rendered['salutation']);
    }

    public function testBundleUsesProfileSalutationAndContactReasonOnce(): void
    {
        $blocks = [
            ['position' => 'start', 'name' => 'introduction_en', 'text' => "{salutation}\n\n{statement}\n\n{contact_reason}\n\nShared profile paragraph."],
            ['position' => 'opening', 'name' => 'repeat_reason_en', 'text' => '{Kontaktgrund}'],
            ['position' => 'closing', 'name' => 'closing_en', 'text' => 'Profile closing.'],
        ];
        $payload = json_encode(['blocks' => $blocks, 'examples' => []], JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $payload);
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturn([
            'payload_json' => $payload, 'payload_sha256' => $hash, 'profile_id' => 'test-profile',
            'revision' => 1, 'archived' => false, 'created_at' => '2000-01-01T00:00:00+00:00',
        ]);
        $bundle = EmailPreparationService::bundleText([
            self::member('alpha.invalid', 'Opaque A'),
            self::member('beta.invalid', 'Opaque B', ['A', 'B']),
        ], 'en', bundleExternal: true);
        $basis = [
            'language' => 'en',
            'bundleSites' => ['alpha.invalid', 'beta.invalid'],
            'bundleExternal' => true,
            'bundleOutline' => $bundle['outline'],
            'technical' => $bundle['technical'],
        ];
        $style = ['mode' => EmailWritingProfileService::STRUCTURE_ONLY, 'id' => 'test-profile', 'owner' => 'test-owner', 'revision' => 1, 'hash' => $hash];
        $reason = 'Neutral contact reason.';
        $config = ['writingStyle' => $style, 'blockValues' => ['{salutation}' => 'Dear Example team,', '{contact_reason}' => $reason, '{Kontaktgrund}' => $reason]];
        $rendered = EmailWritingBlocks::renderRevision($basis, self::draft(), $config, new EmailWritingProfileService($connection));

        self::assertSame(implode("\n\n", [
            'Dear Example team,',
            'I am reporting several security findings for the following websites: alpha.invalid, beta.invalid.',
            $reason,
            'Shared profile paragraph.',
            'Shared explanation A.',
            'Shared explanation B.',
            'Site: alpha.invalid',
            'Finding 1',
            'Opaque A',
            'Repeated individual paragraph.',
            'Site: beta.invalid',
            'Finding 2',
            'Opaque B',
            'Repeated individual paragraph.',
            'Shared external remediation A.',
            'Shared external remediation B.',
            'Profile closing.',
        ]), $rendered['body']);
        self::assertSame($reason, $rendered['intro']['reason']);
    }

    public function testSavedBundleAndSingleFindingKeepTheirOriginalRendering(): void
    {
        $profiles = new EmailWritingProfileService($this->createMock(Connection::class));
        $basis = ['language' => 'en', 'technical' => 'Opaque single finding'];
        $draft = self::draft();
        self::assertSame("Prior opening.\n\nOpaque single finding\n\nPrior closing.",
            EmailWritingBlocks::renderRevision($basis, $draft, [], $profiles)['body']);

        $basis['bundleSites'] = ['alpha.invalid', 'beta.invalid'];
        $basis['bundleExternal'] = false;
        $round = ['editorial_context' => '{"technical":"Opaque saved bundle"}'];
        self::assertSame("I would like to report several security findings on alpha.invalid, beta.invalid to you confidentially.\n\nOpaque saved bundle\n\nPrior closing.",
            EmailWritingBlocks::renderRevision(ReportRoundService::withEditorialTechnical($basis, $round), $draft, [], $profiles)['body']);
    }

    #[TestWith(['de', 'Teil 3 von 3 (insgesamt 9 Websites)'])]
    #[TestWith(['en', 'Part 3 of 3 (9 websites in total)'])]
    public function testShortenedBundleSubjectKeepsItsPartNumber(string $language, string $label): void
    {
        $sites = array_map(static fn (int $number): string => str_repeat('a', 60).'.'.str_repeat('b', 60).".$number.example", range(1, 4));
        $basis = [
            'language'=>$language, 'bundleSites'=>$sites, 'caseMembers'=>[], 'emailContact'=>[],
            'bundleOutline'=>[], 'selected_findings'=>[['label'=>'Cross-Site Scripting', 'certainty'=>'confirmed']],
            'writerRules'=>'fixture', 'bundleSequence'=>['part'=>3, 'parts'=>3, 'totalSites'=>9],
        ];
        $current = [EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_BUNDLE_FOLLOWUP];
        $subject = EmailPreparationService::roundSubject($basis, $sites[0], $current);
        self::assertLessThanOrEqual(250, mb_strlen($subject));
        self::assertStringEndsWith(' · '.$label, $subject);
        self::assertStringNotContainsString($label, EmailPreparationService::roundSubject($basis, $sites[0],
            [EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_BUNDLE]));
    }

    #[TestWith(['de', 'Teil 3 von 3 (insgesamt 9 Websites)', '2 Websites der '])]
    #[TestWith(['en', 'Part 3 of 3 (9 websites in total)', '2 websites using '])]
    public function testPlatformBundleSubjectFitsWithAndWithoutAPartLabel(string $language, string $label, string $operatorWording): void
    {
        $domain = 'platform.example';
        $company = str_repeat('Ä', 190).' GmbH';
        $basis = [
            'language'=>$language, 'bundleSites'=>['one.example', 'two.example'], 'caseMembers'=>[], 'emailContact'=>[],
            'bundleOutline'=>[], 'selected_findings'=>EmailPreparationService::selectedFindings(['xss_confirmed', 'sqli_suspected']),
            'platformContact'=>['domain'=>$domain], 'platformBundle'=>['evidence'=>[
                ['name'=>$company, 'excerpt'=>$company, 'linkedHost'=>$domain, 'operatorLinkVerified'=>true],
            ]],
        ];
        $config = [EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_BUNDLE_FOLLOWUP];
        $stored = EmailPreparationService::roundSubject($basis, 'one.example', [EmailWritingBlocks::TEMPLATE_V4=>EmailWritingBlocks::TEMPLATE_V4_BUNDLE]);
        self::assertGreaterThan(250, mb_strlen($stored));
        self::assertStringEndsWith($company, $stored);

        $unnumbered = EmailPreparationService::roundSubject($basis, 'one.example', $config);
        self::assertSame(250, mb_strlen($unnumbered));
        self::assertStringContainsString($operatorWording, $unnumbered);
        self::assertStringEndsWith('…', $unnumbered);
        self::assertTrue(mb_check_encoding($unnumbered, 'UTF-8'));

        $basis['bundleSequence'] = ['part'=>3, 'parts'=>3, 'totalSites'=>9];
        $subject = EmailPreparationService::roundSubject($basis, 'one.example', $config);
        self::assertSame(250, mb_strlen($subject));
        self::assertStringContainsString($operatorWording, $subject);
        self::assertStringEndsWith('… · '.$label, $subject);
        self::assertTrue(mb_check_encoding($subject, 'UTF-8'));
    }

    #[DataProvider('generatedBundleTypes')]
    public function testGeneratedSharedBlocksAreRenderedOncePerBundle(array $memberCodes, array $counts, string $language = 'en'): void
    {
        $class = new ReflectionClass(EmailPreparationService::class);
        $service = $class->newInstanceWithoutConstructor();
        $generator = $class->getMethod('technicalBlocks');
        $hosts = ['alpha.invalid', 'beta.invalid'];
        $placeholders = ['Individual marker alpha.', 'Individual marker beta.'];
        $cases = [];
        $observations = [];
        foreach ($memberCodes as $index => $codes) {
            $case = self::member($hosts[$index], $placeholders[$index]);
            $case['technicalBlocks'] = $generator->invoke($service, $hosts[$index], $codes, $placeholders[$index], $language, [], false);
            array_push($observations, ...array_column($case['technicalBlocks'], 'memberText'));
            $cases[] = $case;
        }
        $bundle = EmailPreparationService::bundleText($cases, $language, bundleExternal: false);
        $basis = ['language' => $language, 'bundleSites' => $hosts, 'bundleExternal' => false,
            'technical' => $bundle['technical'], 'bundleOutline' => $bundle['outline']];
        $rendered = EmailWritingBlocks::renderRevision($basis, self::draft(), [], new EmailWritingProfileService($this->createMock(Connection::class)));
        $body = $rendered['body'];

        foreach ($counts as $kind => $count) {
            self::assertCount($count, $bundle['outline'][$kind]);
            foreach ($bundle['outline'][$kind] as $text) {
                self::assertSame(1, substr_count($body, $text));
            }
        }
        foreach ($placeholders as $placeholder) {
            self::assertSame(1, substr_count($body, $placeholder));
        }
        foreach (array_count_values($observations) as $text => $count) {
            self::assertSame($count, substr_count($body, $text));
        }
    }

    public static function generatedBundleTypes(): iterable
    {
        yield 'same type' => [[['error_disclosure'], ['error_disclosure']], ['explanation' => 1, 'remediation' => 1, 'reference' => 1], 'de'];
        yield 'shared reference' => [[['error_disclosure'], ['information_disclosure']], ['explanation' => 2, 'remediation' => 2, 'reference' => 1]];
        yield 'combined error and information' => [[['error_disclosure'], ['error_disclosure', 'information_disclosure']], ['explanation' => 2, 'remediation' => 1, 'reference' => 1]];
        yield 'two mixed members with XSS' => [[['xss_confirmed', 'error_disclosure'], ['xss_confirmed', 'error_disclosure']], ['explanation' => 2, 'remediation' => 2, 'reference' => 1]];
        yield 'translated confirmations' => [[['sqli_confirmed'], ['sql_error_confirmed']], ['explanation' => 0, 'remediation' => 2, 'reference' => 0], 'de'];
        yield 'database observations and file inclusion' => [[['sql_error_observation', 'lfi_suspected'], ['rfi_suspected']], ['explanation' => 1, 'remediation' => 2, 'reference' => 2]];
    }

    private static function member(string $host, string $attachment, array $types = ['A']): array
    {
        $blocks = [['text' => 'Header']];
        foreach ($types as $type) {
            $explanation = "Shared explanation $type.";
            $remediation = "Shared remediation $type.";
            $blocks[] = ['text' => $explanation, 'shared' => [['kind' => 'explanation', 'type' => $type, 'text' => $explanation]]];
            $blocks[] = [
                'text' => $remediation,
                'shared' => [['kind' => 'remediation', 'type' => $type, 'text' => $remediation, 'externalText' => "Shared external remediation $type."]],
            ];
        }
        $blocks[] = ['text' => $attachment];
        $blocks[] = ['text' => 'Repeated individual paragraph.'];
        return [
            'host' => $host,
            'operator' => '',
            'parameters' => [],
            'components' => [['label' => 'Example label']],
            'technical' => implode("\n\n", array_column($blocks, 'text')),
            'technicalBlocks' => $blocks,
        ];
    }

    private static function draft(): array
    {
        return ['subject' => 'Prior subject', 'opening' => 'Prior opening.', 'closing' => 'Prior closing.'];
    }
}
