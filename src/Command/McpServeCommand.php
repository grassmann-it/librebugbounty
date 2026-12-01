<?php

declare(strict_types=1);

namespace App\Command;

use App\Doctrine\SqliteConnection;
use App\Mcp\{McpAccess, McpFault, McpServer};
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'app:mcp:serve', description: 'Serve local LibreBugBounty tools over MCP stdio.')]
final class McpServeCommand extends Command
{
    public function __construct(
        private readonly Connection $db,
        private readonly McpServer $server,
        #[Autowire('%kernel.project_dir%')] private readonly string $project,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('mcp-profile', null, InputOption::VALUE_REQUIRED, 'Local permission profile.', 'read')
            ->addOption('client', null, InputOption::VALUE_REQUIRED, 'Locally configured client identity.', 'default');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ini_set('display_errors', '0');
        ini_set('log_errors', '0');
        try {
            $profile = $input->getOption('mcp-profile');
            $path = $this->db->getParams()['path'] ?? '';
            if (!$this->db instanceof SqliteConnection || !is_string($path) || !is_file($path)
                || ($database = realpath($path)) === false) {
                throw new McpFault('unavailable');
            }
            $directory = getenv('LBB_MCP_DIRECTORY') ?: $this->project.'/var/mcp';
            $access = new McpAccess($profile, $input->getOption('client'), $directory, $database);
            if ($profile === 'read') $this->db->restrictToReadOnly();
            $this->server->serve($access);
            return self::SUCCESS;
        } catch (\Throwable) {
            fwrite(STDERR, "LBB MCP: local service unavailable.\n");
            return self::FAILURE;
        }
    }
}
