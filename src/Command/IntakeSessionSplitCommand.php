<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\IntakeActivityService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'app:intake:session-split', description: 'Preview or split the intake cases of one session at a given time.')]
final class IntakeSessionSplitCommand extends Command
{
    public function __construct(private readonly IntakeActivityService $activity)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('session', null, InputOption::VALUE_REQUIRED, 'ID of the session to split.')
            ->addOption('at', null, InputOption::VALUE_REQUIRED, 'ISO time with an explicit UTC offset or Z, e.g. 2026-11-29T21:48:00+01:00.')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Write the split after backing up the database.')
            ->setHelp('Cases recorded before the split time stay in the original session. Cases recorded at or after it go into the later session. At the start of a recorded merge, preserved case order resolves captures in the same second. Run without --apply to preview the counts, and back up the SQLite database before applying.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $id = $input->getOption('session');
        $at = $this->parseTime($input->getOption('at'));
        if (!is_string($id) || !Uuid::isValid($id) || $at === null) {
            $io->error('Pass --session=<UUID> and --at=<ISO timestamp with offset or Z>.');
            return Command::INVALID;
        }

        $id = Uuid::fromString($id)->toRfc4122();
        $apply = $input->getOption('apply');
        $io->note('Back up the SQLite database before using --apply.');
        try {
            $plan = $this->activity->splitSession($id, $at, $apply);
        } catch (\DomainException $error) {
            $io->error($error->getMessage());
            return Command::FAILURE;
        }

        $io->text(sprintf('%s at %s', $apply ? 'Session split applied' : 'Dry run', $at->format(DATE_ATOM)));
        $io->text(sprintf('%s keeps %d case(s). %s receives %d case(s).',
            $id, $plan['olderCount'], $plan['newerId'] ?? 'A new session', $plan['newerCount']));

        return Command::SUCCESS;
    }

    private function parseTime(?string $value): ?\DateTimeImmutable
    {
        if ($value === null || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)$/D', $value, $parts)) {
            return null;
        }
        $format = isset($parts[1]) && $parts[1] !== '' ? '!Y-m-d\TH:i:sP' : '!Y-m-d\TH:iP';
        $at = \DateTimeImmutable::createFromFormat($format, $value);

        return $at !== false && \DateTimeImmutable::getLastErrors() === false ? $at : null;
    }
}
