<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\DBAL\Schema\Schema;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class ContactWorkflowRuleControllerTest extends DatabaseTestCase
{
    private const PATH = '/settings/ai/workflow-rules';
    private Session $session;

    public function testOperatorCanPreviewSaveEditAndPauseARuleWithoutRunningIt(): void
    {
        $db = $this->entityManager->getConnection();
        foreach (['20261022000000','20261124000000','20261124030000','20261124040000','20261124060000','20261124070000','20261124080000'] as $version) {
            require_once dirname(__DIR__).'/migrations/Version'.$version.'.php';
            $class = 'DoctrineMigrations\\Version'.$version;
            $migration = new $class($db, new NullLogger());
            $migration->up(new Schema());
            foreach ($migration->getSql() as $sql) $db->executeStatement($sql->getStatement());
        }
        $this->session = new Session(new MockArraySessionStorage());
        $page = $this->request();
        self::assertSame(200, $page->getStatusCode());
        $form = $this->hidden($page);
        // Enter in a field submits with the form's first submit button: it must save, like "Save rule".
        $dom = new \DOMDocument();
        @$dom->loadHTML($page->getContent(), LIBXML_NONET);
        $buttons = (new \DOMXPath($dom))->query('//form[@data-workflow-rule]//button[not(@type) or @type="submit"]');
        self::assertSame('save', $buttons->item(0)->getAttribute('value'));
        self::assertSame(['save','preview','save'], array_map(static fn ($button) => $button->getAttribute('value'), iterator_to_array($buttons)));
        $data = $form + ['intent'=>'preview','tld'=>'.de','component'=>'sql_error_observation','trigger'=>'auto',
            'action'=>'draft','profile'=>'dry-run','language'=>'de','priority'=>'12','enabled'=>'1'];
        $preview = $this->request($data);
        self::assertSame(200, $preview->getStatusCode());
        self::assertStringContainsString('Passende vorgemerkte Fälle: 0', $preview->getContent());
        self::assertSame(0, (int)$db->fetchOne('SELECT COUNT(*) FROM contact_workflow_rule'));

        $data['intent'] = 'save';
        self::assertSame(403, $this->request(['_token'=>'expired']+$data)->getStatusCode());
        self::assertSame(422, $this->request(['tld'=>'*.de/extra']+$data)->getStatusCode());
        self::assertSame(409, $this->request(['catalog'=>'older']+$data)->getStatusCode());
        self::assertSame(303, $this->request($data)->getStatusCode());
        self::assertSame(303, $this->request($data)->getStatusCode());
        self::assertSame(1, (int)$db->fetchOne('SELECT COUNT(*) FROM contact_workflow_rule'));
        $rule = $db->fetchAssociative('SELECT * FROM contact_workflow_rule');
        self::assertSame('de', $rule['tld']);
        self::assertStringContainsString('SQL-Fehler',$rule['name']);
        self::assertSame('dry-run',$rule['profile']);
        self::assertSame('auto',$rule['trigger']);

        $edit = $this->request([], '?edit='.$rule['id']);
        self::assertSame(200,$edit->getStatusCode());
        $fields = ['action'=>'prepare'] + $this->hidden($edit) + $data;
        self::assertSame(303, $this->request(['name'=>'<Writer & SQL>']+$fields)->getStatusCode());
        self::assertSame(409, $this->request(['intent'=>'disable']+$fields)->getStatusCode());
        $updated = $this->request([], '?edit='.$rule['id']);
        self::assertSame('prepare', $db->fetchOne('SELECT action FROM contact_workflow_rule'));
        self::assertStringContainsString('&lt;Writer &amp; SQL&gt;', $updated->getContent());
        self::assertSame(303, $this->request(['intent'=>'disable']+$this->hidden($updated))->getStatusCode());
        self::assertSame(0, (int)$db->fetchOne('SELECT enabled FROM contact_workflow_rule'));
        self::assertSame(0, (int)$db->fetchOne('SELECT COUNT(*) FROM contact_workflow_receipt'));
        self::assertSame(0, (int)$db->fetchOne('SELECT COUNT(*) FROM ai_text_job'));
    }

    private function request(array $fields = [], string $query = ''): Response
    {
        $request = Request::create(self::PATH.$query, $fields ? 'POST' : 'GET', $fields);
        $request->setSession($this->session);
        return self::getContainer()->get('http_kernel')->handle($request);
    }

    private function hidden(Response $page): array
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML($page->getContent(), LIBXML_NONET);
        $fields = [];
        foreach ((new \DOMXPath($dom))->query('//form[@data-workflow-rule]//input[@type="hidden"]') as $field) {
            $fields[$field->getAttribute('name')] = $field->getAttribute('value');
        }
        self::assertNotEmpty($fields['_token'] ?? null);
        return $fields;
    }
}
