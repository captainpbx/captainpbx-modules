<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Extensions\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

final class ExtensionsBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'extensions';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'extensions',
            label: 'Extensions',
            recordTypes: [
            new BulkRecordType('extension', 'Extension', 'extensions_extensions'),
            new BulkRecordType('device', 'Device', 'devices_devices'),
            ],
            fields: [
            new BulkField('id', 'Record ID', false, [], 'Leave blank to create a new row'),
            new BulkField('number', 'Extension number', true, ['extension'], ''),
            new BulkField('display_name', 'Display name', true, ['extension'], ''),
            new BulkField('status', 'Status', false, ['extension'], ''),
            new BulkField('email', 'Email', false, ['extension'], ''),
            new BulkField('outbound_cid', 'Outbound caller ID', false, ['extension'], ''),
            new BulkField('ring_timeout', 'Ring timeout (seconds)', false, ['extension'], ''),
            new BulkField('vm_enabled', 'Voicemail enabled', false, ['extension'], '1 or 0'),
            new BulkField('call_group', 'Call group', false, ['extension'], ''),
            new BulkField('pickup_group', 'Pickup group', false, ['extension'], ''),
            new BulkField('extension_id', 'Extension ID', true, ['device'], 'Record ID of the extension'),
            new BulkField('label', 'Device label', true, ['device'], ''),
            new BulkField('type', 'Device type', false, ['device'], 'sip / webrtc'),
            new BulkField('endpoint_id', 'SIP username', true, ['device'], ''),
            new BulkField('transport', 'Transport', false, ['device'], 'udp / tcp / tls / ws / wss'),
            new BulkField('enabled', 'Enabled', false, ['device'], '1 or 0'),
            new BulkField('codecs', 'Codecs', false, ['device'], ''),
            ],
            help: 'Extensions and SIP devices. SIP secrets are not included — use Captain Vault for secrets.',
        );
    }
}
