<?php

declare(strict_types=1);

namespace App\Tests\Pipeline\A1;

use App\Pipeline\Profile\ProfileSeeds;
use App\Pipeline\Profile\ProfileValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProfileValidatorTest extends TestCase
{
    public function testAllFiveShippedDefinitionsValidateAndUseTheDecidedRoutes(): void
    {
        $validator = new ProfileValidator();
        $seeds = (new ProfileSeeds())->all();
        self::assertSame(['probe', 'contacts', 'reviewed-text', 'reviewed-gmail', 'continued-xss'], array_keys($seeds));
        foreach ($seeds as $key => $profile) {
            self::assertSame(['errors' => [], 'warnings' => []], $validator->validate($profile), $key);
            self::assertSame('research-gpt-6.2-sol', $profile->routes->research);
            self::assertSame(25, $profile->selection->chunk);
            self::assertEquals((object) [
                'parallel' => 2, 'runMicroUsd' => 0, 'itemMicroUsd' => 0, 'maxRevisions' => 1, 'quotaReservePct' => 15,
            ], $profile->limits);
            if (in_array('write', $profile->steps, true)) {
                self::assertSame('author-gpt-6.2-sol', $profile->routes->author);
                self::assertContains($profile->routes->reviewer, ['reviewer-kimi-k3', 'reviewer-glm-5.4']);
            }
            if (in_array('gmail.draft', $profile->steps, true)) {
                self::assertSame('gmail-writer-gpt-6.2-sol', $profile->routes->gmailWriter);
                self::assertSame(['export.text', 'dedupe', 'gmail.draft'], array_slice($profile->steps, -3));
            }
        }
        self::assertSame('simulation', $seeds['probe']->mode);
        self::assertSame('demo', $seeds['probe']->selection->source);
        self::assertSame('off', $seeds['probe']->hunter);
        self::assertSame('contact.select', end($seeds['contacts']->steps));
        self::assertNull($seeds['contacts']->style);
        self::assertSame('export.text', end($seeds['reviewed-text']->steps));
        self::assertSame('builtin@1', $seeds['reviewed-text']->style);
        $continued = $seeds['continued-xss'];
        self::assertSame('ledger', $continued->selection->source);
        self::assertSame('2026-09-01', $continued->selection->from);
        self::assertSame('epc_sepa', $continued->selection->geo);
        self::assertSame('pure_xss', $continued->selection->kind);
    }

    #[DataProvider('invalidEdits')]
    public function testInvalidDefinitionIsRejected(\Closure $edit, array $issue): void
    {
        $profile = (new ProfileSeeds())->all()['reviewed-gmail'];
        $edit($profile);

        self::assertContains($issue, (new ProfileValidator())->validate($profile)['errors']);
    }

    public static function invalidEdits(): iterable
    {
        yield 'write before contact selection' => [
            static function (\stdClass $profile): void {
                [$profile->steps[6], $profile->steps[7]] = [$profile->steps[7], $profile->steps[6]];
            },
            ['code' => 'invalid_step_order', 'path' => '/steps'],
        ];
        yield 'Gmail before dedupe' => [
            static function (\stdClass $profile): void {
                [$profile->steps[12], $profile->steps[13]] = [$profile->steps[13], $profile->steps[12]];
            },
            ['code' => 'invalid_step_order', 'path' => '/steps'],
        ];
        foreach ([
            'review.full' => ['code' => 'missing_step', 'path' => '/steps', 'step' => 'review.full'],
            'export.text' => ['code' => 'missing_form_branch', 'path' => '/steps'],
            'dedupe' => ['code' => 'incomplete_gmail_branch', 'path' => '/steps'],
        ] as $step => $issue) {
            yield 'missing '.$step => [
                static fn (\stdClass $profile) => $profile->steps = array_values(array_diff($profile->steps, [$step])),
                $issue,
            ];
        }
        yield 'maintenance step' => [
            static fn (\stdClass $profile) => $profile->steps[] = 'sent.reconcile',
            ['code' => 'invalid_step', 'path' => '/steps/14'],
        ];
        yield 'duplicate step' => [
            static fn (\stdClass $profile) => $profile->steps[] = 'select',
            ['code' => 'duplicate_step', 'path' => '/steps/14'],
        ];
        yield 'extra root field' => [
            static fn (\stdClass $profile) => $profile->grantRef = 'not-in-definition',
            ['code' => 'unknown_field', 'path' => '/grantRef'],
        ];
        foreach (['selection', 'routes', 'limits'] as $section) {
            yield 'extra field in '.$section => [
                static fn (\stdClass $profile) => $profile->$section->extra = true,
                ['code' => 'unknown_field', 'path' => '/'.$section.'/extra'],
            ];
        }
        yield 'missing reachable role' => [
            static function (\stdClass $profile): void {
                unset($profile->routes->reviewer);
            },
            ['code' => 'missing_route', 'path' => '/routes/reviewer'],
        ];
        yield 'live demo' => [
            static fn (\stdClass $profile) => $profile->selection->source = 'demo',
            ['code' => 'demo_requires_simulation', 'path' => '/selection/source'],
        ];
        yield 'invalid ISO date' => [
            static fn (\stdClass $profile) => $profile->selection->from = '2026-02-29',
            ['code' => 'invalid_date', 'path' => '/selection/from'],
        ];
        yield 'item budget larger than run budget' => [
            static fn (\stdClass $profile) => $profile->limits->itemMicroUsd = 1,
            ['code' => 'item_budget_exceeds_run', 'path' => '/limits/itemMicroUsd'],
        ];
    }

    public function testCutoffAndLiveBindingsAreCheckedAtRunStart(): void
    {
        $validator = new ProfileValidator();
        $profiles = (new ProfileSeeds())->all();
        $cutoff = new \DateTimeImmutable('2026-09-01T00:30:00+02:00');
        $bindings = ['research-gpt-6.2-sol' => ['model' => 'gpt-6.2-sol', 'family' => 'gpt']];

        self::assertSame([], $validator->validateForRun($profiles['probe'], $cutoff, [])['errors']);
        self::assertSame([], $validator->validateForRun($profiles['contacts'], $cutoff, $bindings)['errors']);
        self::assertSame([], $validator->validate($profiles['continued-xss'])['errors']);
        self::assertSame([
            ['code' => 'unresolved_route', 'path' => '/routes/author'],
            ['code' => 'unresolved_route', 'path' => '/routes/reviewer'],
            ['code' => 'unresolved_route', 'path' => '/routes/gmailWriter'],
        ], $validator->validateForRun($profiles['continued-xss'], $cutoff, $bindings)['errors']);
        self::assertSame([['code' => 'date_after_cutoff', 'path' => '/selection/from']], $validator->validateForRun(
            $profiles['continued-xss'],
            $cutoff->modify('-1 day'),
            $bindings,
        )['errors']);
    }

    public function testMatchingModelOrFamilyWarnsWithoutBlockingLiveValidation(): void
    {
        $validator = new ProfileValidator();
        $profile = (new ProfileSeeds())->all()['reviewed-text'];
        $profile->routes->reviewer = 'separate-review-alias';
        $cutoff = new \DateTimeImmutable('2026-11-26');
        $gpt = ['model' => 'gpt-6.2-sol', 'family' => 'gpt'];
        $bindings = [$profile->routes->research => $gpt, $profile->routes->author => $gpt];
        foreach ([
            ['gpt-6.2-sol', 'same_model'],
            ['gpt-6.2-astra', 'same_model_family'],
        ] as [$reviewModel, $code]) {
            $bindings[$profile->routes->reviewer] = ['model' => $reviewModel, 'family' => 'gpt'];
            self::assertSame([
                'errors' => [],
                'warnings' => [['code' => $code, 'path' => '/routes/reviewer']],
            ], $validator->validateForRun($profile, $cutoff, $bindings));
        }
    }
}
