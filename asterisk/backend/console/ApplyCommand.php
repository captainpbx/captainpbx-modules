<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Console;

use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\Modules\Asterisk\Service\AsteriskService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'captain:asterisk:apply',
    description: 'Force Sync & Apply — regenerate Asterisk conf and reload PJSIP/RTP/dialplan (no pending flag required)',
)]
final class ApplyCommand extends Command
{
    public function __construct(
        private readonly AsteriskService $asterisk,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $result = $this->asterisk->applyFromCli();
        } catch (ValidationException $e) {
            $output->writeln('<error>Sync & Apply failed</error>');
            foreach ($e->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $output->writeln('  ' . $field . ': ' . $message);
                }
            }

            return Command::FAILURE;
        } catch (\Throwable $e) {
            $output->writeln('<error>Sync & Apply failed: ' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $files = $result['files'] ?? [];
        $dir = (string) ($result['directory'] ?? '');
        $output->writeln('<info>Sync & Apply complete</info>');
        if ($dir !== '') {
            $output->writeln('Directory: ' . $dir);
        }
        if (is_array($files) && $files !== []) {
            $output->writeln('Files (' . count($files) . '):');
            foreach ($files as $file) {
                $output->writeln('  - ' . $file);
            }
        }

        return Command::SUCCESS;
    }
}
