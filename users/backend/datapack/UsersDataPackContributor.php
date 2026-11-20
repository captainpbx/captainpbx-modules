<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\DataPack;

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

final class UsersDataPackContributor implements DataPackContributor
{
    private readonly TenantTableDataPack $inner;

    public function __construct(RecordsFactory $factory, Connection $connection)
    {
        $this->inner = new TenantTableDataPack(
            $factory,
            $connection,
            'users',
            'People / users',
            10,
            ['users_user_tenants', 'users_user_roles', 'users_user_extensions'],
            [],
            ['users_profiles', 'users_user_identities', 'users_user_platform_roles'],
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
