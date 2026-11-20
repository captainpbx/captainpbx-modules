<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Cdr\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

final class CelBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'cel';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'cel',
            label: 'CEL',
            recordTypes: [
                new BulkRecordType('event', 'Event', 'cdr_events'),
            ],
            fields: [
                new BulkField('eventtype', 'Event type', false, [], ''),
                new BulkField('cid_num', 'Caller number', false, [], ''),
                new BulkField('exten', 'Extension', false, [], ''),
                new BulkField('linkedid', 'Call linked ID', false, [], 'Asterisk call correlation'),
                new BulkField('created_at', 'Created at', false, [], ''),
            ],
            help: 'Call event log — files can be very large.',
        );
    }
}
