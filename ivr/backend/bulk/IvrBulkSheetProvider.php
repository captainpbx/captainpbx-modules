<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ivr\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

final class IvrBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'ivr';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'ivr',
            label: 'IVR',
            recordTypes: [
                new BulkRecordType('flow', 'Flow', 'ivr_flows'),
                new BulkRecordType('node', 'Node', 'ivr_nodes'),
                new BulkRecordType('edge', 'Edge', 'ivr_edges'),
            ],
            fields: [
                new BulkField('name', 'Name', true, ['flow', 'node'], ''),
                new BulkField('enabled', 'Enabled', false, ['flow'], '1 or 0'),
                new BulkField('flow_name', 'Flow name', true, ['node', 'edge'], ''),
                new BulkField('type', 'Node type', false, ['node'], ''),
                new BulkField('from_node', 'From node', true, ['edge'], ''),
                new BulkField('to_node', 'To node', true, ['edge'], ''),
                new BulkField('digit', 'Digit', false, ['edge'], ''),
            ],
            help: 'IVR flows, nodes, and edges.',
        );
    }
}
