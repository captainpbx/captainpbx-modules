<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainShield\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class ShieldConsole
{
    public static function fail(OutputInterface $output, Throwable $error): int
    {
        $output->writeln('<error>' . $error->getMessage() . '</error>');

        return Command::FAILURE;
    }

    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows
     */
    public static function table(OutputInterface $output, array $headers, array $rows): void
    {
        if ($rows === []) {
            $output->writeln('  (none on this page)');

            return;
        }
        $table = new Table($output);
        $table->setHeaders($headers);
        $table->setRows($rows);
        $table->render();
    }

    /**
     * @param array{page: int, page_count: int, total: int, per_page: int} $page
     */
    public static function pager(OutputInterface $output, array $page): void
    {
        $output->writeln(sprintf(
            '  page %d/%d  total=%d  per_page=%d',
            $page['page'],
            $page['page_count'],
            $page['total'],
            $page['per_page'],
        ));
    }
}
