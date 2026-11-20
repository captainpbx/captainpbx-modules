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
    name: 'captain:captainshield:untrust',
    description: 'Remove an IP from Admin and/or SIP allow lists (default: both)',
)]
final class UntrustCommand extends Command
{
    public function __construct(
        private readonly FirewallService $firewall,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('entry', InputArgument::REQUIRED, 'IP, CIDR, or hostname');
        TrustGroups::addOptions($this);
        $this->setHelp(
            "Default removes the entry from Admin and SIP.\n\n"
            . "  captain shield untrust 192.168.1.10\n"
            . "  captain shield untrust --admin 192.168.1.10\n"
            . "  captain shield untrust --sip trunk.example.com",
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $entry = (string) $input->getArgument('entry');
            $groups = TrustGroups::fromInput($input);
            $this->firewall->untrustEntry($entry, $groups);
            $output->writeln('Removed ' . $entry . ' from ' . TrustGroups::label($groups) . '.');

            return Command::SUCCESS;
        } catch (Throwable $error) {
            return ShieldConsole::fail($output, $error);
        }
    }
}
