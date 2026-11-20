<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Bulk\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

/**
 * Combined People + Teams + Extensions sheet using operator-facing natural keys.
 */
final class WorkforceBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'workforce';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'workforce',
            label: 'People, teams & extensions',
            recordTypes: [
                new BulkRecordType('person', 'Person', 'workforce_person'),
                new BulkRecordType('team', 'Team', 'workforce_team'),
                new BulkRecordType('team_member', 'Team member', 'workforce_team_member'),
                new BulkRecordType('extension', 'Extension', 'workforce_extension'),
                new BulkRecordType('device', 'Device', 'workforce_device'),
                new BulkRecordType('role', 'Role', 'workforce_role'),
            ],
            fields: [
                new BulkField('login', 'Login', true, ['person', 'team_member', 'role'], ''),
                new BulkField('owner_login', 'Owner login', false, ['extension'], ''),
                new BulkField('display_name', 'Display name', false, ['person', 'extension'], ''),
                new BulkField('status', 'Status', false, ['person', 'team', 'extension'], 'active / disabled'),
                new BulkField('team_name', 'Team name', true, ['team', 'team_member'], ''),
                new BulkField('description', 'Description', false, ['team'], ''),
                new BulkField('extension_number', 'Extension number', true, ['extension', 'device'], ''),
                new BulkField('email', 'Email', false, ['extension'], ''),
                new BulkField('outbound_cid', 'Outbound caller ID', false, ['extension'], ''),
                new BulkField('ring_timeout', 'Ring timeout (seconds)', false, ['extension'], ''),
                new BulkField('vm_enabled', 'Voicemail enabled', false, ['extension'], '1 or 0'),
                new BulkField('device_label', 'Device label', true, ['device'], ''),
                new BulkField('sip_username', 'SIP username', true, ['device'], ''),
                new BulkField('transport', 'Transport', false, ['device'], 'udp / tcp / tls / ws / wss'),
                new BulkField('enabled', 'Enabled', false, ['device'], '1 or 0'),
                new BulkField('role_name', 'Role', true, ['role'], ''),
            ],
            help: '',
        );
    }
}
