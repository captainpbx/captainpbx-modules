<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Businesshours\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

final class BusinesshoursBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'businesshours';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'businesshours',
            label: 'Business hours',
            recordTypes: [
                new BulkRecordType('schedule', 'Schedule', 'businesshours_schedules'),
                new BulkRecordType('interval', 'Interval', 'businesshours_schedule_intervals'),
                new BulkRecordType('profile', 'Profile', 'businesshours_profiles'),
            ],
            fields: [
                new BulkField('name', 'Name', true, ['schedule', 'profile'], ''),
                new BulkField('timezone', 'Timezone', false, ['schedule', 'profile'], ''),
                new BulkField('schedule_name', 'Schedule name', true, ['interval'], ''),
                new BulkField('day', 'Day', false, ['interval'], ''),
                new BulkField('start_time', 'Start time', false, ['interval'], 'HH:MM'),
                new BulkField('end_time', 'End time', false, ['interval'], 'HH:MM'),
            ],
            help: 'Schedules, intervals, and profiles.',
        );
    }
}
