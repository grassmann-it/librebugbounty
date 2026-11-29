<?php

namespace App\Tests;

use App\Service\CodeGeneration;
use PHPUnit\Framework\TestCase;

final class CodeGenerationTest extends TestCase
{
    private string $directory;
    private float $seconds = 100;

    protected function setUp(): void
    {
        $this->directory = APP_TEST_ROOT.'/generation';
        mkdir($this->directory.'/.git/refs/heads', 0700, true);
        mkdir($this->directory.'/migrations');
        mkdir($this->directory.'/build');
    }

    protected function tearDown(): void
    {
        (new \Symfony\Component\Filesystem\Filesystem())->remove($this->directory);
    }

    public function testResolvesCommitAndCachesChecksForTenSeconds(): void
    {
        file_put_contents($this->directory.'/.git/HEAD', "ref: refs/heads/deploy\n");
        $ref = $this->directory.'/.git/refs/heads/deploy';
        file_put_contents($ref, str_repeat('a', 40));
        $service = $this->code();
        $initial = $service->current();
        file_put_contents($ref, str_repeat('b', 40));
        $this->seconds += 9.9;
        self::assertSame($initial, $service->current());
        $this->seconds += 0.1;
        $deployed = $service->current();
        self::assertNotSame($initial, $deployed);

        // Packing refs or switching to detached HEAD does not change the commit.
        file_put_contents($this->directory.'/.git/packed-refs', str_repeat('b', 40)." refs/heads/deploy\n");
        unlink($ref);
        $this->seconds += 10;
        self::assertSame($deployed, $service->current());
        file_put_contents($this->directory.'/.git/HEAD', str_repeat('b', 40));
        $this->seconds += 10;
        self::assertSame($deployed, $service->current());
    }

    public function testTracksWorktreeRefsAndAlsoDetectsMigrationDependencyAndCacheChanges(): void
    {
        $worktree = $this->directory.'/worktree';
        mkdir($worktree.'/migrations', 0700, true);
        mkdir($this->directory.'/.git/worktrees/deploy', 0700, true);
        file_put_contents($worktree.'/.git', 'gitdir: ../.git/worktrees/deploy');
        file_put_contents($this->directory.'/.git/worktrees/deploy/commondir', '../..');
        file_put_contents($this->directory.'/.git/worktrees/deploy/HEAD', 'ref: refs/heads/deploy');
        $ref = $this->directory.'/.git/refs/heads/deploy';
        file_put_contents($ref, str_repeat('a', 40));
        $service = new CodeGeneration($worktree, $this->directory.'/build', fn (): float => $this->seconds);
        $last = $service->current();
        foreach ([
            fn () => file_put_contents($ref, str_repeat('c', 40)),
            fn () => touch($worktree.'/migrations/Version20261126000000.php'),
            fn () => touch($worktree.'/composer.lock', 1000),
            function (): void {
                rename($this->directory.'/build', $this->directory.'/old-build');
                mkdir($this->directory.'/build');
            },
        ] as $deployStep) {
            $deployStep();
            $this->seconds += 10;
            $next = $service->current();
            self::assertNotSame($last, $next);
            $last = $next;
        }
    }

    private function code(): CodeGeneration
    {
        return new CodeGeneration($this->directory, monotonicSeconds: fn (): float => $this->seconds);
    }
}
