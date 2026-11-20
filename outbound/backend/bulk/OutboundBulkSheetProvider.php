<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Outbound\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

final class OutboundBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'outbound';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'outbound',
            label: 'Outbound',
            recordTypes: [
                new BulkRecordType('route', 'Route', 'outbound_routes'),
                new BulkRecordType('pattern', 'Pattern', 'outbound_patterns'),
                new BulkRecordType('route_trunk', 'Route trunk', 'outbound_route_trunks'),
            ],
            fields: [
                new BulkField('name', 'Name', true, ['route'], ''),
                new BulkField('priority', 'Priority', false, ['route', 'route_trunk'], ''),
                new BulkField('enabled', 'Enabled', false, ['route'], '1 or 0'),
                new BulkField('route_name', 'Route name', true, ['pattern', 'route_trunk'], ''),
                new BulkField('pattern', 'Dial pattern', true, ['pattern'], ''),
                new BulkField('trunk_name', 'Trunk name', true, ['route_trunk'], ''),
            ],
            help: 'Outbound routes, patterns, and trunk links.',
        );
    }
}
