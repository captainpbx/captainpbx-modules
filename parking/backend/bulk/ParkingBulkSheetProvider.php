<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Parking\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

final class ParkingBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'parking';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'parking',
            label: 'Parking',
            recordTypes: [
                new BulkRecordType('lot', 'Lot', 'parking_lots'),
                new BulkRecordType('space', 'Space', 'parking_lot_spaces'),
            ],
            fields: [
                new BulkField('name', 'Name', true, ['lot'], ''),
                new BulkField('start_space', 'Start space', false, ['lot'], ''),
                new BulkField('end_space', 'End space', false, ['lot'], ''),
                new BulkField('park_ext', 'Park extension', false, ['lot'], ''),
                new BulkField('lot_name', 'Lot name', true, ['space'], ''),
                new BulkField('space', 'Space number', true, ['space'], ''),
            ],
            help: 'Parking lots and spaces.',
        );
    }
}
