<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Groups\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

final class GroupsBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'groups';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'groups',
            label: 'Teams',
            recordTypes: [
            new BulkRecordType('team', 'Team', 'groups_groups'),
            new BulkRecordType('membership', 'Membership', 'groups_memberships'),
            ],
            fields: [
            new BulkField('id', 'Record ID', false, [], 'Leave blank to create a new row'),
            new BulkField('name', 'Name', true, ['team'], ''),
            new BulkField('description', 'Description', false, ['team'], ''),
            new BulkField('status', 'Status', false, ['team'], 'active / disabled'),
            new BulkField('group_id', 'Team ID', true, ['membership'], 'Record ID of the team'),
            new BulkField('user_id', 'User ID', true, ['membership'], ''),
            ],
            help: 'Teams and team memberships for one tenant.',
        );
    }
}
