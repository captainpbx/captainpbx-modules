<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Paging\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

final class PagingBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'paging';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'paging',
            label: 'Paging',
            recordTypes: [
                new BulkRecordType('group', 'Page group', 'page_groups'),
                new BulkRecordType('member', 'Member', 'page_group_members'),
            ],
            fields: [
                new BulkField('name', 'Name', true, ['group'], ''),
                new BulkField('number', 'Number', false, ['group'], ''),
                new BulkField('enabled', 'Enabled', false, ['group'], '1 or 0'),
                new BulkField('group_name', 'Group name', true, ['member'], ''),
                new BulkField('extension_number', 'Extension number', true, ['member'], ''),
            ],
            help: 'Paging groups and members.',
        );
    }
}
