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
    name: 'captain:captainshield:lookup',
    description: 'Show whether an IP is on operator allow, block, or ban lists',
)]
final class LookupCommand extends Command
{
    public function __construct(
        private readonly FirewallService $firewall,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('ip', InputArgument::REQUIRED, 'IP, CIDR, or hostname')
            ->setHelp(
                "Checks operator lists only. Does not search the community threat set.\n\n"
                . "  captain shield lookup 203.0.113.10",
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $found = $this->firewall->lookup((string) $input->getArgument('ip'));
            $output->writeln('entry=' . (string) ($found['entry'] ?? ''));
            $output->writeln('admin_allow=' . $this->csv($found['admin_allow'] ?? []));
            $output->writeln('sip_allow=' . $this->csv($found['sip_allow'] ?? []));
            $output->writeln('block_permanent=' . $this->csv($found['block_permanent'] ?? []));
            $bans = $found['bans'] ?? [];
            if (is_array($bans) && $bans !== []) {
                foreach ($bans as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $output->writeln(sprintf(
                        'temporary_ban=%s  until=%s  who=%s',
                        (string) ($row['ip'] ?? ''),
                        (string) ($row['until'] ?? ''),
                        (string) ($row['blocked_label'] ?? ''),
                    ));
                }
            } else {
                $output->writeln('temporary_ban=(none)');
            }
            $threat = is_array($found['threat'] ?? null) ? $found['threat'] : [];
            $output->writeln(sprintf(
                'community: %s  %s IPs  listed=not-queried (use trust to override one host)',
                !empty($threat['enabled']) ? 'on' : 'off',
                number_format((int) ($threat['count'] ?? 0)),
            ));
            $output->writeln(!empty($found['on_operator_lists']) ? 'on_operator_lists=yes' : 'on_operator_lists=no');

            return Command::SUCCESS;
        } catch (Throwable $error) {
            return ShieldConsole::fail($output, $error);
        }
    }

    private function csv(mixed $rows): string
    {
        if (!is_array($rows) || $rows === []) {
            return '(none)';
        }

        return implode(',', array_map('strval', $rows));
    }
}
