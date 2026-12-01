<?php

namespace App\Tests;

use App\Command\ImportEmailWritingProfileCommand;
use App\Command\SetEmailWritingProfileSlotCommand;
use App\Service\EmailPreparationException;
use App\Service\EmailPreparationService;
use App\Service\EmailDraftClientInterface;
use App\Service\EmailWritingBlocks;
use App\Service\EmailWritingProfileService;
use App\Service\EmailWritingProfileImport;
use App\Service\FindingService;
use App\Service\SettingsService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Logging\Middleware as SqlLoggingMiddleware;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ExistingConfiguration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Version;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;

final class EmailWritingProfileServiceTest extends DatabaseTestCase
{
    private EmailWritingProfileService $profiles;
    private Session $session;
    private string $locale = 'de';

    protected function usesGermanCopy(): bool
    {
        return false;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new Session(new MockArraySessionStorage());
        $this->profiles = new EmailWritingProfileService($this->entityManager->getConnection());
    }

    public function testBuiltinProfileWorksReadOnlyBeforeTheProfileMigration(): void
    {
        self::assertFalse($this->profiles->available());
        $builtin = $this->profiles->get('builtin');
        self::assertSame('builtin', $builtin['id']);
        self::assertSame(1, $builtin['revision']);
        self::assertTrue($builtin['builtin']);
        self::assertSame('builtin', $this->profiles->defaultSelection()['id']);
        self::assertSame(['builtin'], array_column($this->profiles->all(), 'id'));
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name LIKE 'email_writing_profile%'"));
    }

    public function testUpdatesAppendImmutableRevisionsAndReadsDoNotWrite(): void
    {
        $first = $this->create();
        self::assertSame(1, $first['revision']);
        self::assertSame([['name' => 'Tone example', 'text' => 'PRIVATE_STYLE_EXAMPLE_A']], $first['examples']);
        self::assertSame(1, $first['exampleCount']);
        $second = $this->profiles->save($this->input(['action' => 'update', 'profileId' => $first['id'], 'revision' => $first['revision'], 'instructions' => 'Be brief and courteous.']));
        self::assertSame($first['id'], $second['id']);
        self::assertSame(2, $second['revision']);
        self::assertNotSame($first['payloadHash'], $second['payloadHash']);
        self::assertSame($second['payloadHash'], $this->profiles->get($first['id'])['payloadHash']);
        $before = $this->rows();
        self::assertCount(2, $before['email_writing_profile_revision']);
        $this->profiles->all(); $this->profiles->get($first['id']); $this->profiles->defaultSelection();
        self::assertSame($before, $this->rows());
        foreach (['UPDATE email_writing_profile_revision SET revision=revision', 'DELETE FROM email_writing_profile_revision'] as $sql) {
            try { $this->entityManager->getConnection()->executeStatement($sql); self::fail('Historical profile revision was mutable.'); }
            catch (DbalException) { self::assertSame($before, $this->rows()); }
        }
    }

    public function testSetSlotCommandAppendsOnlyOnConfirmationAndPrintsOnlyTheHash(): void
    {
        $profile = $this->create();
        $id = $profile['id'];
        $text = "  SYNTHETIC_SLOT_COMMAND_COPY ä\r\n\r\nSecond line.\n";
        $file = APP_TEST_ROOT.'/technical-slot.txt';
        file_put_contents($file, $text);
        $command = new CommandTester(new SetEmailWritingProfileSlotCommand($this->profiles));
        $options = ['--profile-id'=>$id, '--slot'=>'xss_cause', '--lang'=>'en', '--file'=>$file];

        self::assertSame(2, $command->execute($options));
        self::assertStringNotContainsString('SYNTHETIC_SLOT_COMMAND_COPY', $command->getDisplay());
        self::assertSame(0, $command->execute($options + ['--dry-run'=>true]));
        $hash = trim($command->getDisplay());
        self::assertSame($hash.PHP_EOL, $command->getDisplay());
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $hash);
        self::assertSame([$profile['revision']], array_column($this->profiles->history($id), 'revision'));

        self::assertSame(0, $command->execute($options + ['--yes'=>true]));
        self::assertSame($hash.PHP_EOL, $command->getDisplay());
        [$saved, $original] = $this->profiles->history($id);
        self::assertSame($original['revision'] + 1, $saved['revision']);
        self::assertSame($hash, $saved['payloadHash']);
        self::assertSame(['en'=>['xss_cause'=>$text]], $saved['technicalSlots']);
        self::assertArrayNotHasKey('technicalSlots', $original);

        $badSlot = ['--slot'=>'opening'] + $options;
        self::assertSame(1, $command->execute($badSlot + ['--yes'=>true]));
        self::assertStringNotContainsString('SYNTHETIC_SLOT_COMMAND_COPY', $command->getDisplay());
        self::assertCount(2, $this->profiles->history($id));

        $edited = $this->profiles->save($this->input(['action'=>'update', 'profileId'=>$id, 'revision'=>$saved['revision'],
            'technicalSlots'=>['en'=>['xss_cause'=>'Attempted overwrite.']]]));
        self::assertSame($saved['technicalSlots'], $edited['technicalSlots']);
        $ref = $this->profiles->selectWorkerStyle($id);
        $this->profiles->archive($id, $edited['revision']);
        self::assertFalse($this->profiles->isActiveRevision($ref));
        self::assertSame($saved['technicalSlots'], $this->profiles->revisionMaterial($ref)['technicalSlots']);
        $this->expectException(EmailPreparationException::class);
        $this->profiles->revisionMaterial(['hash'=>str_repeat('0', 64)] + $ref);
    }

    #[TestWith(['en', 'de'])]
    #[TestWith(['de', 'en'])]
    public function testPathCauseSlotOverridesOnlyTheMatchingPathSegmentLanguage(string $language, string $otherLanguage): void
    {
        $id = $this->create()['id'];
        $this->profiles->setTechnicalSlot($id, 'xss_cause', $language, 'Synthetic parameter cause.', false);
        $this->profiles->setTechnicalSlot($id, 'xss_cause_path', $otherLanguage, 'Synthetic other language.', false);
        $render = fn (array $member): array => EmailWritingBlocks::renderRevision([
            'language'=>$language, 'selected_findings'=>EmailPreparationService::selectedFindings(['xss_confirmed']),
            'caseMembers'=>['fixture'=>$member], 'technical'=>implode("\n\n", [
                'Synthetic evidence.', ...EmailPreparationService::xssRemediationSlots($language, false), EmailPreparationService::OWASP_XSS,
            ]),
        ], ['opening'=>'Synthetic opening.', 'closing'=>'Synthetic closing.'], ['writingStyle'=>
            $this->profiles->selectWorkerStyle($id) + ['mode'=>EmailWritingProfileService::STRUCTURE_ONLY],
        ], $this->profiles);
        $segment = ['inputLocation'=>['type'=>'path_segment', 'position'=>2, 'prefix'=>'/catalog/']];
        $fallback = $render($segment);
        self::assertStringContainsString(EmailPreparationService::xssPathCause($language), $fallback['body']);
        self::assertStringNotContainsString('Synthetic parameter cause.', $fallback['body']);
        self::assertStringNotContainsString('Synthetic other language.', $fallback['body']);
        $parameter = $render(['parameters'=>['term']]);
        self::assertStringContainsString('Synthetic parameter cause.', $parameter['body']);

        $file = APP_TEST_ROOT.'/path-cause.txt';
        $text = 'Synthetic custom URL path cause.';
        file_put_contents($file, $text);
        $command = new CommandTester(new SetEmailWritingProfileSlotCommand($this->profiles));
        self::assertSame(0, $command->execute(['--profile-id'=>$id, '--slot'=>'xss_cause_path', '--lang'=>$language,
            '--file'=>$file, '--yes'=>true]));
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', trim($command->getDisplay()));

        $custom = $render($segment);
        self::assertStringContainsString("\n\n$text\n\n", $custom['body']);
        self::assertStringNotContainsString('Synthetic parameter cause.', $custom['body']);
        self::assertSame('profile', $custom['slot_check']['slots']['xss_cause_path']['variant']);
        self::assertTrue($custom['slot_check']['slots']['xss_cause_path']['present']);
        self::assertSame($parameter['body'], $render(['parameters'=>['term']])['body']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSetSlotKeepsTextOutOfDebugSqlLogsAndProfiler(): void
    {
        self::ensureKernelShutdown();
        $kernel = self::bootKernel(['debug'=>true]);
        self::assertTrue($kernel->isDebug());
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $db = $this->entityManager->getConnection();
        $this->profiles = new EmailWritingProfileService($db);
        $id = $this->create()['id'];

        $logger = new class extends AbstractLogger {
            public array $events = [];
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->events[] = [$level, (string)$message, $context];
            }
        };
        $profiler = $container->get('doctrine.debug_data_holder');
        $profiler->reset();
        $config = clone $db->getConfiguration();
        $config->setMiddlewares([...$config->getMiddlewares(), new SqlLoggingMiddleware($logger)]);
        $logged = DriverManager::getConnection($db->getParams(), $config);
        try {
            $logged->fetchOne('SELECT ?', ['SYNTHETIC_SQL_LOG_CONTROL']);
            $profiles = new EmailWritingProfileService($logged);
            $command = new CommandTester(new SetEmailWritingProfileSlotCommand($profiles));
            $text = "SYNTHETIC_UNLOGGED_SLOT\nSecond line.";
            $path = APP_TEST_ROOT.'/debug-slot.txt';
            file_put_contents($path, $text);
            $options = ['--profile-id'=>$id, '--slot'=>'xss_cause', '--lang'=>'en', '--file'=>$path, '--yes'=>true];
            self::assertSame(0, $command->execute($options));
            self::assertSame($text, $profiles->get($id)['technicalSlots']['en']['xss_cause']);

            $logged->executeStatement("CREATE TEMP TRIGGER fail_slot_write BEFORE INSERT ON email_writing_profile_revision
                BEGIN SELECT RAISE(ABORT, 'Synthetic rejected write'); END");
            self::assertSame(1, $command->execute($options));
            self::assertStringNotContainsString('Synthetic rejected write', $command->getDisplay());
            self::assertSame(2, $profiles->get($id)['revision']);
            foreach ([$profiler->getData(), $logger->events] as $diagnostics) {
                $captured = print_r($diagnostics, true);
                self::assertStringContainsString('SYNTHETIC_SQL_LOG_CONTROL', $captured);
                self::assertStringNotContainsString('SYNTHETIC_UNLOGGED_SLOT', $captured);
            }
        } finally {
            $logged->close();
        }
    }

    public function testStaleEditsArchiveAndDefaultSelectionCannotOverwriteNewerWork(): void
    {
        $first = $this->create();
        $current = $this->profiles->save($this->input(['action' => 'update', 'profileId' => $first['id'], 'revision' => $first['revision'], 'name' => 'Updated profile']));
        $before = $this->rows();
        $actions = [
            fn () => $this->profiles->save($this->input(['action' => 'update', 'profileId' => $first['id'], 'revision' => $first['revision']])),
            fn () => $this->profiles->archive($first['id'], $first['revision']),
            fn () => $this->profiles->setDefault($first['id'], $first['revision'], $this->profiles->defaultSelection()['revision']),
        ];
        foreach ($actions as $action) {
            try { $action(); self::fail('Stale profile revision accepted.'); }
            catch (EmailPreparationException $error) { self::assertSame(409, $error->httpStatus); self::assertSame($before, $this->rows()); }
        }
        $oldDefault = $this->profiles->defaultSelection();
        $this->profiles->setDefault($current['id'], $current['revision'], $oldDefault['revision']);
        $newDefault = $this->profiles->defaultSelection();
        self::assertSame($current['id'], $newDefault['id']);
        self::assertGreaterThan($oldDefault['revision'], $newDefault['revision']);
        try { $this->profiles->setDefault('builtin', 1, $oldDefault['revision']); self::fail('Stale default selection accepted.'); }
        catch (EmailPreparationException $error) { self::assertSame(409, $error->httpStatus); self::assertSame($newDefault, $this->profiles->defaultSelection()); }
    }

    public function testArchiveRequiresChangingTheDefaultFirstAndDoesNotDeleteHistory(): void
    {
        $profile = $this->create();
        $this->profiles->setDefault($profile['id'], $profile['revision'], $this->profiles->defaultSelection()['revision']);
        try { $this->profiles->archive($profile['id'], $profile['revision']); self::fail('Selected default was silently archived.'); }
        catch (EmailPreparationException) { self::assertFalse($this->profiles->get($profile['id'])['archived']); }
        $this->profiles->setDefault('builtin', 1, $this->profiles->defaultSelection()['revision']);
        $history = $this->rows()['email_writing_profile_revision'];
        $this->profiles->archive($profile['id'], $profile['revision']);
        self::assertTrue($this->profiles->get($profile['id'], true)['archived']);
        self::assertNotContains($profile['id'], array_column($this->profiles->all(false), 'id'));
        self::assertContains($profile['id'], array_column($this->profiles->all(true), 'id'));
        $archivedHistory = $this->rows()['email_writing_profile_revision'];
        self::assertCount(count($history) + 1, $archivedHistory);
        self::assertSame($history, array_slice($archivedHistory, 0, count($history)));
        self::assertTrue($this->profiles->history($profile['id'])[0]['archived']);
        try { $this->profiles->get($profile['id']); self::fail('Archived profile remained selectable.'); }
        catch (EmailPreparationException) {}
        try { $this->profiles->setDefault($profile['id'], $profile['revision'], $this->profiles->defaultSelection()['revision']); self::fail('Archived profile selected as default.'); }
        catch (EmailPreparationException) { self::assertSame('builtin', $this->profiles->defaultSelection()['id']); }
    }

    public function testBuiltinCannotBeEditedOrArchived(): void
    {
        $this->migrate(); $before = $this->rows();
        foreach ([fn () => $this->profiles->save($this->input(['action' => 'update', 'profileId' => 'builtin', 'revision' => 1])), fn () => $this->profiles->archive('builtin', 1)] as $action) {
            try { $action(); self::fail('Built-in profile changed.'); }
            catch (EmailPreparationException) { self::assertSame($before, $this->rows()); }
        }
    }

    public function testInvalidProfileFieldsAndOversizedExamplesNeverPartiallyWrite(): void
    {
        $this->migrate(); $before = $this->rows();
        $invalid = [
            ['name' => ''], ['name' => str_repeat('n', 81)], ['name' => []], ['instructions' => str_repeat('x', 6001)],
            ['instructions' => "bad\0instruction"], ['instructions' => "\xff"],
            ['example_names' => ['one', 'two', 'three', 'four', 'five'], 'example_texts' => ['a', 'b', 'c', 'd', 'e']],
            ['example_names' => [str_repeat('n', 81)], 'example_texts' => ['text']],
            ['example_names' => ['one'], 'example_texts' => [str_repeat('x', 10001)]],
            ['example_names' => ['one'], 'example_texts' => [[]]], ['example_names' => 'not-array'],
            ['instructions' => str_repeat('😀', 6000), 'example_names' => ['one', 'two', 'three'], 'example_texts' => array_fill(0, 3, str_repeat('😀', 10000))],
        ];
        foreach ($invalid as $change) {
            try { $this->profiles->save($this->input($change)); self::fail('Invalid profile accepted.'); }
            catch (EmailPreparationException) { self::assertSame($before, $this->rows()); }
        }
    }

    public function testProfileFormsProtectWritesRetainInvalidInputAndSupportRevisionAwareLifecycle(): void
    {
        $this->migrate();
        $client = $this->createMock(EmailDraftClientInterface::class);
        $client->method('configured')->willReturn(false);
        $client->method('model')->willReturn('gpt-6.2-sol');
        $client->method('reasoning')->willReturn('medium');
        $client->expects(self::never())->method('generate');
        self::getContainer()->set(EmailDraftClientInterface::class, $client);
        $before = $this->rows();
        $page = $this->request('/settings/ai?new=1');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $blocks = '//*[@aria-labelledby="ai-blocks-title"]';
        $fields = $blocks.'//*[starts-with(@name, "blocks[")]';
        $xpath = $this->xpath($page);
        self::assertSame(0, $xpath->query($blocks.'//*[@id="ai-blocks-error"]')->length);
        self::assertSame(0, $xpath->query($fields.'[@aria-invalid or not(@aria-describedby="ai-blocks-help")]')->length);
        self::assertSame($before, $this->rows());
        $form = $this->form($page, 'create');
        $typed = $this->input(['name' => '<script>Profile</script>', 'instructions' => "PRIVATE_RETAINED_INSTRUCTIONS\nSecond line.", 'example_texts' => ["PRIVATE_RETAINED_EXAMPLE\nAnother line."]]);
        $rejected = $this->request('/settings/ai', 'POST', array_replace($form, $typed, ['_token' => 'wrong']));
        self::assertSame(403, $rejected->getStatusCode());
        self::assertStringContainsString('&lt;script&gt;Profile&lt;/script&gt;', $rejected->getContent());
        self::assertStringNotContainsString('<script>Profile</script>', $rejected->getContent());
        self::assertSame($typed['instructions'], $this->xpath($rejected)->evaluate('string(//textarea[@name="instructions"])'));
        self::assertSame($typed['example_texts'][0], $this->xpath($rejected)->evaluate('string(//textarea[@name="example_texts[]"][1])'));
        $invalid = $this->request('/settings/ai', 'POST', array_replace($form, $typed, ['name' => '']));
        self::assertSame(422, $invalid->getStatusCode());
        self::assertSame('true', $this->xpath($invalid)->evaluate('string(//input[@name="name"]/@aria-invalid)'));
        self::assertSame($typed['instructions'], $this->xpath($invalid)->evaluate('string(//textarea[@name="instructions"])'));
        $invalidBlock = $this->request('/settings/ai', 'POST', array_replace($form, $typed, [
            'blocks' => [['name' => '0', 'position' => 'opening', 'text' => '']],
        ]));
        self::assertSame(422, $invalidBlock->getStatusCode());
        $xpath = $this->xpath($invalidBlock);
        self::assertSame(1, $xpath->query('//*[@role="alert"]')->length);
        self::assertSame(1, $xpath->query($blocks.'//*[@id="ai-blocks-error" and @data-tone="error"]')->length);
        $openFields = $blocks.'//details[@data-writing-block and @open]//*[starts-with(@name, "blocks[")]';
        self::assertSame(3, $xpath->query($openFields.'[@aria-invalid="true" and @aria-describedby="ai-blocks-help ai-blocks-error"]')->length);
        self::assertSame($before, $this->rows());
        $saved = $this->request('/settings/ai', 'POST', array_replace($form, $typed));
        self::assertSame(303, $saved->getStatusCode());
        parse_str(parse_url($saved->headers->get('Location'), PHP_URL_QUERY), $query);
        $id = $query['profile'];
        self::assertSame($typed['name'], $this->profiles->get($id)['name']);
        $edit = $this->form($this->request('/settings/ai?profile='.$id), 'update');
        $updated = $this->request('/settings/ai', 'POST', array_replace($edit, $typed, ['action' => 'update', 'instructions' => 'New revision.']));
        self::assertSame(303, $updated->getStatusCode());
        self::assertSame(2, $this->profiles->get($id)['revision']);
        $stale = $this->request('/settings/ai', 'POST', array_replace($edit, $typed, ['action' => 'update', 'instructions' => 'UNSAVED_STALE_FORM_INPUT']));
        self::assertSame(409, $stale->getStatusCode());
        self::assertSame('UNSAVED_STALE_FORM_INPUT', $this->xpath($stale)->evaluate('string(//textarea[@name="instructions"])'));
        self::assertSame('New revision.', $this->profiles->get($id)['instructions']);
        $default = $this->form($this->request('/settings/ai?profile='.$id), 'default');
        self::assertSame(303, $this->request('/settings/ai', 'POST', $default)->getStatusCode());
        self::assertSame($id, $this->profiles->defaultSelection()['id']);
        $staleDefault = $this->request('/settings/ai', 'POST', $default);
        self::assertSame(409, $staleDefault->getStatusCode());
        self::assertSame($typed['name'], $this->xpath($staleDefault)->evaluate('string(//input[@name="name"]/@value)'));
        self::assertSame('New revision.', $this->xpath($staleDefault)->evaluate('string(//textarea[@name="instructions"])'));
        self::assertSame($typed['example_texts'][0], $this->xpath($staleDefault)->evaluate('string(//textarea[@name="example_texts[]"][1])'));
        $archive = $this->form($this->request('/settings/ai?profile='.$id), 'archive') + ['confirmArchive' => '1'];
        $blockedArchive = $this->request('/settings/ai', 'POST', $archive);
        self::assertSame(422, $blockedArchive->getStatusCode());
        self::assertSame($typed['name'], $this->xpath($blockedArchive)->evaluate('string(//input[@name="name"]/@value)'));
        self::assertSame('New revision.', $this->xpath($blockedArchive)->evaluate('string(//textarea[@name="instructions"])'));
        self::assertSame($typed['example_texts'][0], $this->xpath($blockedArchive)->evaluate('string(//textarea[@name="example_texts[]"][1])'));
        self::assertSame(303, $this->request('/settings/ai', 'POST', $this->form($this->request('/settings/ai?profile=builtin'), 'default'))->getStatusCode());
        self::assertSame(303, $this->request('/settings/ai', 'POST', $archive)->getStatusCode());
        self::assertTrue($this->profiles->get($id, true)['archived']);
        self::assertSame(3, count($this->profiles->history($id)));
        $afterArchive = $this->request('/settings/ai', 'POST', array_replace($edit, $typed, ['action' => 'update',
            'instructions' => 'UNSAVED_AFTER_ANOTHER_TAB_ARCHIVED', 'example_texts' => ['UNSAVED_ARCHIVED_EXAMPLE']]));
        self::assertSame(409, $afterArchive->getStatusCode());
        self::assertSame($typed['name'], $this->xpath($afterArchive)->evaluate('string(//input[@name="name"]/@value)'));
        self::assertSame('UNSAVED_AFTER_ANOTHER_TAB_ARCHIVED', $this->xpath($afterArchive)->evaluate('string(//textarea[@name="instructions"])'));
        self::assertSame('UNSAVED_ARCHIVED_EXAMPLE', $this->xpath($afterArchive)->evaluate('string(//textarea[@name="example_texts[]"][1])'));
        self::assertSame('New revision.', $this->profiles->get($id, true)['instructions']);
    }

    public function testArchivingAProfileRequiresConfirmation(): void
    {
        $profile = $this->create();
        $archive = $this->form($this->request('/settings/ai?profile='.$profile['id']), 'archive');
        $before = $this->rows();

        $response = $this->request('/settings/ai', 'POST', $archive);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Bestätige das Archivieren des Schreibprofils.', $response->getContent());
        self::assertSame($before, $this->rows());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testUpgradeSharesProfilesAndPreservesAnExistingInstallationDefault(bool $builtin): void
    {
        $this->migrate('Version20261124110000');
        $db = $this->entityManager->getConnection();
        $firstToken = str_repeat('a', 64);
        $firstOwner = hash('sha256', 'lbb-writing/1/'.$firstToken);
        $first = $this->legacyProfile($firstOwner, 'First legacy profile', ['Old text', 'Latest example']);
        $secondToken = str_repeat('b', 64);
        $secondOwner = hash('sha256', 'lbb-writing/1/'.$secondToken);
        $second = $this->legacyProfile($secondOwner, 'Second legacy profile', ['Second example']);
        $archived = $this->legacyProfile($secondOwner, 'Archived legacy profile', ['Archived example'], true);
        $local = $this->legacyProfile('installation', 'Installation profile', ['Local example']);
        $default = $builtin ? 'builtin' : $local['id'];
        $db->update('email_writing_workspace', ['default_profile_id' => $default, 'default_revision' => 3], ['owner_key' => 'installation']);
        $db->insert('email_writing_workspace', ['owner_key' => $firstOwner, 'default_profile_id' => $first['id'], 'default_revision' => 7]);
        $db->insert('email_writing_workspace', ['owner_key' => $secondOwner, 'default_profile_id' => $second['id'], 'default_revision' => 4]);
        $revisions = $this->rows()['email_writing_profile_revision'];

        $this->runMigration('Version20261125120808');
        self::assertSame(['id' => $default, 'revision' => 3], $this->profiles->defaultSelection());
        self::assertSame($revisions, $this->rows()['email_writing_profile_revision']);
        self::assertSame('Old text', $this->profiles->history($first['id'])[1]['examples'][0]['text']);
        self::assertTrue($this->profiles->get($archived['id'], true)['archived']);
        self::assertSame('Latest example', $this->profiles->workerStyleMaterial($first)['examples'][0]['text']);
        self::assertSame($first, $this->profiles->selectWorkerStyle($first['id']));
        self::assertNull($this->profiles->workerStyleMaterial(array_replace($first, ['owner' => $secondOwner])));

        $fresh = $this->request('/settings/ai?profile='.$first['id']);
        self::assertSame(200, $fresh->getStatusCode());
        self::assertStringContainsString('Latest example', $fresh->getContent());

        $before = $this->rows();
        $this->request('https://localhost/settings/ai', cookies: ['__Host-lbb_writing_workspace' => $firstToken]);
        $this->request('/settings/ai', cookies: ['lbb_writing_workspace' => $secondToken]);
        self::assertSame(['id' => $default, 'revision' => 3], $this->profiles->defaultSelection());
        self::assertSame($before, $this->rows());

        $this->profiles->save($this->input(['action' => 'update', 'profileId' => $first['id'], 'revision' => 2]));
        self::assertNull($this->profiles->workerStyleMaterial($first));
        $current = $this->profiles->selectWorkerStyle($first['id']);
        $this->profiles->archive($first['id'], 3);
        self::assertNull($this->profiles->workerStyleMaterial($current));
    }

    #[TestWith(['/settings/ai'])]
    #[TestWith(['/findings/{id}/prepare-email'])]
    public function testOnlyAnExplicitPostWithTheMatchingLegacyCookieFillsAnUnsetDefault(string $path): void
    {
        $this->migrate('Version20261124110000');
        $db = $this->entityManager->getConnection();
        $firstToken = str_repeat('a', 64);
        $secondToken = str_repeat('b', 64);
        $profiles = [];
        foreach ([$firstToken, $secondToken] as $token) {
            $owner = hash('sha256', 'lbb-writing/1/'.$token);
            $profile = $this->legacyProfile($owner, 'Legacy '.$token[0], ['Legacy example']);
            $db->insert('email_writing_workspace', ['owner_key' => $owner, 'default_profile_id' => $profile['id'], 'default_revision' => 7]);
            $profiles[$token] = $profile['id'];
        }
        $this->runMigration('Version20261125120808');
        $finding = self::getContainer()->get(FindingService::class)->createFinding('https://writing-profile.invalid/fixture');
        $path = str_replace('{id}', $finding->getId(), $path);

        $before = $this->rows();
        self::assertSame(200, $this->request('/findings', cookies: ['lbb_writing_workspace' => $secondToken])->getStatusCode());
        $this->request('/settings/ai', 'POST', cookies: ['lbb_writing_workspace' => $secondToken]);
        $this->request('https://localhost'.$path, cookies: ['lbb_writing_workspace' => $secondToken]);
        $this->request('/settings/ai', cookies: ['lbb_writing_workspace' => str_repeat('c', 64)]);
        self::assertSame($before, $this->rows());

        $cookies = ['__Host-lbb_writing_workspace' => $firstToken];
        $page = $this->request('https://localhost'.$path, cookies: $cookies);
        self::assertSame(200, $page->getStatusCode());
        self::assertSame($before, $this->rows(), 'The GET only offers the explicit adoption action.');
        $form = $this->form($page, 'adopt_legacy_default');
        self::assertSame(303, $this->request('https://localhost/settings/ai', 'POST', $form,
            cookies: ['__Host-lbb_writing_workspace' => str_repeat('c', 64)])->getStatusCode());
        self::assertSame($before, $this->rows());
        $adopted = $this->request('https://localhost/settings/ai', 'POST', $form, cookies: $cookies);
        self::assertSame(303, $adopted->getStatusCode());
        self::assertSame([], array_filter($adopted->headers->getCookies(), static fn ($cookie) => str_contains($cookie->getName(), 'lbb_writing_workspace')));
        self::assertSame(['id' => $profiles[$firstToken], 'revision' => 8], $this->profiles->defaultSelection());
        $before = $this->rows();
        $this->session = new Session(new MockArraySessionStorage());
        $this->request('/settings/ai', cookies: ['lbb_writing_workspace' => $secondToken]);
        self::assertStringContainsString('Legacy a', $this->request('/settings/ai')->getContent());
        self::assertSame($before, $this->rows());
    }

    public function testNewInstallationDefaultWinsOverALaterLegacyAdoption(): void
    {
        $this->migrate('Version20261124110000');
        $token = str_repeat('d', 64);
        $owner = hash('sha256', 'lbb-writing/1/'.$token);
        $legacy = $this->legacyProfile($owner, 'Legacy profile', ['Legacy example']);
        $this->entityManager->getConnection()->insert('email_writing_workspace', [
            'owner_key' => $owner, 'default_profile_id' => $legacy['id'], 'default_revision' => 3,
        ]);
        $this->runMigration('Version20261125120808');

        $current = $this->create(['name' => 'New installation profile']);
        $form = $this->form($this->request('/settings/ai?profile='.$current['id']), 'default');
        self::assertSame(303, $this->request('/settings/ai', 'POST', $form)->getStatusCode());
        self::assertSame(303, $this->request('/settings/ai', 'POST', [
            '_token' => $form['_token'], 'action' => 'adopt_legacy_default',
        ], cookies: ['lbb_writing_workspace' => $token])->getStatusCode());
        self::assertSame($current['id'], $this->profiles->defaultSelection()['id']);
    }

    public function testAbortedDowngradeAndBackupRestoreKeepDeadlinesAndLegacyProfileBindings(): void
    {
        $path = APP_TEST_ROOT.'/migration-fixture.sqlite';
        $db = DriverManager::getConnection(['driver'=>'pdo_sqlite', 'path'=>$path]);
        $db->executeStatement('PRAGMA foreign_keys = ON');

        $baseline = '20261124110000';
        $profilesMigration = '20261125120808';
        $deadlineMigration = '20261125232005';
        $this->migrateTo($db, $baseline);
        $profile = $this->legacyProfile('installation', 'Legacy fixture', ['Old text', 'Frozen example'], db: $db);
        $db->update('email_writing_workspace', ['default_profile_id'=>$profile['id'], 'default_revision'=>5], ['owner_key'=>'installation']);
        $db->insert('email_writing_import', ['source_hash'=>'fixture', 'profile_id'=>$profile['id'], 'claim_hash'=>'legacy-claim']);
        $date = ['created_at'=>'2026-11-25 12:00:00', 'updated_at'=>'2026-11-25 12:00:00'];
        $db->insert('domain', ['id'=>'synthetic-domain', 'hostname'=>'fixture.invalid', 'authorized'=>0] + $date);
        $deadlines = [
            'active'=>(new \DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s'),
            'expired'=>(new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s'),
        ];
        foreach (array_keys($deadlines) as $id) {
            $db->insert('finding', ['id'=>$id, 'domain_id'=>'synthetic-domain', 'title'=>'Fixture', 'type'=>'unclassified',
                'severity'=>'low', 'status'=>'verified', 'url'=>'https://fixture.invalid/'.$id, 'method'=>'GET'] + $date);
        }
        $db->insert('ai_text_round', ['id'=>'round', 'finding_id'=>'active', 'basis'=>'{}', 'basis_hash'=>hash('sha256', '{}'), 'state'=>'open', 'created_at'=>1]);
        $db->insert('ai_text_job', ['id'=>'job', 'round_id'=>'round', 'kind'=>'writer', 'identity'=>'fixture',
            'config'=>json_encode(['writingStyle'=>$profile], JSON_THROW_ON_ERROR), 'state'=>'queued', 'created_at'=>1]);
        $restoredLegacy = $this->restoreMigrationSnapshot($path, 'legacy');
        self::assertSame($profile['owner'], $restoredLegacy->fetchOne('SELECT owner_key FROM email_writing_profile'));
        self::assertSame([$profile['id']=>5], $restoredLegacy->fetchAllKeyValue('SELECT default_profile_id, default_revision FROM email_writing_workspace'));
        self::assertSame(0, $restoredLegacy->fetchOne('SELECT claimed FROM email_writing_import'));
        self::assertSame($profile, json_decode($restoredLegacy->fetchOne('SELECT config FROM ai_text_job'), true)['writingStyle']);
        $restoredLegacy->close();

        $this->migrateTo($db, $profilesMigration);
        $this->assertDowngradeBlocked($db, $baseline, 'Installation-wide writing profile');
        $this->migrateTo($db, $deadlineMigration);
        foreach ($deadlines as $id => $deadline) {
            $db->update('finding', ['status'=>'fixed', 'fixed_review_due_at'=>$deadline], ['id'=>$id]);
        }
        $this->assertDowngradeBlocked($db, $baseline, 'Retest review deadlines');

        $this->migrateTo($db, '20261126030000');
        $db->insert('disclosure_operator', ['id'=>'identity', 'identity_key'=>'fixture', 'revision'=>1]);
        $this->assertDowngradeBlocked($db, $deadlineMigration, 'Retain operator evidence');
        $db->delete('disclosure_operator', ['id'=>'identity']);
        $db->insert('legacy_import_entry', ['id'=>'entry', 'source_kind'=>'fixture', 'source_key'=>'one', 'content_hash'=>'fixture',
            'mapping_state'=>'mapped', 'details_json'=>'{}']);
        $this->assertDowngradeBlocked($db, $baseline, 'Retain imported disclosure evidence');
        self::assertSame('entry', $db->fetchOne('SELECT id FROM legacy_import_entry'));
        $db->delete('legacy_import_entry', ['id'=>'entry']);
        $this->assertDowngradeBlocked($db, $baseline, 'Pipeline profile revisions');

        $this->migrateTo($db, '20261126160000');
        $restored = $this->restoreMigrationSnapshot($path, 'upgraded');
        foreach ([$db, $restored] as $copy) {
            self::assertSame($deadlines, $copy->fetchAllKeyValue("SELECT id, fixed_review_due_at FROM finding WHERE status='fixed' ORDER BY id"));
            self::assertSame(2, (int) $copy->fetchOne('SELECT COUNT(*) FROM finding WHERE fixed_review_observation_id IS NULL'));
            self::assertSame(0, (int) $copy->fetchOne('SELECT COUNT(*) FROM finding_analysis'));
            $profiles = new EmailWritingProfileService($copy);
            self::assertSame(['id'=>$profile['id'], 'revision'=>5], $profiles->defaultSelection());
            self::assertSame(['profile_id'=>$profile['id'], 'claimed'=>1], $copy->fetchAssociative('SELECT profile_id, claimed FROM email_writing_import'));
            $style = json_decode($copy->fetchOne('SELECT config FROM ai_text_job'), true)['writingStyle'];
            self::assertSame($profile, $style);
            self::assertSame('Frozen example', $profiles->workerStyleMaterial($style)['examples'][0]['text']);
            self::assertSame([], $copy->fetchAllAssociative('PRAGMA foreign_key_check'));
            $copy->close();
        }
    }

    private function migrateTo(Connection $db, string $version): void
    {
        $config = self::getContainer()->get('doctrine.migrations.configuration');
        $factory = DependencyFactory::fromConnection(new ExistingConfiguration($config), new ExistingConnection($db));
        $factory->getMetadataStorage()->ensureInitialized();
        $plan = $factory->getMigrationPlanCalculator()->getPlanUntilVersion(new Version('DoctrineMigrations\\Version'.$version));
        $options = (new MigratorConfiguration())->setAllOrNothing($config->isAllOrNothing());
        $factory->getMigrator()->migrate($plan, $options);
    }

    private function assertDowngradeBlocked(Connection $db, string $target, string $message): void
    {
        $schema = $db->fetchAllAssociative('SELECT type, name, sql FROM sqlite_master ORDER BY type, name');
        $versions = $db->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version');
        try {
            $this->migrateTo($db, $target);
            self::fail('Downgrade should require a backup restore.');
        } catch (AbortMigration|IrreversibleMigration $error) {
            self::assertStringContainsString($message, $error->getMessage());
        }
        self::assertSame($schema, $db->fetchAllAssociative('SELECT type, name, sql FROM sqlite_master ORDER BY type, name'));
        self::assertSame($versions, $db->fetchFirstColumn('SELECT version FROM doctrine_migration_versions ORDER BY version'));
    }

    private function restoreMigrationSnapshot(string $path, string $label): Connection
    {
        $snapshot = APP_TEST_ROOT.'/snapshot-'.$label;
        $restored = APP_TEST_ROOT.'/restored-'.$label;
        $script = <<<'PYTHON'
import json, runpy, sys
from pathlib import Path

tool = runpy.run_path(sys.argv[1])
source, snapshot, restored = map(Path, sys.argv[2:])
snapshot.mkdir(mode=0o700)
(snapshot / 'artifacts').mkdir(mode=0o700)
database = snapshot / 'database.sqlite'
tool['online_backup'](source, database)
(snapshot / 'manifest.json').write_text(json.dumps({
    'database_sha256': tool['digest'](database),
    'database': tool['database_summary'](source),
    'artifacts': {},
}))
tool['restore'](snapshot, restored)
PYTHON;
        (new Process(['python3', '-B', '-c', $script, dirname(__DIR__).'/bin/backup-local.py', $path, $snapshot, $restored]))->mustRun();
        return DriverManager::getConnection(['driver'=>'pdo_sqlite', 'path'=>$restored.'/database.sqlite']);
    }

    public function testUploadedOrPastedJsonIsPreviewedAndConfirmedWithoutDuplicatingTheCliImport(): void
    {
        $this->migrate();
        $this->locale = 'en';
        $before = $this->rows();
        $json = json_encode(['name' => 'Imported style', 'instructions' => 'Use plain language.', 'examples' => [
            ['name' => 'Example label', 'text' => "Synthetic example.\r\n<script>escape me</script>"],
        ]], JSON_THROW_ON_ERROR);
        $form = $this->form($this->request('/settings/ai'), 'import_preview');
        $path = APP_TEST_ROOT.'/writing-profile.json';
        file_put_contents($path, $json);
        $file = new UploadedFile($path, 'writing-profile.json', test: true);
        $upload = $this->request('/settings/ai', 'POST', $form, ['import_file' => $file]);
        self::assertSame(200, $upload->getStatusCode());
        self::assertStringContainsString('Import preview', $upload->getContent());
        self::assertStringContainsString('Synthetic example.', $upload->getContent());
        self::assertStringNotContainsString('<script>escape me</script>', $upload->getContent());
        self::assertSame($before, $this->rows());

        $pasted = $this->request('/settings/ai', 'POST', $form + ['import_json' => $json]);
        self::assertSame(200, $pasted->getStatusCode());
        $confirm = $this->form($upload, 'import_confirm');
        self::assertSame(hash('sha256', $json), $confirm['preview_hash']);
        self::assertSame($confirm['preview_hash'], $this->form($pasted, 'import_confirm')['preview_hash']);
        self::assertArrayNotHasKey('import_bundle', $confirm);
        self::assertSame(409, $this->request('/settings/ai', 'POST', array_replace($confirm, ['preview_hash' => hash('sha256', '{}')]))->getStatusCode());
        self::assertSame(403, $this->request('/settings/ai', 'POST', array_replace($confirm, ['_token' => 'wrong']))->getStatusCode());
        self::assertSame($before, $this->rows());

        $saved = $this->request('/settings/ai', 'POST', $confirm);
        self::assertSame(303, $saved->getStatusCode());
        parse_str(parse_url($saved->headers->get('Location'), PHP_URL_QUERY), $location);
        $profile = $this->profiles->get($location['profile']);
        self::assertSame("Synthetic example.\r\n<script>escape me</script>", $profile['examples'][0]['text']);
        self::assertSame('imported', $location['message']);
        $replayed = $this->request('/settings/ai', 'POST', $confirm);
        self::assertSame(409, $replayed->getStatusCode());
        $tester = $this->command();
        $tester->setInputs([$json]);
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString($profile['id'], $tester->getDisplay());
        self::assertStringNotContainsString($profile['examples'][0]['text'], $tester->getDisplay());
        self::assertCount(1, $this->rows()['email_writing_profile']);
    }

    public function testImportPreviewLinksToTheEditedOrArchivedProfile(): void
    {
        $this->migrate();
        $json = '{"name":"Originaldatei","instructions":"Dateianweisung","examples":[{"name":"Dateibeispiel","text":"Dateitext"}]}';
        $previewForm = $this->form($this->request('/settings/ai'), 'import_preview') + ['import_json' => $json];
        $preview = $this->request('/settings/ai', 'POST', $previewForm);
        $created = $this->request('/settings/ai', 'POST', $this->form($preview, 'import_confirm'));
        self::assertSame(303, $created->getStatusCode());
        parse_str(parse_url($created->headers->get('Location'), PHP_URL_QUERY), $location);
        $id = $location['profile'];
        $this->profiles->save($this->input(['action' => 'update', 'profileId' => $id, 'revision' => 1,
            'name' => 'Gespeicherter Name', 'instructions' => 'Gespeicherte Anweisung', 'example_texts' => ['Gespeicherter Beispieltext']]));

        foreach ([2 => 'Aktiv', 3 => 'Archiviert'] as $revision => $status) {
            if ($revision === 3) $this->profiles->archive($id, 2);
            $before = $this->rows();
            $preview = $this->request('/settings/ai', 'POST', $previewForm);
            self::assertSame(200, $preview->getStatusCode());
            $section = $this->xpath($preview)->evaluate('string(//section[@aria-labelledby="ai-import-title"])');
            foreach (['Vorhandenes Schreibprofil erkannt.', 'Version '.$revision.' · '.$status, 'Gespeicherter Name', 'Schreibprofil öffnen'] as $text) {
                self::assertStringContainsString($text, $section);
            }
            self::assertStringNotContainsString('Gespeicherte Anweisung', $preview->getContent());
            self::assertStringNotContainsString('Gespeicherter Beispieltext', $preview->getContent());
            self::assertStringNotContainsString('Originaldatei', $section);
            self::assertStringNotContainsString('Dateitext', $section);
            self::assertSame($before, $this->rows());
            self::assertSame('/settings/ai?profile='.$id, $this->reusedProfileLink($preview));
            self::assertSame(200, $this->request($this->reusedProfileLink($preview))->getStatusCode());
            self::assertSame($before, $this->rows());
        }
    }

    public function testImportValidationUsesTheSameLimitsForPreviewAndConsole(): void
    {
        $this->migrate();
        $before = $this->rows();
        $form = $this->form($this->request('/settings/ai'), 'import_preview');
        $tester = $this->command();
        $cases = [
            ['{"name":', 422, 'Erwartet wird ein JSON-Schreibprofil'],
            ['{"name":"Wrong examples type","examples":{}}', 422, 'Erwartet wird ein JSON-Schreibprofil'],
            ['{"name":1e400,"examples":[]}', 422, 'Prüfe Feldlängen und Textformat'],
            [json_encode(['name' => 'Too many', 'examples' => array_fill(0, 5, ['name' => 'Test', 'text' => 'Test'])], JSON_THROW_ON_ERROR), 422, 'höchstens 4 Beispiele'],
            [json_encode(['name' => 'Invalid', 'examples' => [['name' => 'Missing text', 'text' => '']]], JSON_THROW_ON_ERROR), 422, 'jeweils mit Name und Mailtext'],
            [str_repeat(' ', EmailWritingProfileImport::MAX_BYTES + 1), 413, 'höchstens 192 KiB'],
        ];
        foreach ($cases as [$json, $status, $message]) {
            $response = $this->request('/settings/ai', 'POST', $form + ['import_json' => $json]);
            self::assertSame($status, $response->getStatusCode());
            self::assertStringContainsString($message, $response->getContent());
            self::assertSame(0, $this->xpath($response)->query('//input[@value="import_confirm"]')->length);
            $tester->setInputs([$json]);
            self::assertSame(1, $tester->execute([]));
        }
        $this->session = new Session(new MockArraySessionStorage());
        $form = $this->form($this->request('/settings/ai'), 'import_preview');
        $json = '{"name":"Unpreviewed","examples":[]}';
        $direct = $this->request('/settings/ai', 'POST', array_replace($form, ['action' => 'import_confirm', 'preview_hash' => hash('sha256', $json)]));
        self::assertSame(409, $direct->getStatusCode());
        self::assertSame($before, $this->rows());
    }

    public function testInstallationLimitsAreValidatedAndUsedForProfilesAndImports(): void
    {
        $this->migrate();
        $form = $this->form($this->request('/settings/ai'), 'writing_limits');
        $limits = ['writing.instruction_length' => '16000', 'writing.example_count' => '12', 'writing.example_length' => '16000'];
        $settings = self::getContainer()->get(SettingsService::class);
        $defaults = array_column(SettingsService::writingLimits($settings), 'value');
        self::assertSame([4000, 4, 10000], $defaults);
        foreach (['0', '13', '4.5', '1e1', ['4']] as $bad) {
            $response = $this->request('/settings/ai', 'POST', $form + ['limits' => array_replace($limits, ['writing.example_count'=>$bad])]);
            self::assertSame(422, $response->getStatusCode());
            self::assertSame($defaults, array_column(SettingsService::writingLimits($settings), 'value'));
        }
        self::assertSame(303, $this->request('/settings/ai', 'POST', $form + ['limits' => $limits])->getStatusCode());
        $examples = array_fill(0, 12, ['name'=>'An example', 'text'=>'This sample uses a friendly professional tone.']);
        $examples[0]['text'] = str_repeat('x', 16000);
        $payload = ['name'=>'Maximum limits', 'instructions'=>str_repeat('é', 16000), 'examples'=>$examples];
        // Use the installation service for the same constraints as the browser.
        $command = new CommandTester(new ImportEmailWritingProfileCommand(self::getContainer()->get(EmailWritingProfileImport::class),
            self::getContainer()->get(EmailWritingProfileService::class)));
        $command->setInputs([json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        self::assertSame(0, $command->execute([]));
        $profile = self::getContainer()->get(EmailWritingProfileService::class)->all()[1];
        self::assertSame($payload['instructions'], $profile['instructions']);
        self::assertSame($examples, $profile['examples']);

        $smaller = ['writing.instruction_length'=>'512', 'writing.example_count'=>'2', 'writing.example_length'=>'80'];
        self::assertSame(303, $this->request('/settings/ai', 'POST', $form + ['limits'=>$smaller])->getStatusCode());
        $edit = $this->form($this->request('/settings/ai?profile='.$profile['id']), 'update');
        $input = array_replace($edit, ['name'=>'Changed mode', 'instructions'=>$profile['instructions'], 'mode'=>'structure',
            'example_names'=>array_column($examples, 'name'), 'example_texts'=>array_column($examples, 'text')]);
        self::assertSame(303, $this->request('/settings/ai', 'POST', $input)->getStatusCode());
        self::assertSame($examples, $this->profiles->get($profile['id'])['examples']);
        $input['instructions'] .= '!';
        $input['revision'] = '2';
        self::assertSame(422, $this->request('/settings/ai', 'POST', $input)->getStatusCode());
    }

    public function testExtendedListImportPreviewsExportsAndKeepsLegacySourcesDeduplicated(): void
    {
        $this->migrate();
        $legacy = ['name' => 'Legacy fixture', 'instructions' => 'Use a courteous tone.',
            'examples' => [['name' => 'Example', 'text' => 'This is only a fictional example.']]];
        $extended = ['name' => 'Structure fixture', 'instructions' => 'Use a direct opening.', 'examples' => [],
            'modus' => 'structure', 'compactContext' => true,
            'bausteine' => ['intro'=>"  Contact {betreiber} about {domain}.\r\n", 'signature'=>'https://example.org · editor@example.org']];
        $command = $this->command();
        $command->setInputs([json_encode($legacy, JSON_THROW_ON_ERROR)]);
        self::assertSame(0, $command->execute([]));
        $legacyId = $this->rows()['email_writing_import'][0]['profile_id'];
        $form = $this->form($this->request('/settings/ai'), 'import_preview');
        $bundle = ['import_json'=>json_encode([$legacy, $extended], JSON_THROW_ON_ERROR)];
        $preview = $this->request('/settings/ai', 'POST', $form + $bundle);
        self::assertSame(200, $preview->getStatusCode());
        self::assertStringContainsString('Legacy fixture', $preview->getContent());
        self::assertStringContainsString('Nur Aufbau-Prompt', $preview->getContent());
        self::assertStringContainsString($extended['bausteine']['signature'], $preview->getContent());
        self::assertCount(1, $this->rows()['email_writing_profile']);
        $confirm = $this->form($preview, 'import_confirm');
        $response = $this->request('/settings/ai', 'POST', $confirm);
        self::assertSame('/settings/ai?profile='.$legacyId.'&message=imported', $response->headers->get('Location'));
        self::assertCount(2, $this->rows()['email_writing_profile']);
        $profile = $this->profiles->all()[2];
        self::assertSame('structure', $profile['mode']);
        self::assertTrue($profile['compactContext']);
        self::assertSame($extended['bausteine'], array_column($profile['blocks'], 'text', 'name'));

        $profileUrl = '/settings/ai?profile='.$profile['id'];
        $page = $this->request($profileUrl);
        self::assertStringContainsString('Contact Beispielbetrieb about example.org.', $this->xpath($page)->evaluate('string(//pre[@data-writing-preview])'));
        self::assertStringContainsString('Geschätzte Eingabetokens', $page->getContent());
        $this->locale = 'en';
        self::assertStringContainsString('Structure prompt only', $this->request($profileUrl)->getContent());
        $export = $this->request('/settings/ai/export?profile='.$profile['id']);
        self::assertSame(200, $export->getStatusCode());
        self::assertStringContainsString('attachment', $export->headers->get('Content-Disposition'));
        $payload = json_decode($export->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($profile['blocks'], $payload['bausteine']);
        self::assertSame('structure', $payload['modus']);
        self::assertTrue($payload['compactContext']);
        $again = $this->request('/settings/ai', 'POST', $form + $bundle);
        self::assertSame('/settings/ai?profile='.$legacyId.'&message=import_reused', $this->request('/settings/ai', 'POST', $this->form($again, 'import_confirm'))->headers->get('Location'));
        self::assertSame('builtin', $this->profiles->defaultSelection()['id']);
    }

    public function testListImportRollsBackOnAnInvalidProfileAndGenericSeedCanBePreviewed(): void
    {
        $this->migrate();
        $before = $this->rows();
        $valid = ['name'=>'Synthetic profile', 'instructions'=>'Use clear paragraphs.', 'examples'=>[]];
        $invalid = ['name'=>'Invalid block', 'examples'=>[], 'bausteine'=>[['name'=>'intro', 'text'=>'Example text', 'position'=>'subject']]];
        $command = $this->command();
        $command->setInputs([json_encode([$valid, $invalid], JSON_THROW_ON_ERROR)]);
        self::assertSame(1, $command->execute([]));
        self::assertSame($before, $this->rows());
        $form = $this->form($this->request('/settings/ai'), 'import_seed');
        $seed = $this->request('/settings/ai', 'POST', $form);
        self::assertSame(200, $seed->getStatusCode());
        self::assertStringContainsString('Generisch neutral (DE/EN)', $seed->getContent());
        self::assertSame($before, $this->rows());
        self::assertSame(303, $this->request('/settings/ai', 'POST', $this->form($seed, 'import_confirm'))->getStatusCode());
        self::assertSame('builtin', $this->profiles->defaultSelection()['id']);
    }

    public function testRepeatedUiImportKeepsTheEditedAndArchivedProfileAndItsReceipt(): void
    {
        $this->migrate();
        $json = '{"name":"Import fixture","instructions":"Original instructions","examples":[]}';
        $reimport = function () use ($json): Response {
            $form = $this->form($this->request('/settings/ai'), 'import_preview');
            $preview = $this->request('/settings/ai', 'POST', $form + ['import_json'=>$json]);
            self::assertSame(200, $preview->getStatusCode());
            return $preview;
        };
        $first = $this->request('/settings/ai', 'POST', $this->form($reimport(), 'import_confirm'));
        self::assertSame(303, $first->getStatusCode());
        $id = $this->rows()['email_writing_import'][0]['profile_id'];
        $this->profiles->save($this->input(['action'=>'update', 'profileId'=>$id, 'revision'=>1, 'instructions'=>'Edited instructions']));
        $this->profiles->archive($id, 2);
        $before = $this->rows();
        self::assertSame('/settings/ai?profile='.$id, $this->reusedProfileLink($reimport()));
        self::assertSame($before, $this->rows());
        self::assertSame('Edited instructions', $this->profiles->get($id, true)['instructions']);
        self::assertTrue($this->profiles->get($id, true)['archived']);
    }

    #[TestWith([null], 'current seed')]
    #[TestWith(['generic-writing-profiles-5431398.json'], 'historical seed')]
    public function testRepeatedSeedPreviewShowsStatusWithoutLocalProfileText(?string $fixture): void
    {
        $this->migrate();
        $settings = $this->request('/settings/ai');
        $pasteForm = $this->form($settings, 'import_preview');
        $seedForm = $fixture === null ? $this->form($settings, 'import_seed')
            : $pasteForm + ['import_json' => file_get_contents(__DIR__.'/Fixtures/'.$fixture)];
        $seed = $this->request('/settings/ai', 'POST', $seedForm);
        self::assertSame(200, $seed->getStatusCode());
        $confirm = $this->form($seed, 'import_confirm');
        $created = $this->request('/settings/ai', 'POST', $confirm);
        self::assertSame(303, $created->getStatusCode());
        parse_str(parse_url($created->headers->get('Location'), PHP_URL_QUERY), $location);
        $id = $location['profile'];
        $instructions = 'SYNTHETIC_LOCAL_SEED_INSTRUCTIONS';
        $example = 'SYNTHETIC_LOCAL_SEED_EXAMPLE';
        $this->profiles->save($this->input(['action'=>'update', 'profileId'=>$id, 'revision'=>1,
            'name'=>'Generisch neutral (DE/EN)', 'instructions'=>$instructions, 'example_texts'=>[$example]]));
        $pasteForm += ['import_json'=>$fixture === null
            ? self::getContainer()->get(EmailWritingProfileImport::class)->genericProfile()
            : $seedForm['import_json']];
        $previewForms = $fixture === null ? [$seedForm, $pasteForm] : [$pasteForm];

        foreach ([2 => 'Aktiv', 3 => 'Archiviert'] as $revision => $status) {
            if ($revision === 3) $this->profiles->archive($id, 2);
            foreach ($previewForms as $previewForm) {
                $preview = $this->request('/settings/ai', 'POST', $previewForm);
                self::assertSame(200, $preview->getStatusCode());
                $html = $preview->getContent();
                self::assertStringContainsString('Version '.$revision.' · '.$status, $html);
                self::assertStringContainsString('Generisch neutral (DE/EN)', $html);
                self::assertStringNotContainsString($instructions, $html);
                self::assertStringNotContainsString($example, $html);
                self::assertSame('/settings/ai?profile='.$id, $this->reusedProfileLink($preview));
            }
        }
    }

    public function testPendingLegacyImportIsAvailableAndAnIdenticalCliImportReusesIt(): void
    {
        $this->migrate('Version20261124110000');
        $profile = $this->legacyProfile('installation', 'Pending profile', ['Pending example']);
        $db = $this->entityManager->getConnection();
        $input = ['action' => 'create', 'name' => 'Pending profile', 'instructions' => '',
            'example_names' => ['Example'], 'example_texts' => ['Pending example']];
        $db->insert('email_writing_import', ['source_hash' => hash('sha256', 'bundle/'.json_encode($input, JSON_THROW_ON_ERROR)),
            'profile_id' => $profile['id'], 'claim_hash' => hash('sha256', 'old claim')]);
        $this->runMigration('Version20261125120808');
        self::assertStringContainsString('Pending example', $this->request('/settings/ai?profile='.$profile['id'])->getContent());
        $tester = $this->command();
        $tester->setInputs(['{"name":"Pending profile","examples":[{"name":"Example","text":"Pending example"}]}']);
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString($profile['id'], $tester->getDisplay());
        self::assertCount(1, $this->rows()['email_writing_profile']);
    }

    private function command(): CommandTester
    {
        return new CommandTester(new ImportEmailWritingProfileCommand(new EmailWritingProfileImport(
            $this->entityManager->getConnection(), $this->profiles,
        ), $this->profiles));
    }

    private function legacyProfile(string $owner, string $name, array $texts, bool $archived = false, ?Connection $db = null): array
    {
        $db ??= $this->entityManager->getConnection();
        $id = Uuid::v7()->toRfc4122();
        $date = '2026-11-24T00:00:00+00:00';
        $db->insert('email_writing_profile', ['id' => $id, 'owner_key' => $owner, 'current_revision' => count($texts), 'archived' => (int)$archived, 'created_at' => $date]);
        foreach ($texts as $index => $text) {
            $revision = $index + 1;
            $json = json_encode(['name' => $name, 'instructions' => '', 'examples' => [['name' => 'Example', 'text' => $text]]], JSON_THROW_ON_ERROR);
            $hash = hash('sha256', $json);
            $db->insert('email_writing_profile_revision', ['profile_id' => $id, 'revision' => $revision, 'payload_json' => $json,
                'payload_sha256' => $hash, 'created_at' => $date, 'archived' => (int)$archived]);
        }

        return ['owner' => $owner, 'id' => $id, 'revision' => $revision, 'hash' => $hash];
    }

    private function request(string $path, string $method = 'GET', array $input = [], array $files = [], array $cookies = []): Response
    {
        $request = Request::create($path, $method, $input, $cookies + ['lbb_locale' => $this->locale], $files); $request->setSession($this->session);
        $response = self::$kernel->handle($request); self::$kernel->terminate($request, $response);
        return $response;
    }

    private function xpath(Response $response): \DOMXPath
    {
        $document = new \DOMDocument(); @$document->loadHTML($response->getContent());
        return new \DOMXPath($document);
    }

    private function form(Response $response, string $action): array
    {
        $xpath = $this->xpath($response); $query = '//form[input[@name="action" and @value="'.$action.'"]]';
        self::assertSame(1, $xpath->query($query)->length);
        $input = [];
        foreach ($xpath->query($query.'//input[@type="hidden"]') as $field) $input[$field->getAttribute('name')] = $field->getAttribute('value');
        return $input;
    }

    private function reusedProfileLink(Response $response): string
    {
        $xpath = $this->xpath($response);
        self::assertSame(0, $xpath->query('//input[@value="import_confirm"]')->length);
        return $xpath->evaluate('string(//section[@aria-labelledby="ai-import-title"]//a[starts-with(@href, "/settings/ai?profile=")]/@href)');
    }

    private function create(array $overrides = []): array
    {
        if (!$this->profiles->available()) $this->migrate();
        return $this->profiles->save($this->input($overrides));
    }

    private function input(array $overrides = []): array
    {
        return array_replace(['action' => 'create', 'name' => 'Clear disclosure', 'instructions' => 'Use a calm, concise tone.',
            'example_names' => ['Tone example'], 'example_texts' => ['PRIVATE_STYLE_EXAMPLE_A']], $overrides);
    }

    private function migrate(string $through = 'Version20261125120808'): void
    {
        foreach (['Version20261124010000', 'Version20261124090000', 'Version20261124110000', 'Version20261125120808'] as $version) {
            $this->runMigration($version);
            if ($version === $through) break;
        }
    }

    private function runMigration(string $version): void
    {
        $db = $this->entityManager->getConnection();
        require_once dirname(__DIR__).'/migrations/'.$version.'.php';
        $class = 'DoctrineMigrations\\'.$version;
        $migration = new $class($db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement());
    }

    private function rows(): array
    {
        $rows = [];
        foreach (['email_writing_profile', 'email_writing_profile_revision', 'email_writing_profile_settings', 'email_writing_import', 'email_writing_workspace'] as $table) {
            $rows[$table] = $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY rowid');
        }
        return $rows;
    }
}
