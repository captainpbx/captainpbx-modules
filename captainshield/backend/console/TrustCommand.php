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
    name: 'captain:captainshield:trust',
    description: 'Allow-list an IP, CIDR, or hostname (default: Admin + SIP)',
)]
final class TrustCommand extends Command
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
            "Default is fully trusted (--all): Admin (UI + SSH) and SIP in one shot.\n\n"
            . "  captain shield trust 192.168.1.10\n"
            . "  captain shield trust --all 192.168.1.10\n"
            . "  captain shield trust --admin 192.168.1.10\n"
            . "  captain shield trust --sip trunk.example.com\n\n"
            . "--ui, --portal, and --ssh are the same Admin list. There is no separate SSH list.\n"
            . "Allow-list beats country rules and the community threat list.",
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $entry = (string) $input->getArgument('entry');
            $groups = TrustGroups::fromInput($input);
            $this->firewall->trustEntry($entry, $groups, true);
            $output->writeln('Trusted ' . $entry . ' on ' . TrustGroups::label($groups) . '.');

            return Command::SUCCESS;
        } catch (Throwable $error) {
            return ShieldConsole::fail($output, $error);
        }
    }
}
