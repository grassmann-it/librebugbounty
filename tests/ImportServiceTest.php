<?php

namespace App\Tests;

use App\Service\DomainService;
use App\Service\FindingService;
use App\Service\ImportService;
use App\Service\ValidationService;

final class ImportServiceTest extends UnitTestCase
{
    public function testImportTxtValidatesUrlBeforeCreatingOrAuthorizingDomains(): void
    {
        $tmp = tempnam(APP_TEST_ROOT, 'import-');
        file_put_contents($tmp, <<<TXT
# comment
mismatch.example | reflected_xss | medium | https://other.example/search | token | token
existing.example | reflected_xss | medium | https://other.example/search | token | token
malformed.example | reflected_xss | medium | https://malformed.example:invalid/search | token | token
 | reflected_xss | medium | https://hostless.example/search | token | token
example.com | reflected_xss | medium | https://example.com/search?q=token | token | token
TXT);

        $repos = $this->createRepositories();
        $entityManager = $this->createEntityManagerMock();
        $this->wirePersistCallbacks($entityManager, $repos['domains'], $repos['evidence'], $repos['findings'], $repos['retestRuns']);

        $validation = new ValidationService($this->createValidator());
        $domains = new DomainService($repos['domains'], $entityManager, $validation);
        $existing = $domains->upsertDomain('existing.example')->domain;
        $service = new ImportService(
            new FindingService(
                $domains,
                $repos['findings'],
                $entityManager,
                $validation,
                $this->storage,
            ),
        );

        $result = $service->importTxt($tmp);

        self::assertSame(1, $result->domainsCreated);
        self::assertSame(1, $result->findingsCreated);
        self::assertSame(4, $result->skipped);
        self::assertCount(4, $result->errors);
        self::assertContains('Line 5 has no hostname.', $result->errors);
        self::assertCount(2, $repos['domains']->findAllOrdered());
        self::assertFalse($existing->isAuthorized());
        self::assertCount(1, $repos['findings']->findByDomainAndStatus());
    }
}
