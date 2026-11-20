<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\EndpointWatch\Console;

use CaptainPbx\Modules\EndpointWatch\Service\AlertService;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'captain:endpointwatch:collect',
    description: 'Collect EndpointWatch snapshots and evaluate alerts for all active tenants',
)]
final class CollectCommand extends Command
{
    public function __construct(
        private readonly TenantLookup $tenants,
        private readonly AlertService $alerts,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $n = 0;
        $alertCount = 0;
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $result = $this->alerts->collectAndEvaluate($ctx, authorize: false);
            ++$n;
            $alertCount += count($result['alerts']);
        }
        $output->writeln(sprintf('endpointwatch collected tenants=%d alerts=%d', $n, $alertCount));

        return Command::SUCCESS;
    }
}
