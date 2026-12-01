<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Operator\ExactHost;
use App\Service\DisclosureStageQueue;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'app:disclosure:bundle-mailboxes', description: 'Offene Disclosure-Läufe nach Domain, Betreiber und Mailbox bündeln')]
final class DisclosureBundleMailboxesCommand extends Command
{
    public function __construct(private readonly DisclosureStageQueue $stages)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Sammelläufe und betroffene Entwürfe anzeigen.')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'Geprüfte Zuordnung übernehmen.')
            ->addOption('bundle-note', null, InputOption::VALUE_REQUIRED, 'Einzeiliger Hinweis für den Empfänger einer Plattform-Sammelmail.')
            ->addOption('bundle-sequence', null, InputOption::VALUE_REQUIRED, 'Teil/AnzahlTeile/WebsitesGesamt für Meldungen zur selben Software an dasselbe Postfach, z. B. 2/3/8.')
            ->addOption('host', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Gruppen mit diesem Host auswählen.')
            ->addOption('hold', null, InputOption::VALUE_NONE, 'Mitgliedschaften übernehmen und Leads vor dem Schreiben anhalten.')
            ->addOption('group', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Lead-Lauf-ID aus der Vorschau mit --hold, wiederholbar.')
            ->addOption('lead', null, InputOption::VALUE_REQUIRED, 'Exakter Host des führenden Laufs für eine manuelle Sammelmail.')
            ->addOption('member', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Exakter Host eines Mitglieds, wiederholbar.')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Begründung für die manuelle Zuordnung.')
            ->addOption('platform-recipient', null, InputOption::VALUE_REQUIRED, 'Auf der Plattform veröffentlichte Empfängeradresse.')
            ->addOption('platform-source', null, InputOption::VALUE_REQUIRED, 'HTTPS-Kontaktseite, Impressum oder Disclosure-Seite mit sichtbarer Empfängeradresse. FAQ oder AGB sind mit einer Adresse der Plattform-Domain zulässig.')
            ->addOption('member-evidence', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'HOST=HTTPS-URL einer Seite des jeweiligen Hosts mit sichtbarem Plattformhinweis. Für Lead und jedes Mitglied angeben.');
        $this->setHelp(<<<'HELP'
            Automatische Sammelläufe anzeigen und ausgewählte Leads beim Bündeln anhalten
              %command.full_name% --hold --dry-run
              %command.full_name% --hold --group=LEAD-LAUF-ID

            Manuelle Sammelmail mit belegtem Postfach oder verifiziertem Betreiber
              %command.full_name% --lead=a-shop.example --member=b-tyres.test --reason="Gemeinsames veröffentlichtes Postfach" --dry-run

            Manuelle Plattform-Sammelmail. Die Belegseiten der Kundendomains müssen die Plattform dem Shop zuordnen, etwa mit „Shop powered by …“.
              %command.full_name% --lead=shop1.nl --member=shop2.nl --member=shop3.nl --reason="Gemeinsame Plattform" --platform-recipient=support@platform.example --platform-source=https://platform.example/contact --member-evidence=shop1.nl=https://shop1.nl/colofon --member-evidence=shop2.nl=https://shop2.nl/colofon --member-evidence=shop3.nl=https://shop3.nl/colofon --dry-run

            Zum interaktiven Übernehmen denselben Befehl ohne --dry-run ausführen.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->stages->available()) return self::FAILURE;
        $hold = $input->getOption('hold');
        $dryRun = $input->getOption('dry-run');
        try {
            $hosts = array_map(ExactHost::normalize(...), $input->getOption('host'));
            $groups = array_unique(array_map(static function (string $id): string {
                if (!Uuid::isValid($id)) throw new \InvalidArgumentException('--group erwartet eine exakte Lead-Lauf-ID.');
                return Uuid::fromString($id)->toRfc4122();
            }, $input->getOption('group')));
            $lead = $input->getOption('lead');
            $members = $input->getOption('member');
            $reason = $input->getOption('reason');
            $platformRecipient = $input->getOption('platform-recipient');
            $platformSource = $input->getOption('platform-source');
            $memberEvidence = $input->getOption('member-evidence');
            $bundleNote = $input->getOption('bundle-note');
            $sequence = $input->getOption('bundle-sequence');
            $bundleSequence = null;
            if ($sequence !== null) {
                $numbers = array_map(static fn (string $number): int|false =>
                    filter_var($number, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]), explode('/', $sequence));
                if (count($numbers) !== 3 || in_array(false, $numbers, true)) {
                    throw new \InvalidArgumentException('--bundle-sequence erwartet Teil/AnzahlTeile/WebsitesGesamt, z. B. 2/3/8.');
                }
                $bundleSequence = array_combine(['part','parts','totalSites'], $numbers);
            }
            if ($bundleNote !== null && ($platformRecipient === null || $platformSource === null)) {
                throw new \InvalidArgumentException('--bundle-note braucht --platform-recipient und --platform-source.');
            }
            $manual = null;
            if ($lead !== null || $members || $reason !== null || $platformRecipient !== null || $platformSource !== null || $memberEvidence || $bundleSequence !== null) {
                if ($lead === null || (!$members && ($bundleSequence['parts'] ?? 1) === 1) || trim($reason ?? '') === '' || $hosts) {
                    throw new \InvalidArgumentException('Für die manuelle Zuordnung sind --lead, --member und --reason gemeinsam erforderlich. --host gehört zum automatischen Modus.');
                }
                $manual = ['lead'=>$lead, 'members'=>$members, 'reason'=>$reason];
                if ($bundleSequence !== null) $manual['bundleSequence'] = $bundleSequence;
                if ($platformRecipient !== null || $platformSource !== null || $memberEvidence) {
                    $manual += compact('platformRecipient', 'platformSource', 'memberEvidence', 'bundleNote');
                }
            }
            if ($groups && (!$hold || $manual !== null)) {
                throw new \InvalidArgumentException('--group erfordert --hold im automatischen Modus.');
            }
            if ($hold && $manual === null && !$groups && !$dryRun) {
                throw new \InvalidArgumentException('Wähle die Gruppen mit --group oder verwende --hold --dry-run für eine Vorschau.');
            }
            $preview = $this->stages->bundleMailboxesPreview($hosts, $manual, $hold, $groups);
        } catch (\InvalidArgumentException $error) {
            $output->writeln(OutputFormatter::escape($error->getMessage()));
            return self::INVALID;
        } catch (\DomainException $error) {
            $output->writeln(OutputFormatter::escape($error->getMessage()));
            return self::FAILURE;
        }
        if (isset($preview['manual'])) {
            $selection = $preview['manual'];
            $output->writeln(OutputFormatter::escape(sprintf('Manuelle Zuordnung | Target %d | %s', $selection['target'], $selection['reason'])));
            $output->writeln(OutputFormatter::escape('  Ziel-Empfänger '.($selection['recipient'] ?? 'offen (Kontaktwahl des Leads)')));
            if (isset($selection['recipientSource'])) {
                $output->writeln(OutputFormatter::escape('  '.$selection['recipientSource'].' | '.$selection['recipientQuote']));
            }
            if (isset($selection['bundleNote'])) $output->writeln(OutputFormatter::escape('  Hinweis im Sammeltext · '.$selection['bundleNote']));
            if (isset($selection['bundleSequence'])) {
                ['part'=>$part, 'parts'=>$parts, 'totalSites'=>$totalSites] = $selection['bundleSequence'];
                $output->writeln(sprintf('  Teil %d von %d (insgesamt %d Websites)', $part, $parts, $totalSites));
            }
            foreach ($selection['evidence'] as $member => $proof) {
                $description = match ($proof['type']) {
                    'operator' => 'Betreiber '.$proof['operator'].' ('.$proof['name'].') | '
                        .implode(' | ', array_column([...$proof['leadHost'], ...$proof['memberHost']], 'source')),
                    'platform' => $proof['source'].' | '.$proof['quote'],
                    default => $proof['lead']['destination'].' | '.$proof['lead']['source'].' | '.$proof['member']['source'],
                };
                $output->writeln(OutputFormatter::escape('  '.$member.' | '.$description));
            }
            foreach ($preview['existingDrafts'] as $draft) {
                $output->writeln(OutputFormatter::escape(sprintf('  Gmail-Entwurf %s %s (%s)',
                    $draft['host'], $draft['draft_id'], $draft['recipient'])));
            }
        }
        foreach ($preview['groups'] as $lead => $group) {
            $output->writeln(OutputFormatter::escape(sprintf('Lead %s %s (%s)', $group['host'], $lead, $group['finding'])));
            if ($group['evidenceLead'] !== null) {
                $output->writeln(OutputFormatter::escape(sprintf('  Erster bestätigter Nachweis %s', $group['evidenceLead'])));
            }
            foreach ($group['sources'] as $id => $source) {
                $action = $source['plan']['action'];
                $output->writeln(OutputFormatter::escape(sprintf('  %s %s (%s) %s',
                    $source['host'], $id, $source['finding'], $hold && $action === 'redraft' ? 'member' : $action)));
            }
            foreach ($group['initial']['duplicates'] as $finding => $duplicate) {
                $output->writeln(OutputFormatter::escape(sprintf('  %s duplicate_finding %s', $finding, $duplicate['findingId'])));
            }
            foreach ($group['restored'] as $finding) {
                $output->writeln(OutputFormatter::escape(sprintf('  %s wiederhergestellt', $finding)));
            }
            foreach ($group['standalone'] as $finding => $case) {
                $output->writeln(OutputFormatter::escape(sprintf('  %s %s als eigener Lauf zur Kontaktwahl', $finding, $case['host'])));
            }
            foreach (isset($preview['manual']) ? [] : $group['drafts'] as $id => $draft) {
                $output->writeln(OutputFormatter::escape(sprintf('  Gmail-Entwurf %s %s', $id, $draft['draftId'])));
            }
        }
        if ($hold) {
            foreach ($preview['protected'] as $id => $entry) {
                $reason = match ($entry['reason']) {
                    'gmail' => 'Gmail-Entwurf oder offener Gmail-Versuch',
                    'contacted' => 'Kontakt bereits erfolgt',
                    default => 'Besitz oder Claim',
                };
                $output->writeln(OutputFormatter::escape(sprintf('Geschützt %s (%s) | %s', $entry['host'], $id, $reason)));
            }
            $output->writeln(sprintf('%d Sammelläufe zum Übernehmen und Anhalten. %d geschützt.',
                count($preview['groups']), count($preview['protected'])));
            if (!$dryRun && $preview['protected']) {
                $output->writeln('Geschützte Auswahl. Es wurden keine Sammelläufe übernommen.');
                return self::FAILURE;
            }
        } else {
            $this->writeInventory($preview, $output);
        }
        if ($dryRun || (!$preview['groups'] && empty($preview['sent']))) return self::SUCCESS;
        $yes = $input->getOption('yes');
        if (!$yes && $bundleNote !== null) return self::SUCCESS;
        if (!$yes && !$input->isInteractive()) return self::INVALID;
        $prompt = $hold ? 'Angezeigte Sammelläufe übernehmen und anhalten? [j/N] ' : 'Angezeigte Sammelläufe und Folgefälle übernehmen? [j/N] ';
        $question = new ConfirmationQuestion($prompt, false, '/^(?:y(?:es)?|j(?:a)?)$/iD');
        if (!$yes && !$this->getHelper('question')->ask($input, $output, $question)) return self::SUCCESS;
        try {
            $applied = $this->stages->bundleMailboxes($preview, $hosts, $manual, $hold, $groups);
        } catch (\DomainException | \InvalidArgumentException $error) {
            $output->writeln(OutputFormatter::escape($error->getMessage()));
            return self::FAILURE;
        }
        $output->writeln(sprintf($hold ? '%d Sammelläufe übernommen und angehalten.' : '%d Sammelläufe und Folgefälle aktualisiert.', $applied));
        return self::SUCCESS;
    }

    private function writeInventory(array $preview, OutputInterface $output): void
    {
        $output->writeln(sprintf('Plattform-Sammelläufe: %d', array_sum(array_map('count', $preview['platforms']))));
        foreach ($preview['platforms'] as $domain => $groups) {
            foreach ($groups as $id => $tenants) {
                $output->writeln(OutputFormatter::escape(sprintf('  %s (%s) | %s', $domain, $id, implode(', ', array_unique($tenants)))));
            }
        }
        $output->writeln(sprintf('Plattform-Verdacht: %d Domains, %d Läufe', count($preview['suspected']), array_sum(array_map('count', $preview['suspected']))));
        foreach ($preview['suspected'] as $domain => $runs) {
            $output->writeln(OutputFormatter::escape(sprintf('  %s | %s', $domain, self::runs($runs))));
        }
        $output->writeln(sprintf('Plattform-Mischgruppen: %d', count($preview['mixed'])));
        foreach ($preview['mixed'] as $id => $mixedHosts) {
            $output->writeln(OutputFormatter::escape(sprintf('  %s | %s', $id, implode(', ', $mixedHosts))));
        }
        foreach ($preview['sent'] as $group) {
            $output->writeln(OutputFormatter::escape('Bereits Kontakt erfolgt | Offen '.self::runs($group['runs']).' | Gesendet '.self::runs($group['sent'])));
        }
        $output->writeln(sprintf('Duplikate entfernt %d | Befunde wiederhergestellt %d | Läufe zusammengelegt %d | Läufe vorher %d / nachher %d | Betroffene Gmail-Entwürfe %d',
            $preview['duplicates'], $preview['restored'], $preview['merged'], $preview['before'], $preview['after'], $preview['drafts']));
        $output->writeln(sprintf('Davon als eigene Läufe wiederhergestellt %d', $preview['standalone']));
    }

    private static function runs(array $runs): string
    {
        return implode(', ', array_map(static fn (string $id, string $host): string => "$host ($id)", array_keys($runs), $runs));
    }
}
