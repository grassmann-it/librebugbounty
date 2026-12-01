<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\{Finding, FindingClaim};
use App\Service\{BrowserDiagnostics, ErrorLeadReview, FindingAnalysisObservation, FindingFormException};
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:cribrum:error-lead-accept', description: 'Offene Error-Lead-Vorschläge mit SQL-Kontext prüfen und übernehmen.')]
final class ErrorLeadAcceptCommand extends Command
{
    private const CATEGORIES = ['sql_injection', 'sql_query'];

    public function __construct(private readonly EntityManagerInterface $entities, private readonly ErrorLeadReview $review)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('category', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'sql_injection oder sql_query (mehrfach möglich)')
            ->addOption('host', null, InputOption::VALUE_REQUIRED, 'Auf diesen Host einschränken')
            ->addOption('min-confidence', null, InputOption::VALUE_REQUIRED, 'Mindestkonfidenz zwischen 0 und 1', '0.8')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Nur die Vorschau anzeigen')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Die angezeigten Vorschläge übernehmen');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $categories = $input->getOption('category') ?: self::CATEGORIES;
        $confidence = $input->getOption('min-confidence');
        $host = $input->getOption('host');
        $host = $host === null ? null : strtolower(rtrim(trim($host), '.'));
        if (array_diff($categories, self::CATEGORIES) || !is_numeric($confidence)
            || (float)$confidence < 0 || (float)$confidence > 1 || $host === '') {
            $io->error('Erwartet werden SQL-Kategorien, eine Konfidenz zwischen 0 und 1 und optional ein Host.');
            return Command::INVALID;
        }

        $db = $this->entities->getConnection();
        if (!$db->fetchOne("SELECT 1 FROM sqlite_master WHERE name='error_lead_proposal'")) {
            $io->error('Die Error-Lead-Migration fehlt.');
            return Command::FAILURE;
        }
        $findingIds = $db->fetchFirstColumn("SELECT DISTINCT f.id FROM error_lead_proposal p
            JOIN http_observation o ON o.id=p.observation_id
            JOIN finding f ON f.id=o.finding_id JOIN domain d ON d.id=f.domain_id
            WHERE p.decision IS NULL AND p.state='suspected' AND p.category IN (?)
                AND p.confidence >= CAST(? AS REAL) AND (? IS NULL OR lower(rtrim(d.hostname,'.'))=?)
            ORDER BY d.hostname,f.id", [$categories, $confidence, $host, $host], [ArrayParameterType::STRING]);
        $preview = $pending = [];
        foreach ($findingIds as $findingId) {
            $finding = $this->entities->find(Finding::class, $findingId);
            if (!$finding instanceof Finding) continue;
            foreach ($this->review->open($finding) as $row) {
                if (!$row['can_accept'] || $row['state'] !== 'suspected'
                    || !in_array($row['category'], $categories, true) || (float)$row['confidence'] < (float)$confidence) continue;
                $pending[$findingId][] = $row;
                $preview[] = [$finding->getDomain()->getHostname(), $row['category'], (string)$row['confidence'],
                    self::quote($finding, $row['evidence_span']['quote'])];
            }
            $this->entities->clear();
        }
        $io->table(['Host', 'Kategorie', 'Konfidenz', 'Zitat'], $preview);
        if (!$pending || $input->getOption('dry-run')) return Command::SUCCESS;
        if (!$input->getOption('yes')) {
            if (!$input->isInteractive()) {
                $io->error('Für die Übernahme im nichtinteraktiven Betrieb ist --yes erforderlich.');
                return Command::INVALID;
            }
            if (!$io->confirm('Diese Vorschläge übernehmen?', false)) return Command::SUCCESS;
        }

        $accepted = $changed = 0;
        foreach ($pending as $findingId => $rows) {
            $finding = $this->entities->find(Finding::class, $findingId);
            if (!$finding instanceof Finding) {
                $changed += count($rows);
                continue;
            }
            $revisions = [];
            foreach ($rows as $row) {
                $claim = $row['category'] === 'sql_injection' ? FindingClaim::SQL_SUSPICION : 'information_disclosure';
                try {
                    $revisions[$claim] = $db->transactional(function () use ($db, $finding, $row, $revisions, $claim): string {
                        $this->review->decide($finding, (string)$row['id'], $revisions[$claim] ?? (string)$row['revision'], true);
                        return (string)($db->fetchOne('SELECT revision FROM finding_claim WHERE finding_id=? AND claim=?',
                            [$finding->getId(), $claim]) ?: 0);
                    });
                    ++$accepted;
                } catch (FindingFormException) {
                    ++$changed;
                }
            }
            $this->entities->clear();
        }
        $io->writeln(sprintf('%d übernommen, %d geändert oder ohne aktuellen Beleg.', $accepted, $changed));
        return $changed === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    private static function quote(Finding $finding, string $quote): string
    {
        $url = $finding->getPocUrl();
        $quote = html_entity_decode($quote, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $quote = str_replace([$url, rawurlencode($url), urlencode($url), str_replace('/', '\\/', $url)], '[URL]', $quote);
        $quote = preg_replace('~(?:https?://|www\\.)[^\\s<>"\\x27]+~i', '[URL]', $quote) ?? '';
        $quote = BrowserDiagnostics::redactObservationText($quote, FindingAnalysisObservation::protectedValues($finding));
        $quote = trim(preg_replace('/[\\p{Cc}\\p{Cf}\\s]+/u', ' ', $quote) ?? '');
        return OutputFormatter::escape(mb_strimwidth($quote, 0, 100, '…', 'UTF-8'));
    }
}
