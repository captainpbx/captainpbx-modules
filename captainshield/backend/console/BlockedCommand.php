<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainShield\Console;

use CaptainPbx\Modules\CaptainShield\Service\FirewallService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(
    name: 'captain:captainshield:blocked',
    description: 'Show operator temporary bans and permanent blocks (never the community threat list)',
    aliases: ['captain:captainshield:bans'],
)]
final class BlockedCommand extends Command
{
    public function __construct(
        private readonly FirewallService $firewall,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('kind', 'k', InputOption::VALUE_REQUIRED, 'bans, block, or all', 'all')
            ->addOption('q', null, InputOption::VALUE_REQUIRED, 'Search IP / hostname / who', '')
            ->addOption('page', 'p', InputOption::VALUE_REQUIRED, 'Page number', '1')
            ->addOption('per-page', null, InputOption::VALUE_REQUIRED, 'Rows per section (max 50)', '25')
            ->setHelp(
                "Operator-managed blocks only. Does not print APIBAN / community IPs.\n\n"
                . "  captain shield blocked\n"
                . "  captain shield bans --q 203.0.113\n"
                . "  captain shield blocked --kind=block --page=2\n\n"
                . "Community count: captain shield status",
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $kind = strtolower(trim((string) $input->getOption('kind')));
            if (!in_array($kind, ['all', 'bans', 'block'], true)) {
                $output->writeln('<error>kind must be bans, block, or all</error>');

                return Command::FAILURE;
            }
            $query = (string) $input->getOption('q');
            $page = max(1, (int) $input->getOption('page'));
            $perPage = max(10, min(50, (int) $input->getOption('per-page')));
            $status = $this->firewall->snapshot();
            $threat = is_array($status['threat'] ?? null) ? $status['threat'] : [];
            $count = (int) ($threat['count'] ?? 0);
            $enabled = !empty($threat['enabled']);

            if ($kind === 'all' || $kind === 'bans') {
                $this->printBans($output, $query, $page, $perPage);
            }
            if ($kind === 'all' || $kind === 'block') {
                $this->printBlocks($output, $query, $page, $perPage);
            }

            $output->writeln(sprintf(
                'community threat list: %s  %s IPs (not listed — use lookup / trust to override one host)',
                $enabled ? 'on' : 'off',
                number_format($count),
            ));

            return Command::SUCCESS;
        } catch (Throwable $error) {
            return ShieldConsole::fail($output, $error);
        }
    }

    private function printBans(OutputInterface $output, string $query, int $page, int $perPage): void
    {
        $list = $this->firewall->queryList('bans', $query, $page, $perPage);
        $output->writeln('<info>Temporary bans</info>');
        $rows = [];
        foreach ($list['entries'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = [
                (string) ($row['ip'] ?? ''),
                (string) ($row['blocked_label'] ?? $row['by'] ?? ''),
                (string) ($row['reason'] ?? ''),
                (string) ($row['until'] ?? ''),
            ];
        }
        ShieldConsole::table($output, ['IP', 'Who', 'Reason', 'Until'], $rows);
        ShieldConsole::pager($output, $list);
    }

    private function printBlocks(OutputInterface $output, string $query, int $page, int $perPage): void
    {
        $list = $this->firewall->queryList('block', $query, $page, $perPage);
        $output->writeln('<info>Permanent blocklist</info>');
        $rows = [];
        foreach ($list['entries'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = [
                (string) ($row['entry'] ?? ''),
                (string) ($row['kind'] ?? ''),
                (string) ($row['blocked_label'] ?? ''),
            ];
        }
        ShieldConsole::table($output, ['Entry', 'Kind', 'Who'], $rows);
        ShieldConsole::pager($output, $list);
    }
}
