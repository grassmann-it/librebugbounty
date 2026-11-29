<?php

namespace App\Tests;

use App\Entity\Domain;
use App\Entity\Finding;
use App\Service\SettingsService;
use Symfony\Component\HttpFoundation\Request;

final class FindingSearchTest extends DatabaseTestCase
{
    public function testSearchesHostTitleAndIdWithLiteralTermsAndMinimalFields(): void
    {
        $first = $this->finding('alpha.example.test', 'Spring 20%_off!', 1);
        $second = $this->finding('beta.example.test', 'Spring 20XXoff!', 2);
        $this->entityManager->flush();

        $match = ['id' => $first->getId(), 'host' => 'alpha.example.test', 'title' => 'Spring 20%_off!'];
        foreach ([' ALPHA.EXAMPLE ', '20%_OFF!', strtoupper($first->getId()), substr($first->getId(), 0, 12)] as $query) {
            self::assertSame(['items' => [$match], 'nextPage' => null], $this->search(['q' => $query]));
        }
        self::assertSame([$second->getId(), $first->getId()], array_column($this->search(['q' => 'spring'])['items'], 'id'));
        foreach (['', '   ', 'private note', 'url-only'] as $query) {
            self::assertSame(['items' => [], 'nextPage' => null], $this->search(['q' => $query]));
        }
    }

    public function testStoredLimitsBoundPaginationAndValidateInput(): void
    {
        $settings = self::getContainer()->get(SettingsService::class);
        $settings->save(['palette.search_page_size' => '2', 'palette.search_max_pages' => '2', 'palette.search_query_length' => '36']);
        $findings = [];
        foreach (range(1, 5) as $index) {
            $findings[] = $this->finding('page'.$index.'.example.test', 'Paged case', $index);
        }
        $this->entityManager->flush();

        $first = $this->search(['q' => 'Paged']);
        $second = $this->search(['q' => 'Paged', 'page' => '2']);
        self::assertSame(2, $first['nextPage']);
        self::assertSame([$findings[4]->getId(), $findings[3]->getId()], array_column($first['items'], 'id'));
        self::assertNull($second['nextPage']);
        self::assertSame([$findings[2]->getId(), $findings[1]->getId()], array_column($second['items'], 'id'));

        foreach ([['page' => '0'], ['page' => '3'], ['page' => '1.5'], ['page' => ['1']], ['q' => ['bad']], ['q' => "\xff"]] as $input) {
            self::assertArrayHasKey('error', $this->search($input, 400));
        }
        self::assertArrayHasKey('items', $this->search(['q' => str_repeat('ä', 36)]));
        self::assertStringContainsString('36', $this->search(['q' => str_repeat('ä', 37)], 400)['error']);

        $settings->save(['palette.search_page_size' => '0', 'palette.search_max_pages' => '1000', 'palette.search_query_length' => '2']);
        self::assertSame(['page_size' => 8, 'max_pages' => 10, 'query_length' => 120], $settings->paletteSearchLimits());
    }

    public function testCaseAndDomainRestrictionsCannotLeakIntoResultsOrPagination(): void
    {
        $allowed = $this->finding('allowed.example.test', 'Shared title', 1);
        $domainCheck = $this->finding('check.example.test', 'Shared title', 2);
        $domainContact = $this->finding('contact.example.test', 'Shared title', 3);
        $closed = $this->finding('closed.example.test', 'Shared title', 4);
        $caseCheck = $this->finding('case-check.example.test', 'Shared title', 5);
        $caseContact = $this->finding('case-contact.example.test', 'Shared title', 6);
        $archived = $this->finding('archive.example.test', 'Shared title', 7)->setStatus('discarded');
        $this->entityManager->flush();
        $db = $this->entityManager->getConnection();
        foreach ([[$domainCheck, 1, 0], [$domainContact, 0, 1]] as [$finding, $checks, $contact]) {
            $db->insert('domain_work_restriction', [
                'hostname' => $finding->getDomain()->getHostname(),
                'checks_blocked' => $checks,
                'contact_blocked' => $contact,
                'changed_at' => '2026-10-01',
            ]);
        }
        foreach ([[$closed, 'closed', 0, 0], [$caseCheck, 'active', 1, 0], [$caseContact, 'active', 0, 1]] as [$finding, $pursuit, $checks, $contact]) {
            $db->insert('finding_follow_up', [
                'finding_id' => $finding->getId(),
                'pursuit' => $pursuit,
                'checks_blocked' => $checks,
                'contact_blocked' => $contact,
                'changed_at' => '2026-10-01',
            ]);
        }

        self::getContainer()->get(SettingsService::class)->save(['palette.search_page_size' => '1']);
        $result = $this->search(['q' => 'Shared title', 'scope' => 'all']);
        self::assertSame([$allowed->getId()], array_column($result['items'], 'id'));
        self::assertNull($result['nextPage']);
        foreach ([$domainCheck, $domainContact, $closed, $caseCheck, $caseContact, $archived] as $finding) {
            self::assertSame([], $this->search(['q' => $finding->getId()])['items']);
            self::assertSame([], $this->search(['q' => $finding->getDomain()->getHostname()])['items']);
        }
    }

    private function search(array $query, int $status = 200): array
    {
        $response = self::$kernel->handle(Request::create('/api/findings/search?'.http_build_query($query)));
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function finding(string $host, string $title, int $day): Finding
    {
        $domain = (new Domain())->setScheme('https')->setHostname($host);
        $finding = (new Finding())->setDomain($domain)->setTitle($title)->setType('synthetic')
            ->setUrl('https://'.$host.'/url-only')->setPrivateNotes('private note')
            ->setSubmittedAt(new \DateTimeImmutable(sprintf('2026-10-%02d', $day)));
        $this->entityManager->persist($domain);
        $this->entityManager->persist($finding);

        return $finding;
    }
}
