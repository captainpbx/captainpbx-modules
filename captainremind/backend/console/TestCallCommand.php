<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Console;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainRemind\Engine\Port\OutreachDispatcher;
use CaptainPbx\Modules\CaptainRemind\Service\TypeService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Support tool: place a reminder test call (example details) and follow it to the end, without the
 * web UI. Useful to check voice, dialplan, routes and CDR on a new install.
 */
#[AsCommand(name: 'captain:captainremind:test-call', description: 'Place a Captain Remind test call and print how it ended')]
final class TestCallCommand extends Command
{
    public function __construct(
        private readonly TenantLookup $tenants,
        private readonly TypeService $types,
        private readonly OutreachDispatcher $dispatcher,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('tenant', InputArgument::REQUIRED, 'Organization slug')
            ->addArgument('number', InputArgument::REQUIRED, 'Extension or phone number to call')
            ->addOption('template', null, InputOption::VALUE_REQUIRED, 'Template key when no --type is given', 'clinic-appointment')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'Reminder type id to use instead of a template')
            ->addOption('pstn', null, InputOption::VALUE_NONE, 'Dial through outbound routes instead of an extension')
            ->addOption('wait', null, InputOption::VALUE_REQUIRED, 'Seconds to wait for the result', '120');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $tenantId = $this->tenants->idBySlugOrDomain((string) $input->getArgument('tenant'));
        if ($tenantId === null) {
            $output->writeln('<error>Unknown organization</error>');

            return Command::FAILURE;
        }
        $ctx = TenantContext::forTenant($tenantId);
        $typeId = (string) ($input->getOption('type') ?? '');
        $draft = $typeId !== '' ? $this->types->get($ctx, $typeId) : ['template_key' => (string) $input->getOption('template')];
        try {
            $res = $this->types->testCall($ctx, $draft, (string) $input->getArgument('number'), $input->getOption('pstn') ? 'pstn' : 'extension');
        } catch (\Throwable $e) {
            $detail = $e instanceof \CaptainPbx\CaptainCore\Database\Validation\ValidationException ? ' ' . json_encode($e->errors()) : '';
            $output->writeln('<error>' . $e->getMessage() . $detail . '</error>');

            return Command::FAILURE;
        }
        $output->writeln(sprintf('Attempt %s %s', $res['attempt_id'], $res['started'] ? 'dialing' : 'queued'));
        $deadline = time() + max(5, (int) $input->getOption('wait'));
        $last = '';
        while (time() < $deadline) {
            $a = $this->dispatcher->attempt($ctx, (string) $res['attempt_id']) ?? [];
            $line = sprintf('state=%s answered=%s result=%s keys=%s dial=%s linkedid=%s',
                $a['state'] ?? '?', empty($a['answered_at']) ? 'no' : 'yes', $a['result'] ?? '', $a['keys_pressed'] ?? '', $a['dial_status'] ?? '', $a['linkedid'] ?? '');
            if ($line !== $last) {
                $output->writeln($line);
                $last = $line;
            }
            if (($a['state'] ?? '') === 'done') {
                return Command::SUCCESS;
            }
            sleep(2);
        }
        $output->writeln('<comment>No final result yet; the scheduler closes it later.</comment>');

        return Command::SUCCESS;
    }
}
