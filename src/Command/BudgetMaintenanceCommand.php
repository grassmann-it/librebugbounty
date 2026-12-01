<?php

declare(strict_types=1);

namespace App\Command;

use App\Doctrine\SqliteConnection;
use App\Service\ReportRoundCatalog;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

abstract class BudgetMaintenanceCommand extends Command
{
    public function __construct(protected readonly Connection $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview the changes (the default).')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Revision reported by the preview.')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Apply the approved revision.');
    }

    abstract protected function parameters(InputInterface $input): array;

    abstract protected function plan(array $parameters): array;

    abstract protected function apply(array $plan, int $now): void;

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $apply = $input->getOption('yes');
            $expected = $input->getOption('revision');
            if ($apply ? ($input->getOption('dry-run') || !preg_match('/^[a-f0-9]{64}$/D', $expected ?? '')) : $expected !== null) {
                throw new \InvalidArgumentException('invalid_revision_options');
            }
            $parameters = $this->parameters($input);
            $operation = $this->getName();
            $read = function () use ($operation, $parameters): array {
                $plan = $this->plan($parameters);
                $revision = hash('sha256', ReportRoundCatalog::json([$operation, $parameters, $plan]));
                return [$plan, $revision];
            };
            if ($apply) {
                [$plan, $revision] = $this->db->transactional(function () use ($read, $operation, $expected): array {
                    $this->db->executeStatement('UPDATE disclosure_budget SET limit_microusd=limit_microusd WHERE 0');
                    [$plan, $revision] = $read();
                    if (!hash_equals($revision, $expected)) throw new \DomainException('revision_changed');
                    if ($plan['items']) {
                        $now = time();
                        $this->apply($plan, $now);
                        $this->db->insert('disclosure_budget_audit', [
                            'operation'=>$operation, 'revision'=>$revision, 'created_at'=>$now,
                            'plan'=>ReportRoundCatalog::json($plan),
                        ]);
                    }
                    return [$plan, $revision];
                });
            } else {
                [$plan, $revision] = SqliteConnection::readTransactional($this->db, $read);
            }
            $this->line($output, ['status'=>$apply ? 'applied' : 'preview', 'revision'=>$revision] + $plan);
            return self::SUCCESS;
        } catch (\InvalidArgumentException $error) {
            $this->line($output, ['status'=>'rejected', 'code'=>$this->errorCode($error)]);
            return self::INVALID;
        } catch (\DomainException $error) {
            $this->line($output, ['status'=>'rejected', 'code'=>$this->errorCode($error)]);
        } catch (DatabaseException|\JsonException) {
            $this->line($output, ['status'=>'rejected', 'code'=>'unavailable']);
        }
        return self::FAILURE;
    }

    protected static function id(string $value): string
    {
        if (!Uuid::isValid($value)) throw new \InvalidArgumentException('invalid_id');
        return Uuid::fromString($value)->toRfc4122();
    }

    private function errorCode(\Exception $error): string
    {
        $code = $error->getMessage();
        return preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code) ? $code : 'unavailable';
    }

    private function line(OutputInterface $output, array $data): void
    {
        $output->writeln(ReportRoundCatalog::json($data), OutputInterface::OUTPUT_RAW);
    }
}
