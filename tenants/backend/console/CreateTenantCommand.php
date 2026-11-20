<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Tenants\Console;

use CaptainPbx\Modules\Tenants\Service\TenantService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'captain:tenants:create', description: 'Create a customer tenant (does not seed Alice/Bob)')]
final class CreateTenantCommand extends Command
{
    public function __construct(
        private readonly TenantService $tenants,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Display name')
            ->addOption('slug', null, InputOption::VALUE_REQUIRED, 'URL/Asterisk slug');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $tenant = $this->tenants->create([
            'name' => (string) $input->getOption('name'),
            'slug' => (string) $input->getOption('slug'),
        ], false);
        $output->writeln('Created tenant ' . $tenant['slug'] . ' (' . $tenant['id'] . ').');

        return Command::SUCCESS;
    }
}
