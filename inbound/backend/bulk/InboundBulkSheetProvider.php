<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Inbound\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

final class InboundBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'inbound';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'inbound',
            label: 'Inbound',
            recordTypes: [
                new BulkRecordType('route', 'Route', 'inbound_routes'),
            ],
            fields: [
                new BulkField('name', 'Name', true, [], ''),
                new BulkField('did', 'DID / number', true, [], ''),
                new BulkField('cid_match', 'Caller ID match', false, [], ''),
                new BulkField('destination_type', 'Destination type', true, [], ''),
                new BulkField('destination', 'Destination', false, [], 'Extension number, queue name, or other target label'),
                new BulkField('enabled', 'Enabled', false, [], '1 or 0'),
                new BulkField('priority', 'Priority', false, [], ''),
            ],
            help: 'Inbound DID routes for one tenant.',
        );
    }
}
