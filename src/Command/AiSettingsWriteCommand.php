<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\{ConsoleOutputInterface, OutputInterface};
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

abstract class AiSettingsWriteCommand extends Command
{
    final public function run(InputInterface $input, OutputInterface $output): int
    {
        try {
            return parent::run($input, $output);
        } catch (ExceptionInterface) {
            $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $error->writeln('Check the command options shown in --help.');
            return self::FAILURE;
        }
    }

    #[AsEventListener(event: ConsoleEvents::TERMINATE, priority: -127)]
    final public function suppressFailedCommandLog(ConsoleTerminateEvent $event): void
    {
        // Symfony's ErrorListener logs raw arguments even when the command handles its own error.
        if ($event->getExitCode() !== self::SUCCESS && $event->getCommand()?->getName() === $this->getName()) {
            $event->stopPropagation();
        }
    }
}
