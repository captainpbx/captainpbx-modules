<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainShield\Console;

use CaptainPbx\Modules\CaptainShield\Service\FirewallService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(
    name: 'captain:captainshield:ban',
    description: 'Temporarily ban an IP (or permanently block with --permanent)',
)]
final class BanCommand extends Command
{
    public function __construct(
        private readonly FirewallService $firewall,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('ip', InputArgument::REQUIRED, 'IPv4 or CIDR')
            ->addOption('hours', null, InputOption::VALUE_REQUIRED, 'Temporary ban hours (1–168)', '24')
            ->addOption('permanent', null, InputOption::VALUE_NONE, 'Add to the permanent blocklist instead')
            ->setHelp(
                "  captain shield ban 203.0.113.10\n"
                . "  captain shield ban 203.0.113.10 --hours=6\n"
                . "  captain shield ban 203.0.113.0/24 --permanent",
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $ip = (string) $input->getArgument('ip');
            if ($input->getOption('permanent')) {
                $this->firewall->addBlock($ip);
                $output->writeln('Permanently blocked ' . $ip . '.');

                return Command::SUCCESS;
            }
            $hours = max(1, min(168, (int) $input->getOption('hours')));
            $this->firewall->ban($ip, $hours);
            $output->writeln(sprintf('Banned %s for %d hour(s).', $ip, $hours));

            return Command::SUCCESS;
        } catch (Throwable $error) {
            return ShieldConsole::fail($output, $error);
        }
    }
}
