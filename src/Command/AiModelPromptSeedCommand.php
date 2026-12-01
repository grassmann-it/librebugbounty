<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\AiConnectionStore;
use App\Service\AiModelPromptStore;
use App\Service\ReportRoundCatalog;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument, InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:ai:model-prompt:seed', description: 'Seed an empty model prompt or the editor style suggestions.')]
final class AiModelPromptSeedCommand extends Command
{
    private const STYLE_DEFAULTS = [
        'writer' => [
            'de' => 'Formuliere einen neutralen, kurzen Betreff und schreibe in der Ich-Form. Stelle das Anliegen im ersten Absatz vor. Halte dich an die freigegebenen Angaben. Bitte bei unklarer Zuständigkeit um Weiterleitung. Biete am Schluss in einem kurzen Satz an, Rückfragen zu beantworten. Lass Vermutungen über Personen, Tests und Folgen weg. Für den betroffenen Parameter eignet sich zum Beispiel „Betroffen ist der URL-Parameter ‚auswahl‘ unter ‚/suche‘.“ Passe den Satz an die belegte Fundstelle an.',
            'en' => 'Use a short, neutral subject and write in the first person. State the purpose in the opening paragraph. Keep to the supplied facts. If responsibility is unclear, ask for the message to be forwarded. Close with one short sentence offering to answer questions. Omit guesses about people, tests, and impact. An affected sentence could read “The issue affects the URL parameter ‘selection’ under ‘/search’.” Adapt it to the supported location.',
        ],
        'reviewer' => [
            'de' => 'Prüfe, ob der Betreff das Anliegen neutral benennt und der Einstieg auch für eine allgemeine Kontaktstelle verständlich ist. Markiere unbelegte Behauptungen, erfundene Ergebnisse und angenommene Zuständigkeiten. Schlage bei Bedarf eine kurze konkrete Änderung vor.',
            'en' => 'Check that the subject is neutral and the opening makes sense to a general contact desk. Flag unsupported claims, invented results, and assumed responsibilities. Suggest a short, specific edit when needed.',
        ],
    ];

    public function __construct(private readonly AiConnectionStore $setup, private readonly ReportRoundCatalog $catalog,
        private readonly AiModelPromptStore $prompts)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('role', InputArgument::OPTIONAL, 'writer or reviewer')
            ->addArgument('file', InputArgument::OPTIONAL, 'Plain UTF-8 prompt addition')
            ->addOption('style-defaults', null, InputOption::VALUE_NONE, 'Seed the four empty editor style suggestions')
            ->addOption('route', null, InputOption::VALUE_REQUIRED, 'Registry profile ID')
            ->addOption('provider', null, InputOption::VALUE_REQUIRED, 'Configured provider ID')
            ->addOption('model', null, InputOption::VALUE_REQUIRED, 'Model on the configured provider');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $role = $input->getArgument('role');
        $file = $input->getArgument('file');
        $profileId = $input->getOption('route');
        $provider = $input->getOption('provider');
        $model = $input->getOption('model');
        if ($input->getOption('style-defaults')) {
            if ($role !== null || $file !== null || $profileId !== null || $provider !== null || $model !== null) {
                $output->writeln('Use --style-defaults on its own.');
                return self::INVALID;
            }
            if (!$this->prompts->available()) {
                $output->writeln('Apply the model prompt revision migration first.');
                return self::FAILURE;
            }
            try {
                $this->prompts->seedStyleSuggestions(self::STYLE_DEFAULTS);
            } catch (\DomainException) {
                $output->writeln('Could not seed the style suggestions.');
                return self::FAILURE;
            }
            $output->writeln('Seed processed. Style suggestions were added to empty entries.');
            return self::SUCCESS;
        }
        if (!in_array($role, ['writer', 'reviewer'], true)
            || $file === null || ($profileId ? ($provider || $model) : (!$provider || !$model))) {
            $output->writeln('Supply a file and select writer or reviewer with --route or with both --provider and --model.');
            return self::INVALID;
        }
        $text = is_file($file) ? @file_get_contents($file, false, null, 0, 8001) : false;
        $prompt = is_string($text) && strlen($text) <= 8000 ? trim(str_replace(["\r\n", "\r"], "\n", $text)) : '';
        if ($prompt === '') {
            $output->writeln('Supply a readable, nonempty prompt file of at most 2000 characters.');
            return self::INVALID;
        }
        if (!$this->prompts->available()) {
            $output->writeln('Apply the model prompt revision migration first.');
            return self::FAILURE;
        }

        try {
            if ($profileId) {
                $profile = $this->catalog->read()['profiles'][$profileId] ?? [];
                if (!in_array($role, $profile['roles'] ?? [], true) || str_starts_with($profile['connection']['credential'] ?? '', 'setup:')) {
                    throw new \DomainException('profile');
                }
                $this->prompts->saveCatalogPrompt($profile, $role, $prompt, $this->setup->catalogPromptRevision(), onlyIfEmpty: true);
            } else {
                $row = $this->prompts->connections()[$provider] ?? [];
                $revision = AiModelPromptStore::editorRevision($row['assignmentRevision'] ?? '', $row['promptSources'][$model][$role] ?? null);
                $this->prompts->saveModelPrompt($provider, $model, $role, $prompt, $revision, onlyIfEmpty: true);
            }
        } catch (\DomainException) {
            $output->writeln('Could not seed the prompt. Check the model, role, file and current configuration.');
            return self::FAILURE;
        }

        $output->writeln('Seed processed. A prompt was added only if that model and role had none.');
        return self::SUCCESS;
    }
}
