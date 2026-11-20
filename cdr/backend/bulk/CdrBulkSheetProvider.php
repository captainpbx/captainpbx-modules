<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Cdr\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

final class CdrBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'cdr';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'cdr',
            label: 'CDR',
            recordTypes: [
                new BulkRecordType('record', 'CDR record', 'cdr_records'),
                new BulkRecordType('daily', 'Daily report', 'cdr_report_daily'),
            ],
            fields: [
                new BulkField('linkedid', 'Call linked ID', false, ['record'], 'Asterisk call correlation'),
                new BulkField('src', 'Source', false, ['record'], ''),
                new BulkField('dst', 'Destination', false, ['record'], ''),
                new BulkField('disposition', 'Disposition', false, ['record'], ''),
                new BulkField('billsec', 'Billable seconds', false, ['record'], ''),
                new BulkField('start_at', 'Start time', false, ['record'], ''),
                new BulkField('day', 'Day', false, ['daily'], ''),
                new BulkField('answered', 'Answered', false, ['daily'], ''),
            ],
            help: 'Call detail records — files can be very large.',
        );
    }
}
