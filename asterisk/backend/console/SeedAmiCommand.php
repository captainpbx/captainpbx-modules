<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Console;

use CaptainPbx\Modules\Asterisk\Service\AsteriskService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'captain:asterisk:seed-ami', description: 'Store the first-boot AMI secret into CaptainPBX (does not print it)')]
final class SeedAmiCommand extends Command
{
    public function __construct(
        private readonly AsteriskService $asterisk,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'secret-file',
            null,
            InputOption::VALUE_REQUIRED,
            'Path to the AMI secret written by captain-asterisk-init',
            '/etc/captainpbx/ami.secret',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = (string) $input->getOption('secret-file');
        if ($this->asterisk->seedPlatformAmiFromFile($path)) {
            $output->writeln('Platform AMI secret stored.');
        } else {
            $output->writeln('Platform AMI secret already set or secret file missing.');
        }

        return Command::SUCCESS;
    }
}
