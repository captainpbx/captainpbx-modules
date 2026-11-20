<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CallingPolicy\DataPack;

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

final class CallingpolicyDataPackContributor implements DataPackContributor
{
    private readonly TenantTableDataPack $inner;

    public function __construct(RecordsFactory $factory, Connection $connection)
    {
        $this->inner = new TenantTableDataPack(
            $factory,
            $connection,
            'callingpolicy',
            'Calling policy',
            42,
            [
                'calling_pin_lists',
                'calling_pin_list_pins',
                'calling_account_code_lists',
                'calling_account_codes',
                'calling_policies',
                'calling_policy_internal_peers',
                'calling_policy_outbound_routes',
                'calling_policy_closed_outbound_routes',
                'calling_policy_pin_routes',
                'calling_policy_account_code_routes',
                'calling_policy_pattern_denies',
                'calling_policy_destinations',
                'calling_policy_features',
            ],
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
