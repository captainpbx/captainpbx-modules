<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

final class QueuesBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'queues';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'queues',
            label: 'Queues',
            recordTypes: [
                new BulkRecordType('queue', 'Queue', 'queues'),
                new BulkRecordType('member', 'Member', 'queue_members'),
                new BulkRecordType('pause_reason', 'Pause reason', 'queue_pause_reasons'),
            ],
            fields: [
                new BulkField('name', 'Name', true, ['queue', 'pause_reason'], ''),
                new BulkField('strategy', 'Strategy', false, ['queue'], ''),
                new BulkField('timeout', 'Timeout', false, ['queue'], ''),
                new BulkField('enabled', 'Enabled', false, ['queue'], '1 or 0'),
                new BulkField('queue_name', 'Queue name', true, ['member'], ''),
                new BulkField('extension_number', 'Extension number', true, ['member'], ''),
                new BulkField('penalty', 'Penalty', false, ['member'], ''),
                new BulkField('reason', 'Reason code', false, ['pause_reason'], ''),
            ],
            help: 'Queues, agents, and pause reasons.',
        );
    }
}
