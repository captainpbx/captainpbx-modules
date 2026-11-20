<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\SystemWatch\Console;

use CaptainPbx\Modules\SystemWatch\Service\SystemWatchService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'captain:systemwatch:collect',
    description: 'Pull SystemWatch widget samples (host, processes, endpoints, alerts)',
)]
final class CollectCommand extends Command
{
    public function __construct(
        private readonly SystemWatchService $systemWatch,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $snap = $this->systemWatch->pull();
        $output->writeln(sprintf(
            'systemwatch collected widgets=%d at %s',
            count($snap['widgets']),
            $snap['generated_at'],
        ));

        return Command::SUCCESS;
    }
}
