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
    name: 'captain:captainshield:status',
    description: 'Show Captain Shield mode, list counts, and community threat status',
    aliases: ['captain:captainshield:list'],
)]
final class StatusCommand extends Command
{
    public function __construct(
        private readonly FirewallService $firewall,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(
            "Overview only — does not print community threat IPs.\n\n"
            . "  captain shield status\n"
            . "  captain shield blocked\n"
            . "  captain shield trust 192.168.1.10\n"
            . "  captain shield ban 203.0.113.10\n"
            . "  captain shield unban 203.0.113.10\n"
            . "  captain shield lookup 203.0.113.10",
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $status = $this->firewall->snapshot();
            $counts = is_array($status['list_counts'] ?? null) ? $status['list_counts'] : [];
            $threat = is_array($status['threat'] ?? null) ? $status['threat'] : [];

            $output->writeln(sprintf('engine=%s  apply=%s', $status['engine'] ?? '', $status['apply_via'] ?? ''));
            $output->writeln(sprintf('mode=%s  sip_mode=%s', $status['mode'] ?? '', $status['sip_mode'] ?? ''));
            $output->writeln(sprintf(
                'nftables=%s  apply_path=%s',
                !empty($status['nftables_active']) ? 'active' : 'inactive',
                !empty($status['apply_available']) ? 'available' : 'missing',
            ));
            $sipLive = is_array($status['sip_live'] ?? null) ? $status['sip_live'] : [];
            $output->writeln(sprintf(
                'sip_chain=%s  sip_allow_accept=%s  sip_drop_packets=%s',
                (string) ($sipLive['chain'] ?? 'unknown'),
                !empty($sipLive['allow_accept']) ? 'yes' : 'no',
                (string) (int) ($sipLive['drop_packets'] ?? 0),
            ));
            $output->writeln(sprintf(
                'lists: admin=%d  sip=%d  block=%d  bans=%d',
                (int) ($counts['whitelist_admin'] ?? 0),
                (int) ($counts['whitelist_sip'] ?? 0),
                (int) ($counts['blocklist'] ?? 0),
                (int) ($counts['bans_active'] ?? 0),
            ));
            $output->writeln(sprintf(
                'community: %s  key=%s  %s IPs (not listed)',
                !empty($threat['enabled']) ? 'on' : 'off',
                !empty($threat['key_configured']) ? 'configured' : 'missing',
                number_format((int) ($threat['count'] ?? 0)),
            ));

            $this->printAllow($output, 'Admin allow (UI + SSH)', 'admin');
            $this->printAllow($output, 'SIP allow', 'sip');

            $output->writeln('commands: blocked | ban | unban | trust | untrust | lookup | panic-open');

            return Command::SUCCESS;
        } catch (Throwable $error) {
            return ShieldConsole::fail($output, $error);
        }
    }

    private function printAllow(OutputInterface $output, string $title, string $kind): void
    {
        $list = $this->firewall->queryList($kind, '', 1, 25);
        $output->writeln('<info>' . $title . '</info>');
        $rows = [];
        foreach ($list['entries'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = [
                (string) ($row['entry'] ?? ''),
                (string) ($row['kind'] ?? ''),
            ];
        }
        ShieldConsole::table($output, ['Entry', 'Kind'], $rows);
        if ($list['total'] > $list['per_page']) {
            ShieldConsole::pager($output, $list);
        }
    }
}
