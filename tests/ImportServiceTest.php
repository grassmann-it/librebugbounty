<?php

namespace App\Tests;

use App\Entity\Domain;
use App\Entity\Finding;
use App\Entity\ScreenshotJob;
use App\Service\ImportService;
use Doctrine\ORM\Events;

final class ImportServiceTest extends DatabaseTestCase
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
        $existing = (new Domain())->setHostname('existing.example');
        $this->entityManager->persist($existing);
        $this->entityManager->flush();

        $result = self::getContainer()->get(ImportService::class)->importTxt($tmp);

        self::assertSame(1, $result->domainsCreated);
        self::assertSame(1, $result->findingsCreated);
        self::assertSame(4, $result->skipped);
        self::assertCount(4, $result->errors);
        self::assertContains('Line 5 has no hostname.', $result->errors);
        self::assertSame(2, $this->entityManager->getRepository(Domain::class)->count([]));
        $unchanged = $this->entityManager->find(Domain::class, $existing->getId());
        self::assertFalse($unchanged->isAuthorized());
        self::assertSame(1, $this->entityManager->getRepository(Finding::class)->count([]));
    }

    public function testOneFailedRowRollsBackDomainAndFindingWrites(): void
    {
        $tmp = tempnam(APP_TEST_ROOT, 'import-');
        file_put_contents($tmp, <<<TXT
rolled-back.example | other | medium | https://rolled-back.example/ | token | token
committed.example | other | medium | https://committed.example/ | token | token
TXT);
        // Fail after the domain and the new finding with its job have each flushed.
        $this->entityManager->getEventManager()->addEventListener([Events::postFlush], new class {
            private int $flushes = 0;

            public function postFlush(): void
            {
                if (++$this->flushes === 2) {
                    throw new \RuntimeException('Fixture failure after finding flush.');
                }
            }
        });

        $result = self::getContainer()->get(ImportService::class)->importTxt($tmp);

        self::assertSame(1, $result->domainsCreated);
        self::assertSame(1, $result->findingsCreated);
        self::assertSame(1, $result->skipped);
        self::assertSame(['Line 1: Fixture failure after finding flush.'], $result->errors);
        $connection = $this->entityManager->getConnection();
        self::assertSame(['committed.example'], $connection->fetchFirstColumn('SELECT hostname FROM domain'));
        self::assertSame(['https://committed.example/'], $connection->fetchFirstColumn('SELECT url FROM finding'));
        self::assertSame(1, $this->entityManager->getRepository(ScreenshotJob::class)->count([]));
    }
}
