<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Vault\Console;

use CaptainPbx\Modules\Vault\Service\VaultDestinationService;
use CaptainPbx\Modules\Vault\Service\VaultRunService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'captain:vault', description: 'Captain Vault backup / restore / destination test')]
final class VaultCommand extends Command
{
    public function __construct(
        private readonly VaultDestinationService $destinations,
        private readonly VaultRunService $runs,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::REQUIRED, 'destinations|create-local|test|backup|runs|remote|restore')
            ->addOption('destination', 'd', InputOption::VALUE_REQUIRED)
            ->addOption('remote-prefix', null, InputOption::VALUE_REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = (string) $input->getArgument('action');
        return match ($action) {
            'destinations' => $this->listDest($output),
            'create-local' => $this->createLocal($output),
            'test' => $this->test((string) $input->getOption('destination'), $output),
            'backup' => $this->backup((string) $input->getOption('destination'), $output),
            'runs' => $this->listRuns($output),
            'remote' => $this->remote((string) $input->getOption('destination'), $output),
            'restore' => $this->restore(
                (string) $input->getOption('destination'),
                (string) $input->getOption('remote-prefix'),
                $output,
            ),
            default => $this->fail($output, 'Unknown action'),
        };
    }

    private function createLocal(OutputInterface $output): int
    {
        $row = $this->destinations->create([
            'name' => 'Local vault',
            'driver' => 'local',
            'config' => [],
        ]);
        $output->writeln('created ' . $row['id']);

        return Command::SUCCESS;
    }

    private function listDest(OutputInterface $output): int
    {
        foreach ($this->destinations->list() as $d) {
            $output->writeln(sprintf('%s  %-16s  %s  test=%s', $d['id'], $d['driver'], $d['name'], !empty($d['last_test_ok']) ? 'ok' : '-'));
        }

        return Command::SUCCESS;
    }

    private function test(string $id, OutputInterface $output): int
    {
        $r = $this->destinations->test($id);
        $output->writeln(json_encode($r, JSON_PRETTY_PRINT));

        return !empty($r['ok']) ? Command::SUCCESS : Command::FAILURE;
    }

    private function backup(string $id, OutputInterface $output): int
    {
        $run = $this->runs->backupNow($id);
        $output->writeln(json_encode($run, JSON_PRETTY_PRINT));

        return ($run['status'] ?? '') === 'succeeded' ? Command::SUCCESS : Command::FAILURE;
    }

    private function listRuns(OutputInterface $output): int
    {
        foreach ($this->runs->listRuns() as $r) {
            $output->writeln(sprintf('%s  %-8s  %-10s  %s', $r['id'], $r['kind'], $r['status'], $r['phase'] ?? ''));
        }

        return Command::SUCCESS;
    }

    private function remote(string $id, OutputInterface $output): int
    {
        foreach ($this->runs->listRemote($id) as $r) {
            $output->writeln((string) $r['remote_prefix']);
        }

        return Command::SUCCESS;
    }

    private function restore(string $dest, string $prefix, OutputInterface $output): int
    {
        $run = $this->runs->restore($dest, $prefix);
        $output->writeln(json_encode($run, JSON_PRETTY_PRINT));

        return ($run['status'] ?? '') === 'succeeded' ? Command::SUCCESS : Command::FAILURE;
    }

    private function fail(OutputInterface $output, string $msg): int
    {
        $output->writeln('<error>' . $msg . '</error>');

        return Command::FAILURE;
    }
}
