<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainShield\Console;

use CaptainPbx\Modules\CaptainShield\Service\FirewallService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(
    name: 'captain:captainshield:panic-open',
    description: 'Timed admin open for lockout recovery (does not dump lists)',
)]
final class PanicOpenCommand extends Command
{
    public function __construct(
        private readonly FirewallService $firewall,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(
            "Asks the system agent to temporarily open admin access, then restore policy.\n\n"
            . "  captain shield panic-open\n\n"
            . "If the agent socket is down, root can still run: captain-fw panic",
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->firewall->panicOpen();
            $output->writeln('Panic-open requested. Admin access should be reachable while the timer runs.');

            return Command::SUCCESS;
        } catch (Throwable $error) {
            return ShieldConsole::fail($output, $error);
        }
    }
}
