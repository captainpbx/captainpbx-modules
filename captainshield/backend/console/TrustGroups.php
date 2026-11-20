<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainShield\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

final class TrustGroups
{
    public static function addOptions(Command $command): void
    {
        $command
            ->addOption('all', null, InputOption::VALUE_NONE, 'Admin (UI+SSH) and SIP in one shot (default)')
            ->addOption('ui', null, InputOption::VALUE_NONE, 'Admin list (UI + SSH)')
            ->addOption('admin', null, InputOption::VALUE_NONE, 'Admin list (UI + SSH)')
            ->addOption('portal', null, InputOption::VALUE_NONE, 'Admin list (UI + SSH)')
            ->addOption('ssh', null, InputOption::VALUE_NONE, 'Admin list (UI + SSH)')
            ->addOption('sip', null, InputOption::VALUE_NONE, 'SIP signaling only');
    }

    /**
     * @return list<string>
     */
    public static function fromInput(InputInterface $input): array
    {
        $all = (bool) $input->getOption('all');
        $admin = (bool) $input->getOption('ui')
            || (bool) $input->getOption('admin')
            || (bool) $input->getOption('portal')
            || (bool) $input->getOption('ssh');
        $sip = (bool) $input->getOption('sip');
        if ($all || (!$admin && !$sip)) {
            return ['admin', 'sip'];
        }
        $out = [];
        if ($admin) {
            $out[] = 'admin';
        }
        if ($sip) {
            $out[] = 'sip';
        }

        return $out;
    }

    /**
     * @param list<string> $groups
     */
    public static function label(array $groups): string
    {
        return implode('+', $groups);
    }
}
