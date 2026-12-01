<?php

declare(strict_types=1);

namespace App\Command;

use App\Doctrine\SqliteConnection;
use App\Pipeline\Operator\ExactHost;
use App\Repository\FindingRepository;
use App\Service\{ContactRouteService, ContactSourceEvidence, DisclosureStageQueue,
    FindingFormException, RecipientDomainCheck, ReportRoundCatalog};
use App\Value\RegistrableDomain;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'app:stages:choose-contact', description: 'List contact evidence or choose a reporting route for a current run.')]
final class StageChooseContactCommand extends Command
{
    public function __construct(
        private readonly Connection $db,
        private readonly DisclosureStageQueue $stages,
        private readonly FindingRepository $findings,
        private readonly ContactRouteService $contacts,
        private readonly RecipientDomainCheck $mx,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('host', null, InputOption::VALUE_REQUIRED, 'Exact hostname.')
            ->addOption('case', null, InputOption::VALUE_REQUIRED, 'Finding ID of the lead or bundle member.')
            ->addOption('list', null, InputOption::VALUE_NONE, 'List evidence (the default without --attempt).')
            ->addOption('attempt', null, InputOption::VALUE_REQUIRED, 'Evidence attempt ID.')
            ->addOption('index', null, InputOption::VALUE_REQUIRED, 'Contact index in the attempt.')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Revision token from the listed candidate.')
            ->addOption('confirm-foreign-source', null, InputOption::VALUE_NONE, 'Confirm the use of a foreign source.')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Save the chosen route.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $host = $run = null;
        try {
            $host = ExactHost::normalize($input->getOption('host') ?? '');
            $case = self::uuid($input->getOption('case'));
            $attempt = self::uuid($input->getOption('attempt'));
            $index = $input->getOption('index');
            $revision = $input->getOption('revision');
            $confirm = $input->getOption('confirm-foreign-source');
            if ($attempt === null ? ($index !== null || $revision !== null || $input->getOption('yes') || $confirm)
                : ($input->getOption('list') || !$input->getOption('yes') || $revision === null || $revision === ''
                    || !preg_match('/^(0|[1-9][0-9]{0,3})$/D', (string)$index))) {
                throw new \InvalidArgumentException('Invalid contact choice options.');
            }

            [$run, $finding, $evidence, $listedRevision] = SqliteConnection::readTransactional(
                $this->db, function () use ($host, $case, $attempt): array {
                    if (!$this->stages->available()) throw new \DomainException('unavailable');
                    $run = $this->stages->resolveOperatorRun($host, $case);
                    $finding = $this->findings->find($case ?? $run['finding_id']) ?? throw new \DomainException('case_missing');
                    if (!DisclosureStageQueue::awaitsContact($run)) throw new \DomainException('run_changed');
                    if ($attempt !== null) return [$run, $finding, [], null];
                    return [$run, $finding, $this->contacts->stageEvidence($run, $finding),
                        DisclosureStageQueue::revision($run).':'.$this->contacts->state($finding)['revision']];
                },
            );
            $scope = ['host'=>$host, 'run_id'=>$run['id'], 'case'=>$finding->getId()];
            if ($attempt === null) {
                $caseHost = $finding->getDomain()->getHostname();
                $checks = [];
                foreach ($evidence as $candidate) {
                    $channel = $candidate['channel'];
                    $address = $channel === 'email' ? preg_replace('/^mailto:/i', '', $candidate['value']) : $candidate['value'];
                    $domain = self::domain($channel, $address);
                    $mx = $channel === 'email' ? ($checks[$domain ?? ''] ??= $this->mx->check($address, cache: false)) : null;
                    $this->line($output, $scope + [
                        'attempt'=>$candidate['attempt'], 'index'=>$candidate['index'], 'revision'=>$listedRevision,
                        'channel'=>$channel, 'address'=>$address,
                        'sources'=>array_column($candidate['proofs'], 'url'), 'foreign'=>$candidate['foreign'],
                        'foreign_own_contact'=>$candidate['foreignOwnContact'], 'domain'=>$domain,
                        'same_domain'=>$domain === null ? null
                            : (RegistrableDomain::forHost($domain) ?? $domain) === (RegistrableDomain::forHost($caseHost) ?? $caseHost),
                        'mx'=>$mx,
                    ]);
                }
                return self::SUCCESS;
            }

            [$runRevision, $routeRevision] = array_pad(explode(':', $revision, 2), 2, '');
            $run = $this->stages->chooseContact($run['finding_id'], $runRevision, [
                'case'=>$finding->getId(), 'revision'=>$routeRevision, 'attempt_id'=>$attempt, 'contact_index'=>(string)$index,
                'confirm_foreign_source'=>$confirm ? '1' : '',
            ]);
            ['channel'=>$channel, 'destination'=>$address] = $run['chosenContact'];
            $this->line($output, ['status'=>'applied'] + $scope + [
                'channel'=>$channel, 'address'=>$address, 'domain'=>self::domain($channel, $address),
                'stage'=>$run['stage'], 'state'=>$run['state'], 'reason'=>$run['reason'],
            ]);
            return self::SUCCESS;
        } catch (FindingFormException $error) {
            $code = match (true) {
                $error->conflict => 'run_changed',
                $error->getMessage() === ContactSourceEvidence::CONFIRM_REQUIRED => 'confirm_foreign_source',
                default => 'contact_unavailable',
            };
        } catch (\DomainException $error) {
            $code = preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $error->getMessage()) ? $error->getMessage() : 'unavailable';
        } catch (\InvalidArgumentException) {
            $this->line($output, ['status'=>'rejected', 'code'=>'invalid_input', 'host'=>$host, 'run_id'=>null]);
            return self::INVALID;
        } catch (DatabaseException|\JsonException) {
            $code = 'unavailable';
        }
        $this->line($output, ['status'=>'rejected', 'code'=>$code, 'host'=>$host, 'run_id'=>$run['id'] ?? null,
            'stage'=>$run['stage'] ?? null, 'state'=>$run['state'] ?? null]);
        return self::FAILURE;
    }

    private static function uuid(?string $value): ?string
    {
        if ($value === null) return null;
        if (!Uuid::isValid($value)) throw new \InvalidArgumentException('Invalid UUID.');
        return Uuid::fromString($value)->toRfc4122();
    }

    private static function domain(string $channel, string $address): ?string
    {
        return $channel === 'email' ? RecipientDomainCheck::domain($address) : ContactSourceEvidence::host($address);
    }

    private function line(OutputInterface $output, array $data): void
    {
        $output->writeln(ReportRoundCatalog::json($data), OutputInterface::OUTPUT_RAW);
    }
}
