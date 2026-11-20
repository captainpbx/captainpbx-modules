<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainShield\Console;

use CaptainPbx\Modules\CaptainShield\Service\FirewallService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(
    name: 'captain:captainshield:unban',
    description: 'Lift a temporary ban and/or remove a permanent block',
)]
final class UnbanCommand extends Command
{
    public function __construct(
        private readonly FirewallService $firewall,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('ip', InputArgument::REQUIRED, 'IP, CIDR, or hostname on the operator lists')
            ->setHelp(
                "Clears a temporary ban and removes the same entry from the permanent blocklist.\n"
                . "Does not remove community threat IPs — use trust to allow-list an override.\n\n"
                . "  captain shield unban 203.0.113.10",
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $ip = (string) $input->getArgument('ip');
            $result = $this->firewall->releaseBlocked($ip);
            $released = $result['released'] ?? [];
            $labels = is_array($released) ? implode(', ', array_map('strval', $released)) : 'cleared';
            $output->writeln('Unbanned ' . $ip . ' (' . $labels . ').');

            return Command::SUCCESS;
        } catch (Throwable $error) {
            return ShieldConsole::fail($output, $error);
        }
    }
}
