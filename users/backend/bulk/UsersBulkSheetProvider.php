<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Users\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

final class UsersBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'users';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'users',
            label: 'People',
            recordTypes: [
            new BulkRecordType('membership', 'Membership', 'users_user_tenants'),
            new BulkRecordType('role', 'Role link', 'users_user_roles'),
            new BulkRecordType('extension_link', 'Extension link', 'users_user_extensions'),
            ],
            fields: [
            new BulkField('id', 'Record ID', false, [], 'Leave blank to create a new row'),
            new BulkField('user_id', 'User ID', true, ['membership', 'role', 'extension_link'], ''),
            new BulkField('role_id', 'Role ID', true, ['role'], ''),
            new BulkField('extension_id', 'Extension ID', true, ['extension_link'], ''),
            new BulkField('status', 'Status', false, ['membership'], ''),
            ],
            help: 'Tenant membership, roles, and extension links only. Portal identities stay in Captain Vault.',
        );
    }
}
