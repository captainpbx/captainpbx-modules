<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Parking\Console;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\Parking\Service\ParkingService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'captain:parking:ensure-default',
    description: 'Create a Default parking lot for tenants that have none',
)]
final class EnsureDefaultCommand extends Command
{
    public function __construct(
        private readonly ParkingService $parking,
        private readonly TenantLookup $tenants,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $created = 0;
        foreach ($this->tenants->activeTenants() as $tenant) {
            $id = (string) ($tenant['id'] ?? '');
            $slug = (string) ($tenant['slug'] ?? '');
            if ($id === '') {
                continue;
            }
            $ctx = TenantContext::forTenant($id);
            try {
                if ($this->parking->ensureDefault($ctx)) {
                    ++$created;
                    $output->writeln('created Default lot for ' . ($slug !== '' ? $slug : $id));
                }
            } catch (\Throwable $e) {
                $output->writeln('skip ' . ($slug !== '' ? $slug : $id) . ': ' . $e->getMessage());
            }
        }
        if ($created === 0) {
            $output->writeln('no tenants needed a Default lot');
        }

        return Command::SUCCESS;
    }
}
