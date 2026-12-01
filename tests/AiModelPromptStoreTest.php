<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\AiModelPromptSeedCommand;
use App\Service\{AiConnectionStore, AiModelPromptStore, ReportRoundAdapter, ReportRoundCatalog};
use Doctrine\DBAL\Schema\Schema;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\{Request, Response, Session\Session, Session\Storage\MockArraySessionStorage};

final class AiModelPromptStoreTest extends DatabaseTestCase
{
    private AiConnectionStore $setup;
    private AiModelPromptStore $prompts;
    private ReportRoundCatalog $catalog;
    private CommandTester $seed;
    private Session $session;

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__).'/migrations/Version20261127140000.php';
        $db = $this->entityManager->getConnection();
        $migration = new \DoctrineMigrations\Version20261127140000($db, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement());
        $this->setup = self::getContainer()->get(AiConnectionStore::class);
        $this->prompts = self::getContainer()->get(AiModelPromptStore::class);
        $this->catalog = self::getContainer()->get(ReportRoundCatalog::class);
        $this->seed = new CommandTester(new AiModelPromptSeedCommand($this->setup, $this->catalog, $this->prompts));
        $this->session = new Session(new MockArraySessionStorage());
    }

    public function testProviderEditorStoresOneRoleAndRejectsAStaleForm(): void
    {
        $this->setup->connect('openrouter', 'synthetic-test-credential');
        $generation = $this->setup->connections()['openrouter']['generation'];
        $this->setup->import('openrouter', ['model-a', 'model-b'], $generation);
        $this->setup->assign('openrouter', 'model-a', ['writer', 'reviewer'], 'Initial', null, null, $generation);
        $this->setup->assign('openrouter', 'model-b', ['writer'], 'Preferred', null, null, $generation);

        $path = '/settings/ai/model-prompt?role=writer&provider=openrouter&model=model-a';
        $fields = $this->form($path) + ['prompt'=>'Prefer short paragraphs.'];
        self::assertSame(303, $this->request($path, $fields)->getStatusCode());
        self::assertSame(409, $this->request($path, array_replace($fields, ['prompt'=>'Stale form.']))->getStatusCode());

        $profiles = $this->catalog->read()['profiles'];
        $profile = $profiles[AiConnectionStore::profileId('openrouter', 'model-a')];
        self::assertSame(['writer'=>'Prefer short paragraphs.', 'reviewer'=>'Initial'], $profile['prompts']);
        self::assertSame(1, $profile['promptSources']['writer']['revision']);
        self::assertArrayNotHasKey('reviewer', $profile['promptSources']);
        self::assertSame('Preferred', $profiles[AiConnectionStore::profileId('openrouter', 'model-b')]['prompts']['writer']);
        self::assertSame('Initial', $this->setup->connections()['openrouter']['modelPrompts']['model-a']['writer']);
        self::assertStringContainsString('Prefer short paragraphs.', $this->request($path)->getContent());
    }

    public function testRegistrySeedPreservesExistingPromptsAndTheEditorAppendsRevisions(): void
    {
        $file = tempnam(APP_TEST_ROOT, 'prompt-seed-');
        $args = ['role'=>'reviewer', 'file'=>$file, '--route'=>'dry-run'];
        try {
            file_put_contents($file, 'Keep feedback concise.');
            self::assertSame(0, $this->seed->execute($args));
            file_put_contents($file, 'Second seed.');
            self::assertSame(0, $this->seed->execute($args));
            $profile = $this->catalog->read()['profiles']['dry-run'];
            $source = $profile['promptSources']['reviewer'];
            self::assertSame(['reviewer'=>'Keep feedback concise.'], $profile['prompts']);

            $path = '/settings/ai/model-prompt?role=reviewer&profile=dry-run';
            self::assertSame(303, $this->request($path, $this->form($path) + ['prompt'=>'Prioritize clarity.'])->getStatusCode());
            self::assertSame(0, $this->seed->execute($args));
            $after = $this->catalog->read()['profiles']['dry-run'];
            self::assertSame(['reviewer'=>'Prioritize clarity.'], $after['prompts']);
            self::assertSame(2, $after['promptSources']['reviewer']['revision']);
            self::assertSame(['Keep feedback concise.', 'Prioritize clarity.'], $this->entityManager->getConnection()->fetchFirstColumn(
                'SELECT prompt FROM ai_model_prompt_revision WHERE scope=? AND role=? ORDER BY revision', [$source['scope'], 'reviewer']));
        } finally {
            unlink($file);
        }
    }

    public function testConsoleApplicationRegistersSeedCommandWithoutGlobalOptionConflict(): void
    {
        $application = new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel);
        $command = $application->find('app:ai:model-prompt:seed');
        $command->mergeApplicationDefinition();
        self::assertSame('app:ai:model-prompt:seed', $command->getName());
        self::assertTrue($command->getDefinition()->hasOption('route'));
    }

    public function testStyleSuggestionsComeFromTheSeedAndStayOutsideTheCoreInstruction(): void
    {
        $path = '/settings/ai/model-prompt?role=writer&profile=dry-run';
        self::assertStringNotContainsString('data-style-example=', $this->request($path)->getContent());
        $this->prompts->seedStyleSuggestions(['reviewer'=>['en'=>'Keep the existing suggestion.']]);
        self::assertSame(0, $this->seed->execute(['--style-defaults'=>true]));
        self::assertSame(0, $this->seed->execute(['--style-defaults'=>true]));
        $writer = $this->prompts->styleSuggestions('writer');
        $reviewer = $this->prompts->styleSuggestions('reviewer');
        self::assertSame(['de', 'en'], array_keys($writer));
        self::assertSame(['de', 'en'], array_keys($reviewer));
        self::assertSame('Keep the existing suggestion.', $reviewer['en']);
        self::assertStringContainsString('Betroffen ist der URL-Parameter', $writer['de']);
        self::assertStringContainsString('The issue affects the URL parameter', $writer['en']);
        self::assertStringContainsString('Biete am Schluss in einem kurzen Satz an, Rückfragen zu beantworten.', $writer['de']);
        self::assertStringContainsString('Close with one short sentence offering to answer questions.', $writer['en']);
        self::assertSame(4, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM ai_model_prompt_revision'));
        self::assertSame(2, substr_count($this->request($path)->getContent(), 'data-style-example='));
        self::assertArrayNotHasKey('prompts', $this->catalog->read()['profiles']['dry-run']);
        foreach (['writer', 'revision', 'review'] as $kind) {
            $core = ReportRoundAdapter::withFindingAnalysis(ReportRoundAdapter::instruction($kind), $kind, true, writerRules: true);
            self::assertStringNotContainsString('Betroffen ist', $core);
            self::assertStringNotContainsString('The issue affects', $core);
        }
    }

    public function testAssignmentFailureRollsBackPromptWritesAndTheNextAttemptCanSucceed(): void
    {
        $this->setup->connect('codex', '');
        $generation = $this->setup->connections()['codex']['generation'];
        $this->setup->import('codex', ['fixture-model'], $generation);
        $row = $this->prompts->connections()['codex'];
        $revision = AiModelPromptStore::wizardRevision($row);
        try {
            $this->prompts->assign('codex', 'fixture-model', ['writer'], 'Keep the opening concise.', null, null, 'old-generation', $revision, null);
            self::fail('A stale assignment was accepted.');
        } catch (\DomainException $e) {
            self::assertSame('changed', $e->getMessage());
        }
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM ai_model_prompt_revision'));

        $this->prompts->assign('codex', 'fixture-model', ['writer'], 'Keep the opening concise.', null, null, $generation, $revision, null);
        $row = $this->prompts->connections()['codex'];
        self::assertSame('Keep the opening concise.', $row['prompt']['writer']);
        self::assertSame(1, $row['promptSources']['fixture-model']['writer']['revision']);
    }

    private function request(string $path, array $form = []): Response
    {
        $request = Request::create($path, $form ? 'POST' : 'GET', $form);
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);
        return $response;
    }

    private function form(string $path): array
    {
        $response = $this->request($path);
        self::assertSame(200, $response->getStatusCode());
        $doc = new \DOMDocument();
        @$doc->loadHTML($response->getContent());
        $xpath = new \DOMXPath($doc);
        return [
            '_token'=>$xpath->evaluate('string(//input[@name="_token"]/@value)'),
            'revision'=>$xpath->evaluate('string(//input[@name="revision"]/@value)'),
        ];
    }
}
