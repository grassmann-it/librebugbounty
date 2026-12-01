<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\StageChooseContactCommand;
use App\Entity\{Finding, RetestRun};
use App\Pipeline\Operator\{OperatorDirectory, OperatorEvidence};
use App\Service\{ContactRouteService, DisclosureStageOverview, DisclosureStageQueue, FindingService, ReportProjectionService,
    PublishedContactPage, RecipientEvidence, ReportRoundCatalog, WorkerProofResolver};
use App\Tests\Support\RecipientDnsFixture;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\{MockHttpClient, Response\MockResponse};
use Symfony\Component\Uid\Uuid;

final class StageChooseContactCommandTest extends DatabaseTestCase
{
    private const HOST = 'case.example.org';
    private Connection $db;
    private DisclosureStageQueue $stages;
    private ContactRouteService $routes;
    private RecipientDnsFixture $dns;
    private CommandTester $command;
    private array $publishedPages = [];
    private array $pageRequests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->entityManager->getConnection();
        $this->db->executeStatement('DROP TABLE disclosure_stage_run');
        foreach (['20261022000000','20261124000000','20261124030000','20261124040000','20261124060000',
            '20261124070000','20261124080000','20261126020000','20261126030000','20261126160000','20261126160200','20261127120000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($this->db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) {
                $this->db->executeStatement($sql->getStatement(), $sql->getParameters(), $sql->getTypes());
            }
        }
        $container = self::getContainer();
        $container->set(PublishedContactPage::class, new PublishedContactPage(new MockHttpClient(
            function (string $method, string $url): MockResponse {
                self::assertSame('GET', $method);
                self::assertFalse($this->db->isTransactionActive());
                $this->pageRequests[] = $url;
                return new MockResponse($this->publishedPages[$url] ?? '', ['response_headers'=>['Content-Type: text/html']]);
            }
        )));
        $this->stages = $container->get(DisclosureStageQueue::class);
        $this->routes = $container->get(ContactRouteService::class);
        $this->dns = $container->get(RecipientDnsFixture::class);
        $this->command = new CommandTester($container->get(StageChooseContactCommand::class));
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->executeStatement('DROP VIEW IF EXISTS lbb_disclosure_guard_v1');
            $this->db->executeStatement('DROP TRIGGER IF EXISTS disclosure_stage_release_claim');
            foreach (['pipeline_claim','pipeline_member','pipeline_bundle','operator_host','disclosure_operator_revision','disclosure_operator',
                'disclosure_evidence','disclosure_protection','legacy_import_membership','legacy_import_entry','legacy_import_head','legacy_import_batch'] as $table) {
                $this->db->executeStatement('DROP TABLE IF EXISTS '.$table);
            }
        }
        parent::tearDown();
    }

    public function testListsBoardCandidatesForLeadAndBundleMember(): void
    {
        [$lead, $run] = $this->researched();
        $member = $this->finding('member.example.net');
        $memberRun = $this->stages->enqueue($member, 1);
        $this->db->delete('disclosure_stage_run', ['id'=>$memberRun['id']]);
        $details = $run['details'] + ['members'=>[$member->getId()=>$memberRun['basis']]];
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        $this->addAttempt($member, 'https://directory.example.net/contact', [
            ['channel'=>'web', 'value'=>'https://member.example.net/contact'],
            ['channel'=>'email', 'value'=>'mailto:office@other.example.net'],
        ]);
        $this->dns->answers['other.example.net'] = [DNS_MX=>[]];
        $board = self::getContainer()->get(DisclosureStageOverview::class)->page('decision', '', '', '', 1);
        self::assertCount(1, $board['rows']);
        foreach ($board['rows'][0]['cases'] as $case) {
            $options = $case['id'] === $lead->getId() ? [] : ['--case'=>$case['id'], '--list'=>true];
            self::assertSame(Command::SUCCESS, $this->command->execute(['--host'=>self::HOST] + $options));
            $rows = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
                explode("\n", trim($this->command->getDisplay())));
            self::assertCount(count($case['evidence']), $rows);
            foreach ($case['evidence'] as $index => $candidate) {
                self::assertSame([
                    $candidate['attempt'], $candidate['index'], $candidate['channel'],
                    preg_replace('/^mailto:/i', '', $candidate['value']), array_column($candidate['proofs'], 'url'), $candidate['foreign'],
                ], array_values(array_intersect_key($rows[$index], array_flip(['attempt','index','channel','address','sources','foreign']))));
                self::assertSame($run['id'], $rows[$index]['run_id']);
                self::assertSame($case['id'], $rows[$index]['case']);
                self::assertSame($board['rows'][0]['revision'].':'.$case['contact']['revision'], $rows[$index]['revision']);
            }
            self::assertSame([true, true], array_column($rows, 'same_domain'));
            self::assertSame($case['id'] === $lead->getId() ? ['ok', 'ok'] : [null, 'mx_missing'],
                array_map(static fn (array $row): ?string => $row['mx']['status'] ?? null, $rows));
        }
    }

    public function testChoiceSavesRouteAndWriterTransitionUsesIt(): void
    {
        [$finding, $run, $attempt] = $this->researched();
        $id = $finding->getId();
        $choice = ['--host'=>self::HOST, '--attempt'=>$attempt, '--index'=>'1'];
        self::assertSame(Command::INVALID, $this->command->execute($choice));
        self::assertSame(Command::INVALID, $this->command->execute($choice + ['--yes'=>true]));
        self::assertNull($this->routes->state($finding)['selected']);
        self::assertSame(Command::SUCCESS, $this->command->execute($this->listedChoice($attempt, 1)));
        self::assertSame([
            'status'=>'applied','host'=>self::HOST,'run_id'=>$run['id'],'case'=>$id,
            'channel'=>'email','address'=>'office@'.self::HOST,'domain'=>self::HOST,'stage'=>1,'state'=>'done','reason'=>null,
        ], $this->commandResult());
        self::assertSame('office@'.self::HOST, $this->routes->state($finding)['selected']['destination']);
        self::assertSame($run, $this->stages->current($id));

        $this->stages->change($id, 'advance', 3, revision: DisclosureStageQueue::revision($run));
        $this->stages->once();
        self::assertSame(3, $this->stages->current($id)['stage']);
        self::assertSame('office@'.self::HOST, $this->routes->state($finding)['selected']['destination']);
    }

    public function testAddContactCandidatePreviewIsReadOnlyAndApplyMakesItSelectable(): void
    {
        [$finding, $run, $existing] = $this->researched();
        $host = self::HOST;
        $firstSource = "https://$host/impressum";
        $source = 'https://www.example.org/contact?id=4';
        $email = "reports@$host";
        $quote = "Security reports: $email";
        $this->publishedPages = [
            $firstSource=>"<p>Legal: legal@$host</p>",
            $source=>"<p>Security reports: <a>$email</a></p>",
        ];
        $command = new CommandTester((new Application(self::$kernel))->find('app:stages:add-contact-candidate'));
        $scope = ['--host'=>$host, '--run-id'=>$run['id']];
        $first = $scope + ['--email'=>"legal@$host", '--source-url'=>$firstSource, '--quote'=>"Legal: legal@$host"];
        $second = $scope + ['--email'=>$email, '--source-url'=>$source, '--quote'=>$quote];
        $oldLookup = $this->db->fetchAssociative('SELECT * FROM contact_discovery WHERE id=?', [$existing]);

        $preview = $this->stageCommandResult($command, $second, 'preview');
        self::assertSame($run, $this->stages->current($finding->getId()));
        self::assertSame([$oldLookup], $this->db->fetchAllAssociative('SELECT * FROM contact_discovery'));
        self::assertNull($this->routes->state($finding)['selected']);
        $this->stageCommandResult($command, $second + ['--yes'=>true], 'invalid_input', Command::INVALID);

        $firstPreview = $this->stageCommandResult($command, $first, 'preview');
        $firstApplied = $this->stageCommandResult($command, $first + ['--yes'=>true, '--revision'=>$firstPreview['revision']], 'applied');
        $this->stageCommandResult($command, $second + ['--yes'=>true, '--revision'=>$preview['revision']], 'run_changed', Command::FAILURE);

        $preview = $this->stageCommandResult($command, $second, 'preview');
        $apply = $second + ['--yes'=>true, '--revision'=>$preview['revision']];
        $page = $this->publishedPages[$source];
        $this->publishedPages[$source] = "<p>Alternate: $email</p>";
        $this->stageCommandResult($command, $apply, 'quote_not_found', Command::FAILURE);
        $this->publishedPages[$source] = $page;
        $applied = $this->stageCommandResult($command, $apply, 'applied');
        self::assertSame([$firstApplied['attempt'], 1], [$applied['attempt'], $applied['index']]);
        $row = $this->db->fetchAssociative('SELECT * FROM contact_discovery WHERE id=?', [$applied['attempt']]);
        $contacts = json_decode($row['result'], true, flags: JSON_THROW_ON_ERROR)['contacts'];
        self::assertSame('operator_manual', $row['provider']);
        self::assertSame([$firstSource, $source], array_column($contacts, 'source'));
        self::assertSame(['published_page', 'published_page'], array_column($contacts, 'source_type'));
        self::assertSame($quote, $contacts[1]['literal_quote']);
        self::assertSame($oldLookup, $this->db->fetchAssociative('SELECT * FROM contact_discovery WHERE id=?', [$existing]));
        self::assertNull($this->routes->state($finding)['selected']);
        $history = $this->stages->current($finding->getId())['history'];
        $event = end($history);
        self::assertSame(['add_contact_candidate', $applied['attempt'], 1], [$event['operation'], $event['attempt'], $event['index']]);

        $choice = $this->listedChoice($applied['attempt'], 1) + ['--confirm-foreign-source'=>true];
        self::assertSame(Command::SUCCESS, $this->command->execute($choice), $this->command->getDisplay());
        $selected = $this->routes->state($finding)['selected'];
        self::assertSame([$email, $source, 'published_page', 'operator_manual'], [
            $selected['destination'], $selected['source'], $selected['provenance']['provider'], $selected['provenance']['lookup'],
        ]);
        $route = $this->db->fetchAssociative('SELECT * FROM finding_contact_route WHERE finding_id=?', [$finding->getId()]);
        self::assertSame($quote, RecipientEvidence::stored($this->db, $route)['quote']);
    }

    #[TestWith(['https://other.example.net/impressum', '', 'source_domain_mismatch', 0])]
    #[TestWith(['https://case.example.org/impressum', '<p>Alternate: reports@case.example.org</p>', 'quote_not_found', 1])]
    #[TestWith(['https://case.example.org/impressum', '<p hidden>Security reports: reports@case.example.org</p>', 'quote_not_found', 1])]
    #[TestWith(['https://case.example.org/impressum', '<p>Security reports: reports@case.example.org.other.net</p>', 'quote_not_found', 1])]
    #[TestWith(['https://case.example.org/impressum', '<p>Other.Emailreports@case.example.org</p>', 'quote_not_found', 1, 'Email reports@case.example.org'])]
    #[TestWith(['https://case.example.org/impressum', '<a href="mailto:Emailreports@case.example.org">Emailreports@case.example.org</a>', 'quote_not_found', 1, 'Email reports@case.example.org'])]
    #[TestWith(['https://case.example.org/impressum', '<p>Email<a>reports@case.example.org</a></p>', 'quote_not_found', 1, 'Email reports@case.example.org'])]
    #[TestWith(['https://case.example.org/impressum', '<p>Email<br>reports@case.example.org</p>', 'invalid_input', 0, 'Emailreports@case.example.org'])]
    #[TestWith(['https://case.example.org/impressum', '<p>E-Mail:<a>reports@case.example.org</a></p>', 'quote_not_found', 1, 'E-Mail: reports@case.example.org'])]
    #[TestWith(['https://case.example.org/impressum', '<p>E-Mail: reports@<br>case.example.org</p>', 'quote_not_found', 1, 'E-Mail: reports@case.example.org'])]
    #[TestWith(['https://case.example.org/impressum', '<p><a href="mailto:reports@case.example.org">Security reports</a></p>', 'quote_not_found', 1])]
    public function testAddContactCandidateRefusesWrongDomainOrMissingQuote(string $url, string $html, string $status, int $requests,
        string $quote = 'Security reports: reports@'.self::HOST): void
    {
        [$finding, $run] = $this->researched();
        $this->publishedPages[$url] = $html;
        $command = new CommandTester((new Application(self::$kernel))->find('app:stages:add-contact-candidate'));
        $this->stageCommandResult($command, ['--host'=>self::HOST, '--run-id'=>$run['id'],
            '--email'=>'reports@'.self::HOST, '--source-url'=>$url, '--quote'=>$quote],
            $status, $status === 'invalid_input' ? Command::INVALID : Command::FAILURE);
        self::assertCount($requests, $this->pageRequests);
        self::assertSame($run, $this->stages->current($finding->getId()));
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM contact_discovery'));
    }

    public function testAddContactCandidateAcceptsTheRecordedOperatorDomain(): void
    {
        $directory = self::getContainer()->get(OperatorDirectory::class);
        $operatorHost = 'company.example.net';
        $url = "https://$operatorHost/impressum";
        $proof = static fn (string $host): OperatorEvidence => new OperatorEvidence($host, "https://$host/impressum",
            'Fixture Operator GmbH', hash('sha256', $host), new \DateTimeImmutable('-1 day'));
        $operator = $directory->recordSeat('de:fixture-operator', 'Fixture Operator GmbH', 'Fixture Road 1', 'DE',
            $proof($operatorHost))['operatorRef'];
        $directory->recordHost($operator, 'operator', $proof(self::HOST));
        $directory->recordHost($operator, 'operator', $proof($operatorHost));
        [, $run] = $this->researched();
        $email = "security@$operatorHost";
        $quote = "Security reports: $email";
        $this->publishedPages[$url] = "<p>$quote</p>";
        $command = new CommandTester((new Application(self::$kernel))->find('app:stages:add-contact-candidate'));
        $options = ['--host'=>self::HOST, '--run-id'=>$run['id'], '--email'=>$email, '--source-url'=>$url, '--quote'=>$quote];
        $preview = $this->stageCommandResult($command, $options, 'preview');
        $this->stageCommandResult($command, $options + ['--yes'=>true, '--revision'=>$preview['revision']], 'applied');
    }

    public function testAddContactCandidateRequiresExactLocalPartAndLowercasesTheStoredDomain(): void
    {
        [, $run] = $this->researched();
        $url = 'https://'.self::HOST.'/contact';
        $email = 'Reports@'.strtoupper(self::HOST);
        $quote = 'Security reports: Reports@'.self::HOST;
        $published = 'Reports@Case.Example.ORG';
        $command = new CommandTester((new Application(self::$kernel))->find('app:stages:add-contact-candidate'));
        $scope = ['--host'=>self::HOST, '--run-id'=>$run['id'], '--source-url'=>$url, '--quote'=>$quote];

        $this->publishedPages[$url] = "<p>$quote</p>";
        $this->stageCommandResult($command, $scope + ['--email'=>'reports@'.self::HOST], 'invalid_input', Command::INVALID);
        $options = $scope + ['--email'=>$email];
        $this->publishedPages[$url] = "<p>Security reports: $published</p>";
        $preview = $this->stageCommandResult($command, $options, 'preview');
        $lowercaseDomain = array_replace($options, ['--email'=>'Reports@'.self::HOST]);
        self::assertSame($preview['revision'], $this->stageCommandResult($command, $lowercaseDomain, 'preview')['revision']);
        $apply = $options + ['--yes'=>true, '--revision'=>$preview['revision']];

        $this->publishedPages[$url] = '<p>Security reports: reports@Case.Example.ORG</p>';
        $this->stageCommandResult($command, $apply, 'quote_not_found', Command::FAILURE);
        $this->publishedPages[$url] = "<p>Security reports: $published</p>";
        $applied = $this->stageCommandResult($command, $apply, 'applied');
        $result = $this->db->fetchOne('SELECT result FROM contact_discovery WHERE id=?', [$applied['attempt']]);
        $candidate = json_decode($result, true, flags: JSON_THROW_ON_ERROR)['contacts'][$applied['index']];
        self::assertSame('Reports@'.self::HOST, $candidate['value']);
        self::assertSame("Security reports: $published", $candidate['literal_quote']);
        self::assertSame(Command::SUCCESS, $this->command->execute($this->listedChoice($applied['attempt'])), $this->command->getDisplay());
        self::assertSame('Reports@'.self::HOST, $this->commandResult()['address']);
    }

    #[TestWith(['Imprint&nbsp;&nbsp;<br>Email:&#x2003;info@case.example.org', "\u{3000}Imprint\u{202F}Email:\r\n\tinfo@case.example.org\u{2028}", 'Imprint Email: info@case.example.org'])]
    #[TestWith(['Imprint&#x2028;E-Mail:<a>info@case.example.org</a>', "Imprint\nE-Mail:info@case.example.org", 'Imprint E-Mail:info@case.example.org'])]
    public function testAddContactCandidateNormalizesQuoteAndPageWhitespace(string $html, string $quote, string $publishedQuote): void
    {
        [$finding, $run] = $this->researched();
        $url = 'https://'.self::HOST.'/impressum';
        $email = 'info@'.self::HOST;
        $this->publishedPages[$url] = "<p>$html</p>";
        $command = new CommandTester((new Application(self::$kernel))->find('app:stages:add-contact-candidate'));
        $options = ['--host'=>self::HOST, '--run-id'=>$run['id'], '--source-url'=>$url, '--email'=>$email, '--quote'=>$quote];
        $preview = $this->stageCommandResult($command, $options, 'preview');
        $applied = $this->stageCommandResult($command, $options + ['--yes'=>true, '--revision'=>$preview['revision']], 'applied');
        self::assertSame(Command::SUCCESS, $this->command->execute($this->listedChoice($applied['attempt'])), $this->command->getDisplay());
        self::assertSame($email, $this->commandResult()['address']);
        $route = $this->db->fetchAssociative('SELECT * FROM finding_contact_route WHERE finding_id=?', [$finding->getId()]);
        self::assertSame($publishedQuote, RecipientEvidence::stored($this->db, $route)['quote']);
    }

    public function testManualEvidenceDistinguishesMailboxLocalPartCaseOnTheSamePage(): void
    {
        [$finding, $run] = $this->researched();
        $url = 'https://'.self::HOST.'/contact';
        $upperQuote = 'General: Support@Case.Example.ORG';
        $upperCandidateQuote = "$upperQuote or support@Case.Example.ORG";
        $lowerQuote = 'Security: support@Case.Example.ORG';
        $this->publishedPages[$url] = "<p>$upperCandidateQuote</p><p>$lowerQuote</p>";
        $command = new CommandTester((new Application(self::$kernel))->find('app:stages:add-contact-candidate'));
        $applied = [];
        foreach (['Support'=>$upperCandidateQuote, 'support'=>$lowerQuote] as $local => $quote) {
            $options = ['--host'=>self::HOST, '--run-id'=>$run['id'], '--source-url'=>$url,
                '--email'=>$local.'@'.self::HOST, '--quote'=>$quote];
            $preview = $this->stageCommandResult($command, $options, 'preview');
            $applied[] = $this->stageCommandResult($command, $options + ['--yes'=>true, '--revision'=>$preview['revision']], 'applied');
        }
        self::assertSame($applied[0]['attempt'], $applied[1]['attempt']);
        self::assertSame([0, 1], array_column($applied, 'index'));

        $choice = $this->listedChoice($applied[1]['attempt'], $applied[1]['index']);
        self::assertSame(Command::SUCCESS, $this->command->execute($choice), $this->command->getDisplay());
        self::assertSame('support@'.self::HOST, $this->commandResult()['address']);
        $route = $this->db->fetchAssociative('SELECT * FROM finding_contact_route WHERE finding_id=?', [$finding->getId()]);
        self::assertSame($lowerQuote, RecipientEvidence::stored($this->db, $route)['quote']);
        $basis = ['emailContact'=>['revision'=>$route['revision']]];
        self::assertSame($lowerQuote, RecipientEvidence::forDraft($this->db, $finding->getId(), $basis, 'support@CASE.EXAMPLE.ORG')['quote']);
        self::assertNull(RecipientEvidence::forDraft($this->db, $finding->getId(), $basis, 'Support@'.self::HOST)['quote']);

        $route['provenance'] = ReportRoundCatalog::json(['lookup'=>'operator_manual', 'literal_quote'=>$upperQuote,
            'recipient_evidence'=>['version'=>RecipientEvidence::BACKFILL_VERSION, 'quote'=>$upperQuote]]);
        self::assertNull(RecipientEvidence::stored($this->db, $route)['quote']);
    }

    public function testAddContactCandidateReturnsTheLeadCaseForListingTheSameBundleRun(): void
    {
        [$finding, $run] = $this->researched();
        $member = $this->finding('member.example.net');
        $memberRun = $this->stages->enqueue($member, 1);
        $this->db->delete('disclosure_stage_run', ['id'=>$memberRun['id']]);
        $details = $run['details'] + ['members'=>[$member->getId()=>$memberRun['basis']]];
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        $memberAttempt = $this->addAttempt($member, 'https://member.example.net/contact', [
            ['channel'=>'email', 'value'=>'info@member.example.net'],
        ]);
        $url = 'https://'.self::HOST.'/impressum';
        $email = 'info@'.self::HOST;
        $quote = "Email: $email";
        $this->publishedPages[$url] = "<p>$quote</p>";
        $command = new CommandTester((new Application(self::$kernel))->find('app:stages:add-contact-candidate'));
        $options = ['--host'=>self::HOST, '--run-id'=>$run['id'], '--source-url'=>$url, '--email'=>$email, '--quote'=>$quote];
        $preview = $this->stageCommandResult($command, $options, 'preview');
        $applied = $this->stageCommandResult($command, $options + ['--yes'=>true, '--revision'=>$preview['revision']], 'applied');
        self::assertSame($finding->getId(), $preview['case']);
        self::assertSame($finding->getId(), $applied['case']);
        self::assertSame(Command::SUCCESS, $this->command->execute(['--host'=>self::HOST, '--case'=>$member->getId(), '--list'=>true]));
        self::assertSame([$run['id'], $memberAttempt], [$this->commandResult()['run_id'], $this->commandResult()['attempt']]);
        self::assertSame(Command::SUCCESS, $this->command->execute(['--host'=>self::HOST, '--case'=>$applied['case'], '--list'=>true]));
        $listed = json_decode(explode("\n", trim($this->command->getDisplay()))[0], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$applied['run_id'], $applied['attempt'], $applied['index'], $email],
            [$listed['run_id'], $listed['attempt'], $listed['index'], $listed['address']]);
        self::assertSame(DisclosureStageQueue::revision($this->stages->current($finding->getId())).':none', $listed['revision']);
    }

    public function testAddContactCandidateRejectsACheckpointTheChooserCannotList(): void
    {
        [, $run] = $this->researched();
        $url = 'https://'.self::HOST.'/impressum';
        $email = 'info@'.self::HOST;
        $quote = "Email: $email";
        $this->publishedPages[$url] = "<p>$quote</p>";
        $command = new CommandTester((new Application(self::$kernel))->find('app:stages:add-contact-candidate'));
        $options = ['--host'=>self::HOST, '--run-id'=>$run['id'], '--source-url'=>$url, '--email'=>$email, '--quote'=>$quote];
        $preview = $this->stageCommandResult($command, $options, 'preview');
        $this->db->update('disclosure_stage_run', ['stage'=>2, 'state'=>'waiting', 'reason'=>'deferred'], ['id'=>$run['id']]);
        $this->stageCommandResult($command, $options + ['--yes'=>true, '--revision'=>$preview['revision']], 'run_changed', Command::FAILURE);
        $this->stageCommandResult($command, $options, 'run_changed', Command::FAILURE);
        self::assertSame([$url], $this->pageRequests);
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM contact_discovery'));
    }

    public function testAddContactCandidateRejectsACreditedMailboxTheChooserWouldOmit(): void
    {
        [, $run] = $this->researched();
        $url = 'https://'.self::HOST.'/impressum';
        $this->publishedPages[$url] = '<p>Webdesign: info@agency.example.net</p>';
        $command = new CommandTester((new Application(self::$kernel))->find('app:stages:add-contact-candidate'));
        $this->stageCommandResult($command, ['--host'=>self::HOST, '--run-id'=>$run['id'], '--source-url'=>$url,
            '--email'=>'info@agency.example.net', '--quote'=>'Webdesign: info@agency.example.net'],
            'contact_unavailable', Command::FAILURE);
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM contact_discovery'));
    }

    #[TestWith(['gmail_ready'])]
    #[TestWith(['held'])]
    public function testReopenStageFiveWithoutGmailDiscardsTheText(string $reason): void
    {
        [$finding, $run] = $this->stageFive($reason);
        $command = new CommandTester((new Application(self::$kernel))->find('app:stages:reopen-contact'));
        $options = ['--host'=>self::HOST, '--case'=>$finding->getId()];
        $preview = $this->stageCommandResult($command, $options, 'preview');
        self::assertSame($run, $this->stages->current($finding->getId()));
        $round = $run['details']['round'];
        self::assertSame('open', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$round]));
        $this->stageCommandResult($command, $options + ['--yes'=>true, '--revision'=>$preview['revision']], 'applied');
        $updated = $this->stages->current($finding->getId());
        self::assertSame([2, 'waiting', 'contact_decision'], [$updated['stage'], $updated['state'], $updated['reason']]);
        foreach (['round', 'writer', 'review', 'output', 'gmailApproved'] as $field) {
            self::assertArrayNotHasKey($field, $updated['details']);
        }
        self::assertSame('contact_changed', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$round]));
    }

    #[TestWith(['attempt'])]
    #[TestWith(['safe_attempt'])]
    #[TestWith(['receipt'])]
    #[TestWith(['dispatch'])]
    public function testReopenStageFiveRefusesGmailEvidenceAddedAfterPreview(string $evidence): void
    {
        $transferred = $this->finding('transferred.example.net');
        $transferredRun = $this->stages->enqueue($transferred, 1);
        [$finding, $run] = $this->stageFive('gmail_ready', ['evidenceLead'=>$transferred->getId()]);
        $command = new CommandTester((new Application(self::$kernel))->find('app:stages:reopen-contact'));
        $options = ['--host'=>self::HOST, '--case'=>$finding->getId()];
        $preview = $this->stageCommandResult($command, $options, 'preview');
        if ($evidence === 'receipt') {
            $this->db->insert('gmail_sync_receipt', ['id'=>'fixture-receipt', 'account'=>'test@example.org',
                'finding_id'=>$transferred->getId(), 'status'=>'draft', 'draft_id'=>'fixture-draft']);
        } elseif ($evidence === 'dispatch') {
            $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($transferredRun['details'] + ['gmailDispatch'=>time()])],
                ['id'=>$transferredRun['id']]);
        } else {
            $this->db->insert('gmail_draft_attempt', ['attempt_id'=>(string)Uuid::v7(), 'finding_id'=>$transferred->getId(),
                'account'=>'test@example.org', 'case_key'=>'fixture', 'fingerprint'=>'fixture', 'content_sha256'=>'fixture',
                'recipient'=>'contact@example.net', 'subject'=>'Test', 'language'=>'en',
                'state'=>$evidence === 'attempt' ? 'pending' : 'failed', 'safe_to_retry'=>(int)($evidence === 'safe_attempt'),
                'created_at'=>date(DATE_ATOM), 'updated_at'=>date(DATE_ATOM)]);
        }
        $result = $this->stageCommandResult($command, $options + ['--yes'=>true, '--revision'=>$preview['revision']], 'rejected', Command::FAILURE);
        self::assertSame('draft_bound', $result['code']);
        self::assertSame($run, $this->stages->current($finding->getId()));
    }

    public function testReopenStageFiveChecksGmailEvidenceForNestedMergedMembers(): void
    {
        [$finding, $run] = $this->stageFive('gmail_ready');
        $parent = $run;
        foreach (['member.example.net', 'nested.example.net'] as $host) {
            $member = $this->finding($host);
            $memberRun = $this->stages->enqueue($member, 1);
            $this->db->update('disclosure_stage_run', ['state'=>'blocked', 'reason'=>'merged_into',
                'details'=>ReportRoundCatalog::json(['mergedInto'=>['runId'=>$parent['id']]] + $memberRun['details'])],
                ['id'=>$memberRun['id']]);
            $parent = $memberRun;
        }

        $command = new CommandTester((new Application(self::$kernel))->find('app:stages:reopen-contact'));
        $options = ['--host'=>self::HOST, '--case'=>$finding->getId()];
        $preview = $this->stageCommandResult($command, $options, 'preview');
        $apply = $options + ['--yes'=>true, '--revision'=>$preview['revision']];
        $attempt = (string)Uuid::v7();
        $this->db->insert('gmail_draft_attempt', ['attempt_id'=>$attempt, 'finding_id'=>$parent['finding_id'],
            'account'=>'test@example.org', 'case_key'=>'fixture', 'fingerprint'=>'fixture', 'content_sha256'=>'fixture',
            'recipient'=>'contact@example.net', 'subject'=>'Test', 'language'=>'en', 'state'=>'failed', 'safe_to_retry'=>1,
            'created_at'=>date(DATE_ATOM), 'updated_at'=>date(DATE_ATOM)]);
        $result = $this->stageCommandResult($command, $apply, 'rejected', Command::FAILURE);
        self::assertSame('draft_bound', $result['code']);

        $this->db->update('gmail_draft_attempt', ['state'=>'deleted_internal', 'draft_id'=>'old-draft'], ['attempt_id'=>$attempt]);
        $this->stageCommandResult($command, $options, 'preview');
        $this->db->insert('gmail_sync_receipt', ['id'=>'fixture-receipt', 'account'=>'test@example.org',
            'finding_id'=>$parent['finding_id'], 'status'=>'draft', 'draft_id'=>'fixture-draft']);
        $result = $this->stageCommandResult($command, $apply, 'rejected', Command::FAILURE);
        self::assertSame('draft_bound', $result['code']);
        self::assertSame($run, $this->stages->current($finding->getId()));
        self::assertSame('open', $this->db->fetchOne('SELECT state FROM ai_text_round WHERE id=?', [$run['details']['round']]));
    }

    public function testForeignSourceRequiresConfirmation(): void
    {
        [$finding, , $attempt] = $this->researched('https://directory.example.net/contact');
        $choice = $this->listedChoice($attempt);
        self::assertSame(Command::FAILURE, $this->command->execute($choice));
        self::assertSame('confirm_foreign_source', $this->commandResult()['code']);
        self::assertNull($this->routes->state($finding)['selected']);
        self::assertSame(Command::SUCCESS, $this->command->execute($choice + ['--confirm-foreign-source'=>true]));
        self::assertSame('security@'.self::HOST, $this->routes->state($finding)['selected']['destination']);
    }

    #[TestWith([[], 'mx_missing'])]
    #[TestWith([[['target'=>'.']], 'mx_null'])]
    public function testRejectsChoiceWithoutMx(array $records, string $mxStatus): void
    {
        [$finding, $run, $attempt] = $this->researched();
        $this->dns->answers[self::HOST] = [DNS_MX=>$records];
        self::assertSame(Command::FAILURE, $this->command->execute($this->listedChoice($attempt)));
        self::assertSame('recipient_mx_missing', $this->commandResult()['code']);
        self::assertNull($this->routes->state($finding)['selected']);
        self::assertSame($run, $this->stages->current($finding->getId()));

        $this->stages->change($finding->getId(), 'advance', 3);
        $this->stages->once();
        $held = $this->stages->current($finding->getId());
        self::assertSame([2, 'waiting', 'contact_decision'], [$held['stage'], $held['state'], $held['reason']]);
        self::assertSame('recipient_mx_missing', $held['details']['contactChoice']['issue']);
        self::assertSame($mxStatus, $held['details']['recipientMx']['status']);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
    }

    public function testRetriesUnknownDnsBeforeWriter(): void
    {
        [$finding, , $attempt] = $this->researched();
        $id = $finding->getId();
        $this->stages->change($id, 'advance', 3);
        $this->db->update('disclosure_stage_run', ['state'=>'waiting', 'reason'=>'contact_decision'], ['finding_id'=>$id]);
        $this->dns->answers[self::HOST] = [DNS_MX=>null];
        self::assertSame(Command::SUCCESS, $this->command->execute($this->listedChoice($attempt, 1)));
        $result = $this->commandResult();
        self::assertSame([2, 'waiting', 'contact_decision'], [$result['stage'], $result['state'], $result['reason']]);
        $run = $this->stages->current($id);
        self::assertSame('recipient_mx_missing', $run['details']['contactChoice']['issue']);
        self::assertSame('unknown', $run['details']['recipientMx']['status']);
        self::assertGreaterThan(time(), $run['details']['contactChoice']['dnsRetryAt']);
        self::assertNull($this->stages->once());
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));

        $this->db->executeStatement("UPDATE disclosure_stage_run SET details=json_set(details,'$.contactChoice.dnsRetryAt',0) WHERE id=?", [$run['id']]);
        unset($this->dns->answers[self::HOST]);
        $this->stages->once();
        self::assertSame('running', $this->stages->current($id)['state']);
        $this->stages->once();
        self::assertSame(3, $this->stages->current($id)['stage']);
    }

    public function testRevisionConflictReturnsRunChanged(): void
    {
        [$finding, $run, $attempt] = $this->researched();
        $choice = $this->listedChoice($attempt);
        $this->dns->beforeLookup = function () use ($finding, $run): void {
            self::assertFalse($this->db->isTransactionActive());
            $this->stages->change($finding->getId(), 'defer', revision: DisclosureStageQueue::revision($run));
        };
        self::assertSame(Command::FAILURE, $this->command->execute($choice));
        self::assertSame('run_changed', $this->commandResult()['code']);
        self::assertSame('deferred', $this->stages->current($finding->getId())['reason']);
        self::assertNull($this->routes->state($finding)['selected']);
    }

    public function testListedRevisionCannotOverwriteANewerContact(): void
    {
        [$finding, $run, $attempt] = $this->researched();
        $first = $this->listedChoice($attempt);
        $second = $this->listedChoice($attempt, 1);
        self::assertSame(Command::SUCCESS, $this->command->execute($first));
        $selected = $this->routes->state($finding)['selected'];
        self::assertSame($run, $this->stages->current($finding->getId()));
        self::assertSame(Command::FAILURE, $this->command->execute($second));
        self::assertSame('run_changed', $this->commandResult()['code']);
        self::assertSame($selected, $this->routes->state($finding)['selected']);
        self::assertSame(Command::SUCCESS, $this->command->execute($this->listedChoice($attempt, 1)));
        self::assertSame('office@'.self::HOST, $this->routes->state($finding)['selected']['destination']);
    }

    public function testListedRevisionRejectsAnAlreadyChangedRun(): void
    {
        [$finding, , $attempt] = $this->researched();
        $choice = $this->listedChoice($attempt);
        $this->stages->change($finding->getId(), 'defer');
        $this->stages->change($finding->getId(), 'resume');
        self::assertSame(Command::FAILURE, $this->command->execute($choice));
        self::assertSame('run_changed', $this->commandResult()['code']);
        self::assertNull($this->routes->state($finding)['selected']);
    }

    #[TestWith(['found'])]
    #[TestWith(['not_found'])]
    public function testChoiceRejectsEvidenceSupersededDuringDnsLookup(string $newStatus): void
    {
        [$finding, $run, $attempt] = $this->researched();
        $details = $run['details'];
        unset($details['research']);
        $this->db->update('disclosure_stage_run', ['details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        $choice = $this->listedChoice($attempt);
        $this->dns->beforeLookup = function () use ($finding, $newStatus): void {
            $this->addAttempt($finding, 'https://'.self::HOST.'/contact', $newStatus === 'found' ? [
                ['channel'=>'email', 'value'=>'mailto:security@'.self::HOST],
            ] : [], $newStatus);
        };
        self::assertSame(Command::FAILURE, $this->command->execute($choice));
        self::assertSame('contact_unavailable', $this->commandResult()['code']);
        self::assertNull($this->routes->state($finding)['selected']);
    }

    private function listedChoice(string $attempt, int $index = 0): array
    {
        self::assertSame(Command::SUCCESS, $this->command->execute(['--host'=>self::HOST, '--list'=>true]));
        foreach (explode("\n", trim($this->command->getDisplay())) as $line) {
            $candidate = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if ($candidate['attempt'] === $attempt && $candidate['index'] === $index) {
                return ['--host'=>self::HOST, '--attempt'=>$attempt, '--index'=>(string)$index,
                    '--revision'=>$candidate['revision'], '--yes'=>true];
            }
        }
        self::fail('Expected contact candidate was missing from the list.');
    }

    private function researched(string $source = 'https://'.self::HOST.'/.well-known/security.txt'): array
    {
        $finding = $this->finding(self::HOST);
        $run = $this->stages->enqueue($finding, 1);
        $attempt = $this->addAttempt($finding, $source, [
            ['channel'=>'email', 'value'=>'mailto:security@'.self::HOST],
            ['channel'=>'email', 'value'=>'mailto:office@'.self::HOST],
        ]);
        $details = array_replace($run['details'], ['research'=>['security_txt'=>$attempt]]);
        $this->db->update('disclosure_stage_run', ['state'=>'done', 'details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        return [$finding, $this->stages->current($finding->getId()), $attempt];
    }

    private function stageFive(string $reason, array $details = []): array
    {
        $finding = $this->finding(self::HOST);
        $run = $this->stages->enqueue($finding, 5);
        $round = (string)Uuid::v7();
        $writer = (string)Uuid::v7();
        $basis = ReportRoundCatalog::json(['emailContact'=>['destination'=>'security@'.self::HOST]]);
        $this->db->insert('ai_text_round', ['id'=>$round, 'finding_id'=>$finding->getId(), 'basis'=>$basis,
            'basis_hash'=>hash('sha256', $basis), 'state'=>'open', 'created_at'=>time()]);
        $this->db->insert('ai_text_job', ['id'=>$writer, 'round_id'=>$round, 'kind'=>'writer', 'identity'=>'fixture',
            'config'=>'{}', 'state'=>'done', 'created_at'=>time()]);
        $details += ['round'=>$round, 'writer'=>$writer, 'review'=>'fixture-review', 'output'=>'email'] + $run['details'];
        $this->db->update('disclosure_stage_run', ['stage'=>5, 'state'=>'waiting', 'reason'=>$reason,
            'details'=>ReportRoundCatalog::json($details)], ['id'=>$run['id']]);
        return [$finding, $this->stages->current($finding->getId())];
    }

    private function stageCommandResult(CommandTester $command, array $options, string $status, int $exit = Command::SUCCESS): array
    {
        self::assertSame($exit, $command->execute($options), $command->getDisplay());
        $result = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($status, $result['status']);
        return $result;
    }

    private function addAttempt(Finding $finding, string $source, array $contacts, string $status = 'found'): string
    {
        $id = (string)Uuid::v7();
        $this->db->insert('contact_discovery', ['id'=>$id, 'finding_id'=>$finding->getId(), 'provider'=>'security_txt',
            'fetched_at'=>date('Y-m-d H:i:s'), 'result'=>ReportRoundCatalog::json(['status'=>$status, 'source'=>$source, 'contacts'=>$contacts])]);
        return $id;
    }

    private function finding(string $host): Finding
    {
        $container = self::getContainer();
        $service = $container->get(FindingService::class);
        $finding = $service->createFinding('https://'.$host.'/', type:'unclassified', expectedEvidence:'die bestätigte Fundstelle');
        $retest = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult('still_vulnerable')
            ->setFinishedAt(new \DateTimeImmutable())->setRawResult(['proofContext'=>WorkerProofResolver::captureContext($finding),
                'dialogEvents'=>[['message'=>'die bestätigte Fundstelle']]]);
        $this->entityManager->persist($retest);
        $this->entityManager->flush();
        $service->assess($finding, 'confirmed');
        self::assertSame('eligible', $container->get(ReportProjectionService::class)->refresh($finding)['gate']);
        return $finding;
    }

    private function commandResult(): array
    {
        return json_decode($this->command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
    }
}
