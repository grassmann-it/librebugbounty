<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\{AiConnectionStore, ReportRoundCatalog};
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class AiModelPricesCommandTest extends KernelTestCase
{
    private const KEY = 'model-price-fixture-credential';
    private const SOURCE = 'https://pricing.example.org/standard';
    private const CHECKED = '2026-11-27';
    private const ORIGINAL = ['source'=>'Fixture rate', 'checked'=>'2026-11-26', 'currency'=>'USD', 'input'=>100, 'cached'=>25, 'output'=>250];

    private string $path;
    private AiConnectionStore $store;
    private Application $application;

    protected function setUp(): void
    {
        $directory = APP_TEST_ROOT.'/model-prices-'.bin2hex(random_bytes(6));
        $this->path = $directory.'/connections.json';
        $this->store = new AiConnectionStore($directory);
        $this->store->connect('openai', self::KEY, models: ['model-a','model-b','model-c']);
        $account = $this->store->connections()['openai'];
        $this->store->assign('openai', 'model-a', ['writer'], 'Fixture prompt', self::ORIGINAL, 100000,
            $account['generation'], $account['assignmentRevision']);
        $this->application = new Application(self::bootKernel());
        self::getContainer()->set(AiConnectionStore::class, $this->store);
    }

    public function testModelPricesSaveAndReadOnlyRequestedPrices(): void
    {
        $state = $this->readFixture();
        // A price-only write must not persist an unrelated migration in the setup vault.
        $state['connections']['stepfun'] = [
            'key'=>'other-fixture-credential', 'generation'=>'1234567890abcdef',
            'endpoint'=>AiConnectionStore::PRESETS['stepfun']['base'], 'models'=>['legacy-model'],
            'rates'=>[], 'preferred'=>[], 'prompt'=>[],
        ];
        file_put_contents($this->path, ReportRoundCatalog::json($state));
        $account = $this->store->connections()['openai'];

        $command = $this->runCommand(['--set'=>['model-a,1,0.05,5','model-b,0.2,0,1.2'], '--source'=>self::SOURCE, '--checked'=>self::CHECKED]);
        self::assertSame(Command::SUCCESS, $command->getStatusCode(), $command->getErrorOutput());
        $state['connections']['openai']['rates']['model-a'] = $this->price(1000, 50, 5000);
        $state['connections']['openai']['rates']['model-b'] = $this->price(200, 0, 1200);
        self::assertSame($state, $this->readFixture());

        $readback = $this->runCommand(['models'=>['model-a','model-b']]);
        self::assertSame(Command::SUCCESS, $readback->getStatusCode(), $readback->getErrorOutput());
        self::assertSame($command->getDisplay(), $readback->getDisplay());
        self::assertStringNotContainsString(self::KEY, $readback->getDisplay());
        self::assertStringNotContainsString('Fixture prompt', $readback->getDisplay());
        self::assertSame([
            ['model'=>'model-a', 'price'=>$this->price('1.000', '0.050', '5.000')],
            ['model'=>'model-b', 'price'=>$this->price('0.200', '0.000', '1.200')],
        ], json_decode($readback->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame([['model'=>'model-c', 'price'=>null]],
            json_decode($this->runCommand(['models'=>['model-c']])->getDisplay(), true, flags: JSON_THROW_ON_ERROR));

        try {
            $this->store->assign('openai', 'model-a', ['writer'], null, self::ORIGINAL, null,
                $account['generation'], $account['assignmentRevision']);
            self::fail('A stale settings form overwrote updated prices.');
        } catch (\DomainException $exception) {
            self::assertSame('changed', $exception->getMessage());
        }
        self::assertSame($state, $this->readFixture());
    }

    public function testInvalidModelOrPriceSourceAbortsEntireBatch(): void
    {
        $before = file_get_contents($this->path);
        $base = ['--source'=>self::SOURCE, '--checked'=>self::CHECKED];
        foreach ([
            ['--set'=>['model-a,1,0.05,5','missing,0.2,0,1.2']],
            ['--set'=>['model-a,1,0.05,5','model-a,2,0.05,5']],
            ['--set'=>['model-a,1,0.0001,5']],
            ['--set'=>['model-a,0,0,5']],
            ['--set'=>['model-a,1,0,5'], '--checked'=>'2026-02-29'],
            ['--set'=>['model-a,1,0,5'], '--source'=>'https://pricing.example.org/'.self::KEY],
        ] as $arguments) {
            $command = $this->runCommand($arguments + $base);
            self::assertSame(Command::INVALID, $command->getStatusCode());
            self::assertSame('', $command->getDisplay());
            self::assertStringNotContainsString(self::KEY, $command->getErrorOutput());
            self::assertSame($before, file_get_contents($this->path));
        }
    }

    public function testLegacyModelRolesStayIntact(): void
    {
        $state = $this->readFixture();
        unset($state['connections']['openai']['modelRoles']);
        file_put_contents($this->path, ReportRoundCatalog::json($state));
        $arguments = ['--source'=>self::SOURCE, '--checked'=>self::CHECKED];
        $blocked = $this->runCommand(['--set'=>['model-b,1,0,5']] + $arguments);
        self::assertSame(Command::INVALID, $blocked->getStatusCode());
        self::assertStringContainsString('would assign model roles', $blocked->getErrorOutput());
        self::assertSame($state, $this->readFixture());

        $saved = $this->runCommand(['--set'=>['model-a,1,0,5']] + $arguments);
        self::assertSame(Command::SUCCESS, $saved->getStatusCode(), $saved->getErrorOutput());
        $state['connections']['openai']['rates']['model-a'] = $this->price(1000, 0, 5000);
        self::assertSame($state, $this->readFixture());
    }

    private function runCommand(array $arguments): CommandTester
    {
        $tester = new CommandTester($this->application->find('app:ai:model-prices'));
        $tester->execute(['provider'=>'openai'] + $arguments, ['capture_stderr_separately'=>true]);
        return $tester;
    }

    private function readFixture(): array
    {
        return json_decode(file_get_contents($this->path), true, flags: JSON_THROW_ON_ERROR);
    }

    private function price(int|string $input, int|string $cached, int|string $output): array
    {
        return ['source'=>self::SOURCE, 'checked'=>self::CHECKED, 'currency'=>'USD', 'input'=>$input, 'cached'=>$cached, 'output'=>$output];
    }
}
