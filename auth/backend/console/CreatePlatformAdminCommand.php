<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Auth\Console;

use CaptainPbx\Modules\Auth\Service\AuthService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'captain:auth:create-platform-admin', description: 'Create a platform administrator (local password)')]
final class CreatePlatformAdminCommand extends Command
{
    public function __construct(
        private readonly AuthService $auth,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('username', null, InputOption::VALUE_REQUIRED, 'Username')
            ->addOption('email', null, InputOption::VALUE_OPTIONAL, 'Email')
            ->addOption('password', null, InputOption::VALUE_REQUIRED, 'Password (not echoed back)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $username = (string) $input->getOption('username');
        $email = $input->getOption('email');
        $password = (string) $input->getOption('password');
        $id = $this->auth->createPlatformAdmin(
            $username,
            is_string($email) ? $email : null,
            $password,
        );
        $output->writeln('Created platform admin ' . $username . ' (' . $id . ').');

        return Command::SUCCESS;
    }
}
