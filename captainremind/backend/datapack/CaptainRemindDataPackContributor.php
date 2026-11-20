<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\DataPack;

use CaptainPbx\CaptainCore\DataPack\DataPackContributor;
use CaptainPbx\CaptainCore\DataPack\DataPackEstimate;
use CaptainPbx\CaptainCore\DataPack\DataPackImportReport;
use CaptainPbx\CaptainCore\DataPack\DataPackVerifyReport;
use CaptainPbx\CaptainCore\DataPack\ExportOptions;
use CaptainPbx\CaptainCore\DataPack\ImportOptions;
use CaptainPbx\CaptainCore\DataPack\PackSink;
use CaptainPbx\CaptainCore\DataPack\PackSource;
use CaptainPbx\CaptainCore\DataPack\TenantTableDataPack;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;

/**
 * Captain Vault backup: settings, reminder types, reminders and the opt-out list. Call attempts,
 * planned calls and cached speech are rebuilt on their own and are not backed up.
 */
final class CaptainRemindDataPackContributor implements DataPackContributor
{
    private readonly TenantTableDataPack $inner;

    public function __construct(RecordsFactory $factory, Connection $connection)
    {
        $this->inner = new TenantTableDataPack(
            $factory,
            $connection,
            'captainremind',
            'Captain Remind',
            60,
            ['captainremind_settings', 'captainremind_types', 'captainremind_reminders', 'outreach_suppressions'],
        );
    }

    public function id(): string { return $this->inner->id(); }
    public function label(): string { return $this->inner->label(); }
    public function priority(): int { return $this->inner->priority(); }
    /** @return list<string> */
    public function capabilities(): array { return $this->inner->capabilities(); }
    public function estimate(ExportOptions $options): DataPackEstimate { return $this->inner->estimate($options); }
    public function export(PackSink $sink, ExportOptions $options): void { $this->inner->export($sink, $options); }
    public function import(PackSource $source, ImportOptions $options): DataPackImportReport { return $this->inner->import($source, $options); }
    public function verify(PackSource $source): DataPackVerifyReport { return $this->inner->verify($source); }
}
