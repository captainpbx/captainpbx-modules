<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ringgroups\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

final class RinggroupsBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'ringgroups';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'ringgroups',
            label: 'Ring groups',
            recordTypes: [
                new BulkRecordType('group', 'Ring group', 'ringgroups'),
                new BulkRecordType('member', 'Member', 'ringgroup_members'),
            ],
            fields: [
                new BulkField('name', 'Name', true, ['group'], ''),
                new BulkField('strategy', 'Strategy', false, ['group'], ''),
                new BulkField('ring_timeout', 'Ring timeout', false, ['group'], ''),
                new BulkField('enabled', 'Enabled', false, ['group'], '1 or 0'),
                new BulkField('ringgroup_name', 'Ring group name', true, ['member'], ''),
                new BulkField('extension_number', 'Extension number', true, ['member'], ''),
                new BulkField('priority', 'Priority', false, ['member'], ''),
            ],
            help: 'Ring groups and members.',
        );
    }
}
