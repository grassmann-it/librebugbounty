<?php

namespace App\Tests;

use App\Dto\RetestResultData;
use App\Entity\Finding;
use App\Service\BrowserRetestClientInterface;
use App\Service\BrowserScreenshotClientInterface;
use App\Service\EvidenceStorageInterface;
use App\Service\FindingDetailService;
use App\Service\FindingProblemCauseNormalizer;
use App\Service\FindingProblemService;
use App\Service\RetestService;
use App\Service\ScreenshotComparisonService;
use App\Service\StoredImageInspector;
use App\Service\SettingsService;
use App\Tests\Support\StudioDiagnosticsFixture;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class StudioDiagnosticsTest extends DatabaseTestCase
{
    private array $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $retest = $this->createMock(BrowserRetestClientInterface::class);
        $retest->expects(self::never())->method('retest');
        self::getContainer()->set(BrowserRetestClientInterface::class, $retest);
        $capture = $this->createMock(BrowserScreenshotClientInterface::class);
        $capture->expects(self::never())->method('capture');
        $capture->expects(self::never())->method('waitUntilReady');
        self::getContainer()->set(BrowserScreenshotClientInterface::class, $capture);
        $this->fixture = StudioDiagnosticsFixture::seed($this->entityManager, self::getContainer()->get(EvidenceStorageInterface::class));
        $this->entityManager->clear();
    }

    public function testComparisonDefaultsToRecordedBasisAndNewestEvidenceEvenWhenUnavailable(): void
    {
        $before = $this->snapshot();
        $view = self::getContainer()->get(FindingDetailService::class)->get($this->fixture['affected']);
        $comparison = self::getContainer()->get(ScreenshotComparisonService::class)->get($view, []);
        self::assertSame($this->fixture['images']['basis'], $comparison->before['evidence']->getId());
        self::assertSame($this->fixture['images']['invalid'], $comparison->after['evidence']->getId());
        self::assertSame('invalid', $comparison->after['problem']);
        self::assertFalse($comparison->after['available']);
        self::assertSame($this->fixture['images']['basis'], $comparison->basisId());
        $xpath = $this->xpath($this->request('/findings/'.$this->fixture['affected']));
        self::assertSame(2, $xpath->query('//*[@data-comparison-side]')->length);
        self::assertSame(1, $xpath->query('//*[@data-comparison-side="before"]//*[@data-assessment-basis]')->length);
        self::assertSame(0, $xpath->query('//*[@data-comparison-side="after"]//img')->length);
        self::assertSame(1, $xpath->query('//*[@data-comparison-side="after"]//*[@data-comparison-missing and not(@hidden)]')->length);
        self::assertSame($before, $this->snapshot());
    }

    public function testExplicitSelectionIsNativeGetAndDoesNotPreselectAssessmentOrChangeExportBasis(): void
    {
        $before = $this->snapshot();
        $query = http_build_query(['compare_before' => $this->fixture['images']['newer'], 'compare_after' => $this->fixture['images']['latest'], 'return_to' => '/errors?kind=screenshot']);
        $xpath = $this->xpath($this->request('/findings/'.$this->fixture['affected'].'?'.$query));
        self::assertSame('get', $xpath->evaluate('string(//form[@data-comparison-form]/@method)'));
        self::assertSame($this->fixture['images']['newer'], $xpath->evaluate('string(//*[@data-comparison-side="before"]/@data-evidence-id)'));
        self::assertSame($this->fixture['images']['latest'], $xpath->evaluate('string(//*[@data-comparison-side="after"]/@data-evidence-id)'));
        self::assertStringContainsString('Screenshot-Auftrag', $xpath->evaluate('string(//*[@data-comparison-side="before"])'));
        self::assertSame(0, $xpath->query('//form[@id="assessment-form"]//option[@selected and @value!=""]')->length);
        self::assertSame(2, $xpath->query('//*[@data-comparison-side]//img[starts-with(@src, "/artifacts/")]')->length);
        $response = $this->request('/export/download?profile=report&screenshots=basis&format=zip');
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($response->getFile()->getPathname()));
        try {
            $manifest = json_decode($zip->getFromName('manifest.json'), true, 512, JSON_THROW_ON_ERROR);
            $record = array_values(array_filter($manifest['findings'], fn (array $f): bool => $f['url'] === $this->entityManager->find(Finding::class, $this->fixture['affected'])->getUrl()))[0];
            self::assertCount(1, $record['screenshots']);
            $basis = $this->entityManager->find(\App\Entity\Evidence::class, $this->fixture['images']['basis']);
            self::assertSame($basis->getSha256(), $record['screenshots'][0]['actualSha256']);
        } finally {
            $zip->close();
            @unlink($response->getFile()->getPathname());
        }
        self::assertSame($before, $this->snapshot());
    }

    public function testInvalidAndForeignImageSelectionsAreRejectedWithoutWrites(): void
    {
        $before = $this->snapshot();
        foreach ([
            ['compare_before' => ['array']], ['compare_after' => 'https://outside.invalid/image.png'],
            ['compare_before' => $this->fixture['images']['basis'], 'compare_after' => $this->fixture['images']['basis']],
        ] as $query) self::assertSame(400, $this->request('/findings/'.$this->fixture['affected'].'?'.http_build_query($query))->getStatusCode());
        self::assertSame(400, $this->request('/findings/'.$this->fixture['archived'].'?compare_before='.$this->fixture['images']['basis'])->getStatusCode());
        self::assertSame($before, $this->snapshot());
    }

    public function testDefaultNewestImageUsesKnownCaptureTimeBeforeStorageTime(): void
    {
        $image = $this->entityManager->find(\App\Entity\Evidence::class, $this->fixture['images']['newer']);
        $finding = $this->entityManager->find(Finding::class, $this->fixture['affected']);
        $this->entityManager->persist((new \App\Entity\ScreenshotJob())->setFinding($finding)->setUrl($finding->getUrl())->setStatus('available')
            ->setRequestedAt(new \DateTimeImmutable('2026-10-10'))->setCapturedAt(new \DateTimeImmutable('2026-10-10'))->setScreenshotPath($image->getFilePath()));
        $this->entityManager->flush();
        $view = self::getContainer()->get(FindingDetailService::class)->get($finding->getId());
        $comparison = self::getContainer()->get(ScreenshotComparisonService::class)->get($view, []);
        self::assertSame($this->fixture['images']['basis'], $comparison->before['evidence']->getId());
        self::assertSame($this->fixture['images']['newer'], $comparison->after['evidence']->getId());
    }

    public function testMissingSelectedImageAndInsufficientEvidenceRemainExplicit(): void
    {
        $response = $this->request('/findings/'.$this->fixture['affected'].'?'.http_build_query(['compare_after' => $this->fixture['images']['missing']]));
        $xpath = $this->xpath($response);
        self::assertSame(0, $xpath->query('//*[@data-comparison-side="after"]//img')->length);
        self::assertSame(1, $xpath->query('//*[@data-comparison-side="after"]//*[@data-comparison-missing and not(@hidden)]')->length);
        $archived = $this->xpath($this->request('/findings/'.$this->fixture['archived']));
        self::assertSame(0, $archived->query('//form[@data-comparison-form]')->length);
        self::assertStringContainsString('mindestens zwei', $archived->evaluate('string(//*[@data-screenshot-comparison])'));
    }

    public function testUnknownOrResetDecisionDoesNotBorrowAnEarlierBasis(): void
    {
        $finding = $this->entityManager->find(Finding::class, $this->fixture['affected']);
        $this->entityManager->getConnection()->executeStatement('UPDATE finding SET manual_assessment = NULL, assessed_at = NULL WHERE id = ?', [$finding->getId()]);
        $this->entityManager->refresh($finding);
        $view = self::getContainer()->get(FindingDetailService::class)->get($finding->getId());
        self::assertNull(self::getContainer()->get(ScreenshotComparisonService::class)->get($view, [])->basisId());
        $finding->setManualAssessment('confirmed', null, new \DateTimeImmutable('2026-10-01 12:00:00'));
        $this->entityManager->flush();
        $view = self::getContainer()->get(FindingDetailService::class)->get($finding->getId());
        $cancelled = new \App\Dto\FindingDetailView(
            finding: $view->finding,
            evidence: $view->evidence,
            runs: $view->runs,
            currentRuns: $view->currentRuns,
            screenshotJobs: $view->screenshotJobs,
            assessments: $view->assessments,
            screenshots: $view->screenshots,
            assessmentState: $view->assessmentState,
            cancelledAssessmentIds: [$this->fixture['assessment'] => 'reset'],
        );
        self::assertNull(self::getContainer()->get(ScreenshotComparisonService::class)->get($cancelled, [])->basisId());
    }

    public function testOverviewUsesReadableCurrentImagesRatherThanHistoricalDamageOrJobStatus(): void
    {
        $before = $this->snapshot();
        $view = self::getContainer()->get(FindingProblemService::class)->get([]);
        self::assertSame(['all' => 4, 'screenshot' => 1, 'missing' => 2, 'technical' => 2], $view['counts']);
        self::assertSame(4, $view['total']);
        self::assertCount(4, array_unique(array_column($view['rows'], 'id')));
        self::assertContains($this->fixture['recovered'], array_column($view['rows'], 'id'));
        $affected = array_values(array_filter($view['rows'], fn (array $r): bool => $r['id'] === $this->fixture['affected']))[0];
        self::assertSame('Die Aufnahme konnte nicht abgeschlossen werden.', $affected['problems']['screenshot']['message']);
        self::assertSame('Die technische Prüfung konnte nicht abgeschlossen werden.', $affected['problems']['technical']['message']);
        self::assertArrayNotHasKey('missing', $affected['problems']);
        $response = $this->request('/errors');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $xpath = $this->xpath($response);
        self::assertSame(4, $xpath->query('//*[@data-error-case]')->length);
        self::assertSame('2', $xpath->evaluate('string(//*[@data-error-cause="other"]/summary/*[@data-error-group-count])'));
        self::assertSame('2', $xpath->evaluate('string(//*[@data-error-cause="missing-image"]/summary/*[@data-error-group-count])'));
        self::assertSame(0, $xpath->query('//*[@data-error-cause or @data-error-case or @data-error-log][@open]')->length);
        self::assertSame(3, $xpath->query('//*[@data-error-log]//pre')->length);
        self::assertSame(0, $xpath->query('//pre[not(ancestor::details[@data-error-log])]')->length);
        self::assertStringContainsString('Die Aufnahme konnte nicht abgeschlossen werden.', $xpath->evaluate('string(//*[@data-problem-kind="screenshot"]//*[@data-error-log]//pre)'));
        self::assertStringNotContainsString('failure 3', $response->getContent());
        self::assertSame(1, $xpath->query('//*[@data-error-cause="missing-image"]//form[@data-recovery-filtered]')->length);
        self::assertSame(0, $xpath->query('//*[@id="error-markup" or @id="untrusted"]')->length);
        self::assertSame(3, $xpath->query('//form[@method="post"]')->length);
        self::assertSame(0, $xpath->query('//img')->length);
        self::assertSame($before, $this->snapshot());
    }

    public function testErrorOverviewTranslatesTheStoredFixedStatus(): void
    {
        $id = $this->fixture['technical'];
        $this->entityManager->getConnection()->update('finding', ['status' => 'fixed'], ['id' => $id]);
        $xpath = $this->xpath($this->request('/errors?kind=technical'));
        self::assertSame('Keine aufgezeichnete manuelle Bewertung · Behoben', $xpath->evaluate('string(//*[@data-error-case="'.$id.'"]/header/span)'));
    }

    public function testFiltersSearchAndPaginationRetainOneCasePerRow(): void
    {
        $service = self::getContainer()->get(FindingProblemService::class);
        foreach (['screenshot' => 1, 'missing' => 2, 'technical' => 2] as $kind => $count) {
            $view = $service->get(['kind' => $kind]);
            self::assertSame($count, $view['total']);
        }
        self::assertSame(1, $service->get(['q' => 'TECHNICAL ONLY'])['total']);
        self::assertSame(0, $service->get(['q' => '%no_match%'])['total']);
        foreach (range(1, 12) as $i) {
            $copy = $this->entityManager->find(Finding::class, $this->fixture['technical']);
            $new = (new Finding())->setDomain($copy->getDomain())->setTitle('Pagination '.$i)->setType('stored-case')->setUrl('https://diagnostics.invalid/page-'.$i);
            $this->entityManager->persist($new);
            $this->entityManager->persist((new \App\Entity\RetestRun())->setFinding($new)->setResult('error')->setErrorMessage('page.goto: Timeout 45000ms exceeded.'));
        }
        $this->entityManager->flush();
        $first = $service->get(['pageSize' => '10']);
        $second = $service->get(['pageSize' => '10', 'page' => '2']);
        self::assertSame(16, $first['total']);
        self::assertCount(10, $first['rows']);
        self::assertCount(6, $second['rows']);
        self::assertSame([], array_values(array_intersect(array_column($first['rows'], 'id'), array_column($second['rows'], 'id'))));
        self::assertSame(1, $service->get(['page' => '999'])['page']);
        self::assertSame(2, $service->get(['page' => '999', 'pageSize' => '10'])['page']);
        self::assertSame(12, $first['groups']['timeout']['count']);
        self::assertCount(12, array_merge($first['groups']['timeout']['rows'], $second['groups']['timeout']['rows']));
        self::assertSame(2, $first['groups']['missing-image']['count']);
        $overview = $this->xpath($this->request('/errors?pageSize=10'));
        $groupUrl = $overview->evaluate('string(//*[@data-error-cause="timeout"]//a[@data-error-cause-filter]/@href)');
        self::assertStringContainsString('cause=timeout', $groupUrl);
        $group = $this->xpath($this->request($groupUrl));
        self::assertSame(1, $group->query('//*[@data-error-cause and @open]')->length);
        self::assertSame(10, $group->query('//*[@data-error-cause="timeout"]//*[@data-error-case]')->length);
        $next = $group->evaluate('string(//a[@data-page="next"]/@href)');
        $secondPage = $this->xpath($this->request($next));
        self::assertSame(2, $secondPage->query('//*[@data-error-cause="timeout"]//*[@data-error-case]')->length);
        self::assertSame(1, $secondPage->query('//*[@data-error-cause]')->length);

        $filtered = $this->xpath($this->request('/errors?kind=technical&q=Pagination&pageSize=10&page=2&cause=timeout'));
        $missing = $filtered->evaluate('string(//a[@data-error-filter="missing"]/@href)');
        parse_str(parse_url($missing, PHP_URL_QUERY), $query);
        self::assertEquals(['kind' => 'missing', 'q' => 'Pagination', 'pageSize' => '10', 'page' => '1'], $query);
    }

    public function testOneCaseWithDifferentCausesAppearsInBothGroups(): void
    {
        $connection = $this->entityManager->getConnection();
        $id = $this->fixture['affected'];
        $connection->executeStatement('UPDATE screenshot_job SET error_message = ? WHERE finding_id = ? AND status = ?', ['Screenshot was black.', $id, 'failed']);
        $connection->executeStatement('UPDATE retest_run SET error_message = NULL, http_status = 403 WHERE finding_id = ?', [$id]);
        $before = $this->snapshot();

        $xpath = $this->xpath($this->request('/errors?q=fixture'));
        self::assertSame('1 betroffene Fälle', $xpath->evaluate('string(//*[@data-error-total])'));
        self::assertSame(1, $xpath->query('//*[@data-error-cause="empty-screenshot"]//*[@data-error-case="'.$id.'"]//*[@data-problem-kind="screenshot"]')->length);
        self::assertSame(1, $xpath->query('//*[@data-error-cause="http-status"]//*[@data-error-case="'.$id.'"]//*[@data-problem-kind="technical"]')->length);
        self::assertSame(1, $xpath->query('//*[@data-error-cause="http-status"]//p[.="HTTP 403"]')->length);
        self::assertSame(0, $xpath->query('//*[@data-error-cause="http-status"]//*[@data-error-log]')->length);
        self::assertSame($before, $this->snapshot());
    }

    public function testKindCauseAndBulkRecoveryMatchTheSameProblem(): void
    {
        $db = $this->entityManager->getConnection();
        $id = $this->fixture['affected'];
        $db->update('screenshot_job', ['error_message' => 'page.goto: Timeout 45000ms exceeded'], ['finding_id' => $id, 'status' => 'failed']);
        $db->update('retest_run', ['error_message' => 'net::ERR_CERT_DATE_INVALID'], ['finding_id' => $id]);
        $service = self::getContainer()->get(FindingProblemService::class);

        $technical = $service->get(['kind' => 'technical', 'q' => 'fixture']);
        self::assertSame(['tls'], array_keys($technical['groups']));
        self::assertSame(1, $technical['groups']['tls']['count']);
        self::assertSame([$id], array_column($technical['rows'], 'id'));
        self::assertSame(['technical'], array_keys($technical['rows'][0]['problems']));
        self::assertSame(0, $service->get(['kind' => 'technical', 'cause' => 'timeout'])['total']);
        self::assertSame(1, $service->get(['kind' => 'screenshot', 'cause' => 'timeout'])['total']);

        $archived = $this->fixture['archived'];
        $finding = $this->entityManager->find(Finding::class, $archived);
        $failed = (new \App\Entity\RetestRun())->setFinding($finding)->setResult('error')->setErrorMessage('net::ERR_CERT_DATE_INVALID');
        $this->entityManager->persist($failed);
        $this->entityManager->flush();
        $recovery = self::getContainer()->get(\App\Service\MissingImageRecoveryService::class);
        $tls = $service->get(['cause' => 'tls']);
        self::assertSame(2, $tls['groups']['tls']['count']);
        self::assertContains($archived, array_column($tls['rows'], 'id'));
        self::assertSame(['queued' => 0, 'alreadyActive' => 0, 'skipped' => 0], $recovery->recover(['cause' => 'tls']));
    }

    public function testNavigationAndCallLogSecretsAreAbsentFromStoredDiagnosticsAndEntireHtml(): void
    {
        $db = $this->entityManager->getConnection();
        $id = $this->fixture['technical'];
        $finding = $this->entityManager->find(Finding::class, $id);
        $secretUrl = 'https://diagnostics.invalid/report?ticket=FIXTURE_QUERY_SECRET';
        $log = "page.goto: net::ERR_CERT_DATE_INVALID at ".$secretUrl."\nCall log:\n  navigating to ".$secretUrl."\nAuthorization: Bearer FIXTURE_BEARER_SECRET";
        $run = self::getContainer()->get(RetestService::class)->recordBrowserResult($finding, new RetestResultData(
            'error', finalUrl: $secretUrl, errorMessage: $log,
            raw: ['classificationReason' => $log, 'callLog' => $log, 'screenshotCaptureError' => $log, 'consoleLogs' => ['FIXTURE_CONSOLE_SECRET']],
        ));
        $stored = $db->fetchAssociative('SELECT error_message, raw_result FROM retest_run WHERE id=?', [$run->getId()]);
        self::assertSame('tls', $stored['error_message']);
        self::assertSame('tls', json_decode($stored['raw_result'], true)['screenshotCaptureError']);
        self::assertStringNotContainsString('FIXTURE_', $stored['raw_result']);

        // Seed the same strings as retained data from before sanitization.
        $db->update('retest_run', ['error_message' => $log, 'raw_result' => json_encode(['callLog' => $log, 'screenshotCaptureError' => $log])], ['id' => $run->getId()]);
        $db->update('screenshot_job', ['error_message' => $log, 'capture_metadata' => json_encode(['navigationError' => $log])], ['finding_id' => $this->fixture['affected'], 'status' => 'failed']);
        $db->update('finding', ['url' => $secretUrl], ['id' => $this->fixture['archived']]);
        $this->entityManager->clear();
        foreach (['/errors', '/findings/'.$id, '/findings/'.$this->fixture['affected']] as $path) {
            $response = $this->request($path);
            self::assertSame(200, $response->getStatusCode());
            self::assertStringNotContainsString('FIXTURE_', $response->getContent(), $path);
        }
        self::assertSame(2, $this->xpath($this->request('/errors?cause=tls'))->query('//*[@data-error-log]//pre[.="TLS oder Zertifikat"]')->length);
    }

    public function testMalformedFiltersAndPostRequestsCannotTriggerWork(): void
    {
        $before = $this->snapshot();
        foreach (['kind=unknown', 'kind[]=missing', 'page=-1', 'pageSize=all', 'q[]=x', 'cause=unknown', 'cause[]=timeout'] as $query) self::assertSame(400, $this->request('/errors?'.$query)->getStatusCode());
        self::assertSame(405, $this->request('/errors', 'POST')->getStatusCode());
        self::assertSame($before, $this->snapshot());
    }

    public function testNewPendingAttemptsReplaceHistoricalErrorsButNotMissingFileProblems(): void
    {
        $finding = $this->entityManager->find(Finding::class, $this->fixture['affected']);
        $this->entityManager->persist((new \App\Entity\ScreenshotJob())->setFinding($finding)->setUrl($finding->getUrl())->setStatus('queued')->setActiveKey($finding->getId()));
        $this->entityManager->persist((new \App\Entity\RetestRun())->setFinding($finding)->setResult('pending'));
        $this->entityManager->flush();
        $service = self::getContainer()->get(FindingProblemService::class);
        self::assertSame(['screenshot' => 0, 'technical' => 1], $service->currentCounts());
        self::assertSame(['all' => 3, 'screenshot' => 0, 'missing' => 2, 'technical' => 1], $service->get([])['counts']);
    }

    public function testReadOnlyServicesNeverFlushPendingManagedChanges(): void
    {
        $before = $this->snapshot();
        $finding = $this->entityManager->find(Finding::class, $this->fixture['affected']);
        $finding->setPrivateNotes('Pending note, not saved');
        $view = self::getContainer()->get(FindingDetailService::class)->get($finding->getId());
        self::getContainer()->get(ScreenshotComparisonService::class)->get($view, []);
        self::getContainer()->get(FindingProblemService::class)->get([]);
        self::getContainer()->get(FindingProblemService::class)->currentCounts();
        self::assertSame($before, $this->snapshot());
    }

    public function testStatusCountsUseLatestAttemptsWithoutReadingImageFiles(): void
    {
        $storage = $this->createMock(EvidenceStorageInterface::class);
        $storage->expects(self::never())->method('exists');
        $storage->expects(self::never())->method('read');
        $service = new FindingProblemService($this->entityManager->getConnection(), new StoredImageInspector($storage), self::getContainer()->get(SettingsService::class), new FindingProblemCauseNormalizer());
        self::getContainer()->set(FindingProblemService::class, $service);
        self::assertSame(['screenshot' => 1, 'technical' => 2], $service->currentCounts());
        $xpath = $this->xpath($this->request('/status'));
        self::assertSame('1', $xpath->evaluate('string(//a[@data-health-errors="screenshot"])'));
        self::assertSame('2', $xpath->evaluate('string(//a[@data-health-errors="technical"])'));
        foreach (['screenshot', 'technical', 'missing'] as $kind) self::assertSame('/errors?kind='.$kind, $xpath->evaluate('string(//a[@data-health-errors="'.$kind.'"]/@href)'));
    }

    public function testDetailPreservesSafeErrorListReturnContext(): void
    {
        $xpath = $this->xpath($this->request('/errors?kind=technical&q=fixture&cause=other'));
        $link = $xpath->evaluate('string(//a[@data-error-detail]/@href)');
        self::assertNotSame('', $link);
        $detail = $this->xpath($this->request($link));
        self::assertStringContainsString('Zur Fehlerübersicht', $detail->evaluate('string(//a[contains(@class,"studio-detail-back")])'));
        self::assertStringStartsWith('/errors?', $detail->evaluate('string(//a[contains(@class,"studio-detail-back")]/@href)'));
        self::assertStringContainsString('cause=other', $detail->evaluate('string(//a[contains(@class,"studio-detail-back")]/@href)'));
        $unsafe = $this->xpath($this->request('/findings/'.$this->fixture['affected'].'?'.http_build_query(['return_to' => '//outside.invalid/errors'])));
        self::assertSame('/findings', $unsafe->evaluate('string(//a[contains(@class,"studio-detail-back")]/@href)'));
    }

    private function request(string $path, string $method = 'GET'): Response
    {
        return self::$kernel->handle(Request::create($path, $method));
    }

    private function xpath(Response $response): \DOMXPath
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $document = new \DOMDocument();
        @$document->loadHTML($response->getContent());
        return new \DOMXPath($document);
    }

    private function snapshot(): array
    {
        $rows = [];
        foreach (['finding', 'finding_assessment', 'finding_review_acknowledgement', 'finding_assessment_reset', 'screenshot_job', 'retest_run', 'evidence', 'setting'] as $table) {
            $rows[$table] = $this->entityManager->getConnection()->fetchAllAssociative('SELECT * FROM '.$table.' ORDER BY rowid');
        }
        $storage = self::getContainer()->get(EvidenceStorageInterface::class);
        foreach ($storage->listPaths() as $path) $rows['files'][$path] = hash('sha256', $storage->read($path));
        return $rows;
    }
}
