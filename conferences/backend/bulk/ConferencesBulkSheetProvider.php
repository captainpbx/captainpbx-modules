<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Conferences\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

final class ConferencesBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'conferences';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'conferences',
            label: 'Conferences',
            recordTypes: [
                new BulkRecordType('room', 'Room', 'conference_rooms'),
                new BulkRecordType('directory', 'Directory', 'conference_directories'),
                new BulkRecordType('acl', 'ACL', 'conference_acl'),
            ],
            fields: [
                new BulkField('name', 'Name', true, ['room'], ''),
                new BulkField('number', 'Conference number', true, ['room'], ''),
                new BulkField('enabled', 'Enabled', false, ['room'], '1 or 0'),
                new BulkField('pin', 'PIN', false, ['room'], ''),
                new BulkField('admin_pin', 'Admin PIN', false, ['room'], ''),
                new BulkField('room_number', 'Conference number', true, ['directory', 'acl'], ''),
            ],
            help: 'Conference rooms and related ACL rows.',
        );
    }
}
