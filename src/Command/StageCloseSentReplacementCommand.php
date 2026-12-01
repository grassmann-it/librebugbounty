<?php

declare(strict_types=1);

namespace App\Command;

use App\Pipeline\Operator\ExactHost;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\{InputInterface, InputOption};

#[AsCommand(name: 'app:stages:close-sent-replacement', description: 'Close a replacement run whose original draft was sent.')]
final class StageCloseSentReplacementCommand extends StageAdminCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('host', null, InputOption::VALUE_REQUIRED, 'Exact lead host.')
            ->addOption('run-id', null, InputOption::VALUE_REQUIRED, 'UUID of the replacement run.')
            ->addOption('revision', null, InputOption::VALUE_REQUIRED, 'Run revision returned by the preview.')
            ->addOption('draft-id', null, InputOption::VALUE_REQUIRED, 'Draft ID returned by the preview.')
            ->addOption('message-id', null, InputOption::VALUE_REQUIRED, 'Original draft message ID returned by the preview.')
            ->addOption('sent-message-id', null, InputOption::VALUE_REQUIRED, 'Sent evidence message ID returned by the preview, when present.')
            ->addOption('confirm-sent', null, InputOption::VALUE_NONE, 'Confirm the send, including a pending replacement with local Sent evidence.');
    }

    protected function runAdmin(InputInterface $input, bool $apply): array
    {
        $expected = [];
        foreach (['revision'=>'revision', 'draft-id'=>'draft_id', 'message-id'=>'message_id'] as $option => $field) {
            $value = $input->getOption($option);
            if ($apply ? (!is_string($value) || $value === '') : $value !== null) {
                throw new \InvalidArgumentException('Apply with --yes and all three preview values.');
            }
            $expected[$field] = $value;
        }
        $sentMessageId = $input->getOption('sent-message-id');
        if ($sentMessageId !== null && (!$apply || $sentMessageId === '')) {
            throw new \InvalidArgumentException('Use --sent-message-id with --yes and the Sent evidence message ID from the preview.');
        }
        $expected['sent_message_id'] = $sentMessageId;
        return $this->admin->closeSentReplacement(ExactHost::normalize((string)$input->getOption('host')),
            self::runId($input->getOption('run-id')), $apply, $input->getOption('confirm-sent'), $expected);
    }
}
