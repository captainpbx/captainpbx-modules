<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Trunks\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

final class TrunksBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'trunks';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'trunks',
            label: 'Trunks',
            recordTypes: [
                new BulkRecordType('trunk', 'Trunk', 'trunks_trunks'),
            ],
            fields: [
                new BulkField('name', 'Name', true, [], ''),
                new BulkField('host', 'Host', true, [], ''),
                new BulkField('port', 'Port', false, [], ''),
                new BulkField('transport', 'Transport', false, [], ''),
                new BulkField('context', 'Context', false, [], ''),
                new BulkField('enabled', 'Enabled', false, [], '1 or 0'),
                new BulkField('username', 'Username', false, [], 'Auth username only — not the password'),
            ],
            help: 'Trunk settings without auth secrets. Secrets stay in Captain Vault.',
        );
    }
}
