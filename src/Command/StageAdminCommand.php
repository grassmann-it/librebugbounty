<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\{DisclosureStageAdmin, ReportRoundCatalog};
use Doctrine\DBAL\Exception as DatabaseException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

abstract class StageAdminCommand extends Command
{
    public function __construct(protected readonly DisclosureStageAdmin $admin)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('yes', null, InputOption::VALUE_NONE, 'Apply the change after checking the current revision.');
    }

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $apply = $input->getOption('yes');
        $exit = self::SUCCESS;
        try {
            $result = ['status'=>$apply ? 'applied' : 'preview'] + $this->runAdmin($input, $apply);
        } catch (\InvalidArgumentException) {
            $result = ['status'=>'invalid_input'];
            $exit = self::INVALID;
        } catch (\DomainException $error) {
            $code = $error->getMessage();
            $result = ['status'=>preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code) ? $code : 'stages_admin_unavailable'];
            $exit = self::FAILURE;
        } catch (DatabaseException | \JsonException) {
            $result = ['status'=>'stages_admin_unavailable'];
            $exit = self::FAILURE;
        }

        $output->writeln(ReportRoundCatalog::json($result), OutputInterface::OUTPUT_RAW);
        return $exit;
    }

    abstract protected function runAdmin(InputInterface $input, bool $apply): array;

    protected static function runId(mixed $value): string
    {
        if (!is_string($value) || !Uuid::isValid($value)) throw new \InvalidArgumentException('A run UUID is required.');
        return Uuid::fromString($value)->toRfc4122();
    }

    protected static function previewRevision(InputInterface $input, bool $apply): ?string
    {
        $revision = $input->getOption('revision');
        if ($apply ? !is_string($revision) || preg_match('/^[a-f0-9]{64}$/D', $revision) !== 1 : $revision !== null) {
            throw new \InvalidArgumentException('Apply with --yes and the preview revision.');
        }
        return $revision;
    }
}
