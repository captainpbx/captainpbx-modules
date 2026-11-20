<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Bulk\Console;

use CaptainPbx\Modules\Bulk\Service\BulkService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'captain:bulk', description: 'Captain Bulk import / export / verify (tenant required)')]
final class BulkCommand extends Command
{
    public function __construct(private readonly BulkService $bulk)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::REQUIRED, 'packs|sheets|export|import|verify|jobs')
            ->addOption('pack', 'p', InputOption::VALUE_REQUIRED, 'Pack id (required for CSV export/import)')
            ->addOption('file', 'f', InputOption::VALUE_REQUIRED, 'CSV file path')
            ->addOption('tenant', 't', InputOption::VALUE_REQUIRED, 'Tenant id (required for export/import/verify)')
            ->addOption('mode', null, InputOption::VALUE_REQUIRED, '', 'merge');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = (string) $input->getArgument('action');
        if ($action === 'packs') {
            $output->writeln(json_encode($this->bulk->packs(), JSON_PRETTY_PRINT));

            return Command::SUCCESS;
        }
        if ($action === 'sheets') {
            $output->writeln(json_encode($this->bulk->sheetList(), JSON_PRETTY_PRINT));

            return Command::SUCCESS;
        }
        if ($action === 'jobs') {
            $output->writeln(json_encode($this->bulk->listJobs(), JSON_PRETTY_PRINT));

            return Command::SUCCESS;
        }
        $tenant = (string) ($input->getOption('tenant') ?? '');
        if ($tenant === '') {
            $output->writeln('<error>--tenant required</error>');

            return Command::FAILURE;
        }
        $pack = $input->getOption('pack');
        $packs = is_string($pack) && $pack !== '' ? [$pack] : null;
        if ($action === 'export') {
            if ($packs === null) {
                $output->writeln('<error>--pack required for CSV export</error>');

                return Command::FAILURE;
            }
            $result = $this->bulk->export($packs, $tenant);
            $output->writeln('job=' . $result['job']['id'] . ' file=' . $result['download_path']);

            return Command::SUCCESS;
        }
        $file = (string) $input->getOption('file');
        if ($file === '' || !is_file($file)) {
            $output->writeln('<error>--file required (CSV)</error>');

            return Command::FAILURE;
        }
        if ($action === 'verify') {
            $output->writeln(json_encode($this->bulk->verify($file, $tenant, $packs), JSON_PRETTY_PRINT));

            return Command::SUCCESS;
        }
        if ($action === 'import') {
            if ($packs === null) {
                $output->writeln('<error>--pack required for CSV import</error>');

                return Command::FAILURE;
            }
            $job = $this->bulk->importFile($file, $tenant, (string) $input->getOption('mode'), $packs);
            $output->writeln(json_encode($job, JSON_PRETTY_PRINT));

            return ($job['status'] ?? '') === 'succeeded' ? Command::SUCCESS : Command::FAILURE;
        }
        $output->writeln('<error>Unknown action</error>');

        return Command::FAILURE;
    }
}
