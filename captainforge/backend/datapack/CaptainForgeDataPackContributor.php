<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\DataPack;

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

final class CaptainForgeDataPackContributor implements DataPackContributor
{
    private readonly TenantTableDataPack $inner;

    public function __construct(RecordsFactory $factory, Connection $connection)
    {
        $this->inner = new TenantTableDataPack(
            $factory,
            $connection,
            'captainforge',
            'Captain Forge',
            90,
            [],
            [],
            ['captainforge_files', 'captainforge_versions', 'captainforge_templates', 'captainforge_items', 'captainforge_shares', 'captainforge_item_versions'],
        );
    }

    public function id(): string { return $this->inner->id(); }
    public function label(): string { return $this->inner->label(); }
    public function priority(): int { return $this->inner->priority(); }
    /** @return list<string> */
    public function capabilities(): array { return $this->inner->capabilities(); }
    public function estimate(ExportOptions $options): DataPackEstimate { return $options->scope === 'tenant' ? new DataPackEstimate(0, 0, '0 rows') : $this->inner->estimate($options); }
    public function export(PackSink $sink, ExportOptions $options): void
    {
        // Own settings belong to the whole system, never to one organization's export. Any text can hold
        // a password, and without its text a row is of no use, so they need an export with secrets.
        if ($options->scope === 'tenant' || !$options->includeSecrets) {
            $sink->writeJson('tables.json', ['tenant_tables' => [], 'global_tables' => [], 'global' => [], 'tenants' => []]);

            return;
        }
        $this->inner->export($sink, $options);
    }
    public function import(PackSource $source, ImportOptions $options): DataPackImportReport { return $options->scope === 'tenant' ? new DataPackImportReport() : $this->inner->import($source, $options); }
    public function verify(PackSource $source): DataPackVerifyReport { return $this->inner->verify($source); }
}
