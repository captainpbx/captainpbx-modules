<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Console;

use CaptainPbx\Modules\Users\Rbac\RoleCatalog;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'captain:users:seed-roles', description: 'Ensure built-in roles have current module permissions')]
final class SeedRolesCommand extends Command
{
    public function __construct(
        private readonly RoleCatalog $roles,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->roles->ensureSeeded();
        $output->writeln('seeded role permissions');

        return Command::SUCCESS;
    }
}
