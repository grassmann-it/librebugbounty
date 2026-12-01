<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Operator\ExactHost;
use App\Service\{DisclosureStageQueue, ReportRoundCatalog};
use Doctrine\DBAL\Exception as DatabaseException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

abstract class StageRunEditCommand extends Command
{
    protected const OPERATION = '';

    public function __construct(private readonly DisclosureStageQueue $stages)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('host', null, InputOption::VALUE_REQUIRED, 'Exact hostname.')
            ->addOption('case', null, InputOption::VALUE_REQUIRED, 'Finding ID of the lead or bundle member.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview the change (the default).')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Revision from the preview.')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Apply the change.');
    }

    protected function parameters(InputInterface $input): array
    {
        return [];
    }

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $host = null;
        $apply = $input->getOption('yes');
        try {
            $host = ExactHost::normalize($input->getOption('host') ?? '');
            $case = $input->getOption('case');
            $revision = $input->getOption('revision');
            if (($apply ? ($input->getOption('dry-run') || $revision === null || $revision === '') : $revision !== null)
                || ($case !== null && !Uuid::isValid($case))) {
                throw new \InvalidArgumentException('Invalid run edit options.');
            }
            $case = $case === null ? null : Uuid::fromString($case)->toRfc4122();
            $result = $this->stages->editOperatorRun($host, $case, static::OPERATION, $this->parameters($input), $revision);
            $this->line($output, ['status'=>$apply ? 'applied' : 'preview'] + $result);
            return self::SUCCESS;
        } catch (\InvalidArgumentException) {
            $this->line($output, ['status'=>'rejected', 'code'=>'invalid_input', 'host'=>$host, 'run_id'=>null]);
            return self::INVALID;
        } catch (\DomainException $error) {
            $code = preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $error->getMessage()) ? $error->getMessage() : 'unavailable';
        } catch (DatabaseException|\JsonException) {
            $code = 'unavailable';
        }
        $this->line($output, ['status'=>'rejected', 'code'=>$code, 'host'=>$host, 'run_id'=>null]);
        return self::FAILURE;
    }

    private function line(OutputInterface $output, array $data): void
    {
        $output->writeln(ReportRoundCatalog::json($data), OutputInterface::OUTPUT_RAW);
    }
}
