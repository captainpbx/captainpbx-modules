<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Directory\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

final class DirectoryBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'directory';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'directory',
            label: 'Contacts',
            recordTypes: [
                new BulkRecordType('contact', 'Contact', 'directory_contacts'),
                new BulkRecordType('list', 'List', 'directory_lists'),
                new BulkRecordType('list_member', 'List member', 'directory_list_members'),
                new BulkRecordType('favorite', 'Favorite', 'directory_favorites'),
            ],
            fields: [
                new BulkField('name', 'Name', true, ['contact', 'list'], ''),
                new BulkField('number', 'Number', false, ['contact'], ''),
                new BulkField('email', 'Email', false, ['contact'], ''),
                new BulkField('list_name', 'List name', true, ['list_member'], ''),
                new BulkField('contact', 'Contact', true, ['list_member', 'favorite'], 'Contact number or name'),
                new BulkField('login', 'Login', true, ['favorite'], ''),
            ],
            help: 'Directory contacts and lists for one tenant.',
        );
    }
}
