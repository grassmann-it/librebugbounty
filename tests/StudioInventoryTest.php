<?php

namespace App\Tests;

use App\Entity\Domain;
use App\Entity\Finding;
use App\Entity\RetestRun;
use App\Service\BrowserRetestClientInterface;
use App\Service\BrowserScreenshotClientInterface;
use App\Service\EvidenceStorageInterface;
use App\Service\FindingService;
use App\Service\FindingListService;
use App\Service\SettingsService;
use App\Service\StudioExportService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class StudioInventoryTest extends DatabaseTestCase
{
    private Session $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new Session(new MockArraySessionStorage());
        $retest = $this->createMock(BrowserRetestClientInterface::class);
        $retest->expects(self::never())->method('retest');
        self::getContainer()->set(BrowserRetestClientInterface::class, $retest);
        $screenshot = $this->createMock(BrowserScreenshotClientInterface::class);
        $screenshot->expects(self::never())->method('capture');
        $screenshot->expects(self::never())->method('waitUntilReady');
        self::getContainer()->set(BrowserScreenshotClientInterface::class, $screenshot);
    }

    public function testCanonicalSurfacesAndFormerStudioAliasesStayReadOnlyAndPreserveQueries(): void
    {
        $finding = $this->finding('canonical');
        $before = $this->snapshot();
        $storage = self::getContainer()->get(EvidenceStorageInterface::class);
        $paths = $storage->listPaths();
        foreach (['/', '/findings', '/findings/'.$finding->getId(), '/settings', '/legacy/settings'] as $path) {
            $response = $this->request($path);
            self::assertSame(200, $response->getStatusCode(), $path.' => '.$response->headers->get('Location'));
        }
        foreach ([
            '/studio' => '/',
            '/studio/' => '/',
            '/studio/findings' => '/findings',
            '/studio/findings/' => '/findings',
            '/studio/findings/'.$finding->getId() => '/findings/'.$finding->getId(),
            '/studio/findings/'.$finding->getId().'/' => '/findings/'.$finding->getId(),
            '/legacy' => '/findings',
            '/legacy/' => '/findings',
            '/legacy/findings/'.$finding->getId() => '/findings/'.$finding->getId(),
            '/legacy/findings/'.$finding->getId().'/' => '/findings/'.$finding->getId(),
            '/legacy/settings/' => '/legacy/settings',
        ] as $old => $canonical) {
            $query = 'message=fixture%20message&error=fixture%26diagnostic';
            $response = $this->request($old.'?'.$query);
            parse_str($query, $expectedQuery);
            $redirects = 0;
            do {
                self::assertContains($response->getStatusCode(), [301, 308], $old);
                $location = $response->headers->get('Location');
                self::assertContains(parse_url($location, PHP_URL_HOST), [null, 'localhost']);
                parse_str(parse_url($location, PHP_URL_QUERY), $actualQuery);
                self::assertEquals($expectedQuery, $actualQuery, $old);
                $response = $this->request($location);
                self::assertLessThanOrEqual(3, ++$redirects, $old.' redirect loop');
            } while ($response->isRedirection());
            self::assertSame($canonical, parse_url($location, PHP_URL_PATH), $old);
            self::assertSame(200, $response->getStatusCode(), $old);
        }
        foreach (['/operator-priority', '/operator-priority/', '/legacy/operator-priority', '/legacy/operator-priority/'] as $removedPath) {
            self::assertSame(404, $this->request($removedPath.'?days=14')->getStatusCode(), $removedPath);
        }
        self::assertSame($before, $this->snapshot());
        self::assertSame($paths, $storage->listPaths());
    }

    public function testOldRootFilterBookmarksOpenTheInventoryWhileFeedbackKeepsTheIntake(): void
    {
        $finding = $this->finding('bookmark');
        foreach (['q=bookmark', 'domain=inventory.localhost', 'assessment=unknown', 'observation=none', 'contact=no', 'scope=all', 'legacy_status=new', 'legacyStatus=new', 'legacy_bucket=unchecked', 'legacyBucket=unchecked', 'status=new', 'bucket=unchecked', 'type=other', 'severity=high', 'exact_domain=1', 'exactDomain=1', 'page=1', 'pageSize=25'] as $query) {
            $response = $this->request('/?'.$query);
            self::assertContains($response->getStatusCode(), [301, 308]);
            self::assertSame('/findings', parse_url($response->headers->get('Location'), PHP_URL_PATH));
            self::assertSame($query, parse_url($response->headers->get('Location'), PHP_URL_QUERY));
            self::assertContains($finding->getId(), $this->ids($this->request($response->headers->get('Location'))->getContent()));
        }
        $response = $this->request('/?message=Stored&error=Fixture');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $this->xpath($response->getContent())->query('//form[@action="/findings"]//input[@name="url"]')->length);
        self::assertStringContainsString('Stored', $response->getContent());
        self::assertStringContainsString('Fixture', $response->getContent());
    }

    public function testInventoryFiltersHistoricalFieldsArchivesAndEscapesStoredMarkup(): void
    {
        $manual = $this->finding('manual');
        $auto = $this->finding('automatic')->setStatus('fixed')->setReviewState('manual_checking');
        $empty = $this->finding('empty');
        $duplicate = $this->finding('duplicate');
        $legacyDuplicate = $this->finding('old-duplicate')->setStatus('duplicate');
        $markup = '<span id="unsafe-title">Literal & "title"</span>';
        $manual->setTitle($markup);
        $this->observation($manual, 'inconclusive');
        $this->observation($auto, 'fixed');
        self::getContainer()->get(FindingService::class)->assess($manual, 'fixed');
        $manual->setContactedAt(new \DateTimeImmutable('2026-01-05'));
        self::getContainer()->get(FindingService::class)->assess($duplicate, 'discarded', 'duplicate');
        $this->entityManager->flush();
        $before = $this->snapshot();
        foreach ([
            '' => [$manual, $auto, $empty],
            'assessment=fixed&observation=inconclusive&contact=yes' => [$manual],
            'assessment=unknown&observation=fixed' => [$auto],
            'assessment=unknown&observation=none' => [$empty],
            'scope=duplicates' => [$duplicate, $legacyDuplicate],
            'status=duplicate' => [$duplicate, $legacyDuplicate],
            'scope=all' => [$manual, $auto, $empty, $duplicate, $legacyDuplicate],
            'scope=active&assessment=discarded' => [],
        ] as $query => $expected) {
            $studio = $this->request('/findings'.($query === '' ? '' : '?'.$query));
            self::assertSame(200, $studio->getStatusCode());
            $ids = array_map(static fn (Finding $case): string => $case->getId(), $expected);
            $this->assertIds($ids, $studio->getContent());
            self::assertSame(count($expected), $this->resultCount($studio->getContent()));
        }
        $html = $this->request('/findings')->getContent();
        $xpath = $this->xpath($html);
        self::assertSame(1, $xpath->query('//body[@data-studio-list]')->length);
        self::assertSame(0, $xpath->query('//*[@id="unsafe-title"]')->length);
        self::assertSame($markup, $xpath->evaluate('string(//*[@data-finding-id="'.$manual->getId().'"]//a[@data-inventory-open]/@title)'));
        self::assertStringContainsString('inconclusive', $xpath->evaluate('string(//*[@data-finding-id="'.$manual->getId().'"])'));
        self::assertStringContainsString('fixed', $xpath->evaluate('string(//*[@data-finding-id="'.$auto->getId().'"])'));
        self::assertStringNotContainsString('private inventory fixture', $html);
        self::assertSame(0, $xpath->query('//img')->length);
        self::assertSame($before, $this->snapshot());
    }

    public function testMachineFilterUsesTheSameA4StateInInventoryAndExport(): void
    {
        $case = $this->finding('unclassified');
        $query = '/findings?machine=open&assessment=unknown';
        $html = $this->request($query)->getContent();
        $this->assertIds([$case->getId()], $html);
        $xpath = $this->xpath($html);
        self::assertSame(1, $xpath->query('//*[@data-status-stage="Maschine"]//*[normalize-space(text())="Offen"]')->length);
        $exportLinks = $xpath->query('//footer//a[@data-shortcut-action="nav.export" and @data-export-selection]/@href');
        self::assertSame(2, $exportLinks->length);
        self::assertSame($exportLinks->item(0)->value, $exportLinks->item(1)->value);
        self::assertSame(0, $xpath->query('//header//a[@data-shortcut-action="nav.intake" or @data-shortcut-action="nav.review" or @data-shortcut-action="nav.export"]')->length);
        $export = $xpath->evaluate('string(//a[@data-export-selection]/@href)');
        self::assertStringContainsString('machine=open', $export);
        self::assertSame(200, $this->request($export)->getStatusCode());
        $this->assertIds([], $this->request('/findings?machine=confirmed')->getContent());
        self::assertSame(400, $this->request('/findings?machine=invalid')->getStatusCode());
    }

    public function testInventoryDensitySeparatesStatusColumnsAndKeepsTheCurrentFilter(): void
    {
        $finding = $this->finding('density');
        $before = $this->snapshot();
        $path = '/findings?q=density';
        $standard = $this->xpath($this->request($path)->getContent());
        self::assertSame(4, $standard->query('//main[@data-density="standard"]//td[contains(@class, "inventory-case")]//*[@data-status-stage]')->length);
        self::assertSame(0, $standard->query('//td[@data-status-stage]')->length);

        $compactPath = $standard->evaluate('string(//nav[contains(@class, "studio-list-density")]/a[contains(@href, "density=compact")]/@href)');
        $compact = $this->request($compactPath)->getContent();
        $this->assertIds([$finding->getId()], $compact);
        self::assertSame(4, $this->xpath($compact)->query('//main[@data-density="compact"]//td[@data-status-stage]')->length);
        self::assertSame(4, $this->xpath($this->request($path)->getContent())->query('//td[@data-status-stage]')->length);
        self::assertSame($before, $this->snapshot());
    }

    public function testSearchCoversTitleHostnameAndFullUrlWithLiteralSqlWildcards(): void
    {
        $title = $this->finding('TitleToken');
        $host = $this->finding('host', 'unique-host.localhost');
        $url = $this->finding('url')->setUrl('http://inventory.localhost/path/UrlToken?argument=value');
        $percent = $this->finding('percent')->setTitle('Progress 100% complete');
        $underscore = $this->finding('underscore')->setTitle('Literal_under_score');
        $this->finding('decoy')->setTitle('Progress 1000 complete LiteralXunderXscore');
        $this->entityManager->flush();
        $before = $this->snapshot();
        foreach ([
            'titletOKEN' => [$title],
            'UNIQUE-HOST' => [$host],
            'urlTOKEN?argument=VALUE' => [$url],
            '100%' => [$percent],
            '_under_' => [$underscore],
            "' OR 1=1 --" => [],
            'no-such-fixture' => [],
        ] as $query => $expected) {
            $response = $this->request('/findings?'.http_build_query(['q' => $query]));
            self::assertSame(200, $response->getStatusCode());
            $this->assertIds(array_map(static fn (Finding $case): string => $case->getId(), $expected), $response->getContent());
        }
        self::assertSame($before, $this->snapshot());
    }

    public function testFirstEventLabelsAgreeAcrossInventoryAndExport(): void
    {
        foreach (['confirmed' => 'Erstmals bestätigt', 'fixed' => 'Erstmals behoben'] as $event => $label) {
            $inventory = $this->xpath($this->request('/findings?event='.$event)->getContent());
            $option = '//select[@name="event"]/option[@value="'.$event.'" and @selected]';
            self::assertSame($label, $inventory->evaluate('normalize-space('.$option.')'));
            self::assertStringContainsString($label, $inventory->evaluate('normalize-space(//*[@data-active-filter-summary]/a[contains(@aria-label, "Ereignis")])'));
            $export = $this->xpath($this->request('/export?event='.$event)->getContent());
            self::assertSame($label, $export->evaluate('normalize-space('.$option.')'));
        }
    }

    public function testPaginationAndDetailLinksCarryTheCompleteSelectedListContext(): void
    {
        $expected = [];
        for ($index = 0; $index < 12; $index++) {
            $finding = $this->finding('page-group-'.$index);
            self::getContainer()->get(FindingService::class)->assess($finding, 'fixed');
            $finding->setContactedAt(new \DateTimeImmutable('2026-01-05'));
            $this->observation($finding, 'inconclusive');
            $expected[] = $finding->getId();
        }
        $this->finding('page-group-excluded')->setSeverity('low');
        $this->entityManager->flush();
        $query = ['q' => 'page-group', 'scope' => 'active', 'domain' => 'inventory.localhost', 'exact_domain' => '1', 'assessment' => 'fixed', 'observation' => 'inconclusive', 'contact' => 'yes', 'legacy_status' => 'fixed', 'type' => 'other', 'severity' => 'high', 'pageSize' => '10'];
        $html = $this->request('/findings?'.http_build_query($query))->getContent();
        self::assertSame(12, $this->resultCount($html));
        self::assertCount(10, $this->ids($html));
        $next = $this->xpath($html)->query('//a[@data-page="next"]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $next);
        parse_str(parse_url($next->getAttribute('href'), PHP_URL_QUERY), $nextQuery);
        self::assertEquals($query + ['page' => '2'], $nextQuery);
        $second = $this->request($next->getAttribute('href'))->getContent();
        self::assertCount(2, $this->ids($second));
        self::assertSame([], array_intersect($this->ids($html), $this->ids($second)));
        $this->assertIds($expected, $html.$second);
        $jump = $this->xpath($html)->query('//*[@data-page-jump]/input[@name="page"]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $jump);
        self::assertSame('2', $jump->getAttribute('max'));
        $chip = $this->xpath($html)->query('//*[@data-active-filter-summary]/a[contains(@href, "observation=") and not(contains(@href, "assessment="))]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $chip);
        parse_str(parse_url($chip->getAttribute('href'), PHP_URL_QUERY), $chipQuery);
        self::assertEquals(array_diff_key($query, ['assessment' => true]), $chipQuery);
        foreach (['finding-filters', 'page-size-form'] as $formId) {
            $form = $this->xpath($html)->query('//form[@id="'.$formId.'"]')->item(0);
            self::assertInstanceOf(\DOMElement::class, $form);
            self::assertSame('/findings', $form->getAttribute('action'));
            $submitted = $this->formQuery($html, $formId);
            foreach ($query as $name => $value) {
                self::assertSame($value, $submitted[$name], $formId.' '.$name);
            }
            $submitted['pageSize'] = 'all';
            $all = $this->request('/findings?'.http_build_query($submitted));
            self::assertSame(200, $all->getStatusCode());
            $this->assertIds($expected, $all->getContent());
        }
        $link = $this->xpath($second)->query('//a[starts-with(@href,"/findings/")]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $link);
        parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY), $detailQuery);
        self::assertSame('/findings', parse_url($detailQuery['return_to'], PHP_URL_PATH));
        parse_str(parse_url($detailQuery['return_to'], PHP_URL_QUERY), $returnQuery);
        self::assertEquals($nextQuery, $returnQuery);
        $detail = $this->request($link->getAttribute('href'))->getContent();
        $detailLinks = [];
        foreach ($this->xpath($detail)->query('//a[@href]') as $anchor) {
            $detailLinks[] = $anchor->getAttribute('href');
        }
        self::assertContains($detailQuery['return_to'], $detailLinks);
    }

    public function testSavedPageSizeAppliesOnlyWhenAbsentAndSurvivesInventoryNavigation(): void
    {
        for ($index = 0; $index < 27; ++$index) {
            $this->finding('preference-group-'.$index);
        }
        $before = $this->snapshot();
        self::assertCount(25, $this->ids($this->request('/findings')->getContent()));
        self::assertSame($before, $this->snapshot(), 'Reading an unset preference must not persist a default');

        $settings = self::getContainer()->get(SettingsService::class);
        $settings->save(['inventory.page_size' => '25']);
        $before = $this->snapshot();
        $response = $this->request('/findings?q=preference-group');
        self::assertSame(200, $response->getStatusCode());
        $html = $response->getContent();
        self::assertCount(25, $this->ids($html));
        self::assertSame(27, $this->resultCount($html));
        foreach (['finding-filters', 'page-size-form'] as $formId) {
            self::assertSame('25', $this->formQuery($html, $formId)['pageSize']);
        }
        $xpath = $this->xpath($html);
        foreach ($xpath->query('//a[@data-scope or @data-stat or @data-page]') as $link) {
            parse_str((string) parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
            self::assertSame('25', $query['pageSize'], $link->getAttribute('href'));
        }
        $resetPath = $xpath->evaluate('string(//a[@class="studio-list-reset"]/@href)');
        self::assertSame('/findings?pageSize=25', $resetPath, 'Reset clears filters while retaining the effective page size');
        $empty = $this->xpath($this->request('/findings?q=absent-fixture')->getContent());
        self::assertSame($resetPath, $empty->evaluate('string(//*[@data-list-empty-state="filtered"]//a/@href)'));
        $nextPath = $xpath->evaluate('string(//a[@data-page="next"]/@href)');
        $second = $this->request($nextPath)->getContent();
        self::assertCount(2, $this->ids($second));
        self::assertSame([], array_intersect($this->ids($html), $this->ids($second)));
        $detailPath = $this->xpath($second)->evaluate('string((//a[starts-with(@href,"/findings/")])[1]/@href)');
        parse_str((string) parse_url($detailPath, PHP_URL_QUERY), $detailQuery);
        self::assertSame($nextPath, $detailQuery['return_to']);
        $detail = $this->xpath($this->request($detailPath)->getContent());
        self::assertSame($nextPath, $detail->evaluate('string(//a[contains(@class,"studio-detail-back")]/@href)'));
        parse_str((string) parse_url($xpath->evaluate('string(//a[@data-export-selection]/@href)'), PHP_URL_QUERY), $exportQuery);
        self::assertSame(['scope' => 'active', 'q' => 'preference-group'], $exportQuery, 'Export carries filters, never the inventory page size');
        self::assertSame($before, $this->snapshot());

        $settings->save(['inventory.page_size' => '100']);
        $before = $this->snapshot();
        self::assertCount(27, $this->ids($this->request('/findings')->getContent()));
        self::assertCount(2, $this->ids($this->request($nextPath)->getContent()), 'An existing link must retain its explicit size after the preference changes');
        foreach (['10' => 10, '25' => 25, '50' => 27, 'all' => 27] as $size => $expectedCount) {
            $explicit = $this->request('/findings?'.http_build_query(['pageSize' => $size]))->getContent();
            self::assertCount($expectedCount, $this->ids($explicit));
            self::assertSame((string) $size, $this->formQuery($explicit, 'page-size-form')['pageSize']);
        }
        foreach (['pageSize=', 'pageSize=13', 'pageSize=25e0', 'pageSize%5B%5D=25'] as $query) {
            self::assertSame(400, $this->request('/findings?'.$query)->getStatusCode(), 'An invalid explicit page size must not fall back to the preference');
        }
        self::assertSame($before, $this->snapshot());
    }

    public function testInventoryPageSizePreferenceDoesNotChangeSharedParsingOrCompleteExports(): void
    {
        for ($index = 0; $index < 27; ++$index) {
            $this->finding('export-page-size-'.$index);
        }
        $settings = self::getContainer()->get(SettingsService::class);
        $list = self::getContainer()->get(FindingListService::class);
        $export = self::getContainer()->get(StudioExportService::class);
        $baseline = null;
        foreach (['25', '100'] as $size) {
            $settings->save(['inventory.page_size' => $size]);
            $before = $this->snapshot();
            self::assertSame($size, $list->get([], '/findings')->pagination['pageSize']);
            self::assertSame('10', $list->parse([])[2], 'Shared parse remains independent of display preferences');
            $view = $export->get(['pageSize' => '10', 'page' => '2']);
            self::assertSame(27, $view->findingCount);
            parse_str((string) parse_url($view->downloadPath, PHP_URL_QUERY), $downloadQuery);
            self::assertArrayNotHasKey('pageSize', $downloadQuery);
            self::assertArrayNotHasKey('page', $downloadQuery);
            [$filter, $notes] = $export->parse(['pageSize' => '10', 'page' => '2']);
            $json = '';
            $export->writeDownload($filter, $notes, static function (string $chunk) use (&$json): void { $json .= $chunk; });
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(27, $data['findingCount']);
            self::assertCount(27, $data['findings'], 'Export must contain the entire selection beyond the visible page');
            self::assertArrayNotHasKey('pageSize', $data['filters']);
            self::assertArrayNotHasKey('page', $data['filters']);
            unset($data['generatedAt']);
            if ($baseline === null) {
                $baseline = $data;
            } else {
                self::assertSame($baseline, $data, 'Changing the inventory preference must leave the export contract and selected records unchanged');
            }
            self::assertSame($before, $this->snapshot());
        }
    }

    public function testAssessmentContactAndNoteWritesPreserveOnlyValidatedStudioListContext(): void
    {
        $finding = $this->finding('return-context');
        $returnTo = '/findings?'.http_build_query(['scope' => 'all', 'q' => 'return & context', 'pageSize' => '25', 'page' => '2'], '', '&', PHP_QUERY_RFC3986);
        $tokens = [];
        foreach (['assessment' => ['assessment' => 'fixed'], 'mark-contacted' => [], 'notes' => ['notes' => 'Saved context note']] as $action => $fields) {
            $html = $this->request('/findings/'.$finding->getId().'?'.http_build_query(['return_to' => $returnTo]))->getContent();
            $xpath = $this->xpath($html);
            $form = $xpath->query('//form[@action="/findings/'.$finding->getId().'/'.$action.'"]')->item(0);
            self::assertInstanceOf(\DOMElement::class, $form);
            self::assertSame($returnTo, $xpath->query('.//input[@name="return_to"]', $form)->item(0)->getAttribute('value'));
            $token = $xpath->query('.//input[@name="_token"]', $form)->item(0)->getAttribute('value');
            $tokens[$action] = $token;
            $response = $this->request('/findings/'.$finding->getId().'/'.$action, 'POST', $fields + ['_token' => $token, 'return_to' => $returnTo]);
            self::assertSame(302, $response->getStatusCode());
            self::assertSame('/findings/'.$finding->getId(), parse_url($response->headers->get('Location'), PHP_URL_PATH));
            parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
            self::assertSame($returnTo, $query['return_to']);
            self::assertArrayHasKey('message', $query);
        }
        $html = $this->request('/findings/'.$finding->getId())->getContent();
        $xpath = $this->xpath($html);
        $token = $xpath->query('//form[contains(@action,"/notes")]//input[@name="_token"]')->item(0)->getAttribute('value');
        foreach (['https://outside.invalid/findings', '//outside.invalid/findings', '/legacy', '/findings/other-case', '/findings?assessment=invalid', '/findings?q%5B%5D=bad', '/findings#fragment'] as $returnTo) {
            $response = $this->request('/findings/'.$finding->getId().'/notes', 'POST', ['_token' => $token, 'notes' => 'Safe destination', 'return_to' => $returnTo]);
            self::assertSame(302, $response->getStatusCode());
            self::assertSame('/findings/'.$finding->getId(), parse_url($response->headers->get('Location'), PHP_URL_PATH));
            parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
            self::assertArrayNotHasKey('return_to', $query, $returnTo);
        }
        $before = $this->snapshot();
        foreach (['assessment' => ['assessment' => 'confirmed'], 'mark-contacted' => [], 'notes' => ['notes' => 'Do not save']] as $action => $fields) {
            self::assertSame(400, $this->request('/findings/'.$finding->getId().'/'.$action, 'POST', $fields + ['_token' => $tokens[$action], 'return_to' => ['/findings']])->getStatusCode());
            self::assertSame($before, $this->snapshot());
        }
    }

    public function testInventoryRejectsMalformedAndConflictingFiltersWithoutWrites(): void
    {
        $this->finding('invalid-query');
        $before = $this->snapshot();
        foreach (['q%5B%5D=bad', 'assessment=unknown-value', 'observation=unknown-value', 'contact=maybe', 'scope=archive', 'page=0', 'pageSize=13', 'status=new&legacy_status=fixed', 'exact_domain=1&exactDomain=0'] as $query) {
            $response = $this->request('/findings?'.$query);
            self::assertSame(400, $response->getStatusCode(), '/findings?'.$query);
            self::assertSame('text/html; charset=UTF-8', $response->headers->get('Content-Type'));
            self::assertSame($before, $this->snapshot());
        }
    }

    public function testSingleScreenshotPostsKeepScopedCsrfAndQueueResults(): void
    {
        $active = $this->finding('selected-screenshot');
        $archived = $this->finding('selected-archived-screenshot')->setStatus('discarded');
        $this->entityManager->flush();
        $xpath = $this->xpath($this->request('/findings')->getContent());
        $token = $xpath->evaluate('string(//*[@data-finding-id="'.$active->getId().'"]/@data-screenshot-token)');
        $batchToken = $xpath->evaluate('string(//*[@data-inventory-bulk]/@data-batch-token)');
        self::assertNotSame('', $token);
        self::assertNotSame('', $batchToken);
        $activePath = '/findings/'.$active->getId().'/screenshots';
        $archivedPath = '/findings/'.$archived->getId().'/screenshots';

        self::assertSame(403, $this->request($activePath, 'POST', ['_token' => $batchToken], 'application/json')->getStatusCode());
        self::assertSame(403, $this->request($activePath, 'POST', ['_token' => 'invalid'], 'application/json')->getStatusCode());
        self::assertSame(403, $this->request($archivedPath, 'POST', ['_token' => $token], 'application/json')->getStatusCode());

        // The JSON endpoint also accepts the token issued to previously rendered bulk tabs.
        $stack = self::getContainer()->get(RequestStack::class);
        $tokenRequest = Request::create('/findings');
        $tokenRequest->setSession($this->session);
        $stack->push($tokenRequest);
        try {
            $legacyToken = self::getContainer()->get(CsrfTokenManagerInterface::class)->getToken('inventory_screenshot')->getValue();
        } finally {
            $stack->pop();
        }
        self::assertSame(403, $this->request($activePath, 'POST', ['_token' => $legacyToken])->getStatusCode());
        foreach ([[$activePath, $token, 200, 'queued'], [$archivedPath, $legacyToken, 409, 'unavailable'], [$activePath, $legacyToken, 200, 'present']] as [$path, $csrf, $code, $result]) {
            $response = $this->request($path, 'POST', ['_token' => $csrf], 'application/json');
            self::assertSame($code, $response->getStatusCode());
            $body = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($result, $body['result']);
            self::assertNotSame('', $body['message']);
        }
        $jobs = $this->entityManager->getRepository(\App\Entity\ScreenshotJob::class);
        self::assertSame(1, $jobs->count(['finding' => $active]));
        self::assertSame(0, $jobs->count(['finding' => $archived]));
        $updated = $this->xpath($this->request('/findings')->getContent());
        self::assertSame(1, $updated->query('//*[@data-finding-id="'.$active->getId().'"]//*[@data-status-stage="Erfassung"]//*[normalize-space(text())="Aufnahme ausstehend"]')->length);
    }

    public function testNativeIntakePostsUseCanonicalCaseLinks(): void
    {
        $xpath = $this->xpath($this->request('/')->getContent());
        $form = $xpath->query('//form[@action="/findings"]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $form);
        $parameters = [
            '_token' => $xpath->query('.//input[@name="_token"]', $form)->item(0)->getAttribute('value'),
            'url' => 'http://native-studio.localhost/fixture',
            'annotate' => 'Keep the original studio note',
        ];
        self::assertSame(0, $xpath->query('.//input[@name="surface"]', $form)->length);
        $stored = $this->request('/findings', 'POST', $parameters);
        self::assertSame(302, $stored->getStatusCode());
        $finding = $this->entityManager->getRepository(Finding::class)->findOneBy(['url' => $parameters['url']]);
        self::assertInstanceOf(Finding::class, $finding);
        self::assertSame('/findings/'.$finding->getId(), parse_url($stored->headers->get('Location'), PHP_URL_PATH));
        $duplicate = $this->request('/findings', 'POST', array_replace($parameters, ['annotate' => 'Must not replace notes']));
        self::assertSame(302, $duplicate->getStatusCode());
        self::assertSame('/findings/'.$finding->getId(), parse_url($duplicate->headers->get('Location'), PHP_URL_PATH));
        $reloaded = $this->entityManager->find(Finding::class, $finding->getId());
        self::assertSame($parameters['annotate'], $reloaded->getPrivateNotes());
        self::assertSame(1, $this->entityManager->getRepository(\App\Entity\ScreenshotJob::class)->count(['finding' => $reloaded]));
        self::assertSame(0, $this->entityManager->getRepository(RetestRun::class)->count(['finding' => $reloaded]));
        self::assertSame(200, $this->request('/findings/'.$finding->getId())->getStatusCode());
    }

    private function finding(string $label, string $hostname = 'inventory.localhost'): Finding
    {
        $domain = $this->entityManager->getRepository(Domain::class)->findOneBy(['hostname' => $hostname]);
        if (!$domain instanceof Domain) {
            $domain = (new Domain())->setHostname($hostname)->setScheme('http');
            $this->entityManager->persist($domain);
        }
        $finding = (new Finding())->setDomain($domain)->setTitle($label)->setType('other')->setSeverity('high')
            ->setUrl('http://'.$hostname.'/fixture/'.$label)->setMethod('GET')->setStatus('new')->setPrivateNotes('private inventory fixture');
        $this->entityManager->persist($finding);
        $this->entityManager->flush();

        return $finding;
    }

    private function observation(Finding $finding, string $result): void
    {
        $run = (new RetestRun())->setFinding($finding)->setMode('browser')->setResult($result)
            ->setStartedAt(new \DateTimeImmutable('2026-01-03'))->setFinishedAt(new \DateTimeImmutable('2026-01-03'));
        $this->entityManager->persist($run);
        $this->entityManager->flush();
    }

    private function request(string $path, string $method = 'GET', array $parameters = [], string $accept = 'text/html'): Response
    {
        $request = Request::create($path, $method, $parameters, server: ['HTTP_ACCEPT' => $accept]);
        $request->setSession($this->session);
        $response = self::$kernel->handle($request);
        self::$kernel->terminate($request, $response);

        return $response;
    }

    private function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        @$document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new \DOMXPath($document);
    }

    private function ids(string $html): array
    {
        $ids = [];
        foreach ($this->xpath($html)->query('//*[@data-finding-id]') as $row) {
            $ids[] = $row->getAttribute('data-finding-id');
        }

        return $ids;
    }

    private function formQuery(string $html, string $id): array
    {
        $values = [];
        $xpath = $this->xpath($html);
        $form = $xpath->query('//form[@id="'.$id.'"]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $form);
        foreach ($xpath->query('.//input[@name]', $form) as $input) {
            if (in_array($input->getAttribute('type'), ['checkbox', 'radio'], true) && !$input->hasAttribute('checked')) continue;
            $values[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        foreach ($xpath->query('.//select[@name]', $form) as $select) {
            if ($select->hasAttribute('multiple')) {
                foreach ($xpath->query('.//option[@selected]', $select) as $selected) {
                    $values[rtrim($select->getAttribute('name'), '[]')][] = $selected->getAttribute('value');
                }
                continue;
            }
            $option = $xpath->query('.//option[@selected]', $select)->item(0) ?? $xpath->query('.//option', $select)->item(0);
            $values[$select->getAttribute('name')] = $option->getAttribute('value');
        }

        return $values;
    }

    private function assertIds(array $expected, string $html): void
    {
        $actual = $this->ids($html);
        sort($expected);
        sort($actual);
        self::assertSame($expected, $actual);
    }

    private function resultCount(string $html): int
    {
        $node = $this->xpath($html)->query('//*[@data-total-filtered]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $node);

        return (int) $node->getAttribute('data-total-filtered');
    }

    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['domain', 'finding', 'finding_assessment', 'retest_run', 'screenshot_job', 'evidence', 'setting'] as $table) {
            $snapshot[$table] = $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY id');
        }

        return $snapshot;
    }
}
