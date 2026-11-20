<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CallingPolicy\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

final class CallingpolicyBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'callingpolicy';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'callingpolicy',
            label: 'Calling policy',
            recordTypes: [
                new BulkRecordType('pin_list', 'PIN list', 'calling_pin_lists'),
                new BulkRecordType('pin', 'PIN', 'calling_pin_list_pins'),
                new BulkRecordType('account_list', 'Account code list', 'calling_account_code_lists'),
                new BulkRecordType('account_code', 'Account code', 'calling_account_codes'),
                new BulkRecordType('policy', 'Policy', 'calling_policies'),
            ],
            fields: [
                new BulkField('name', 'Name', true, ['pin_list', 'account_list', 'policy'], ''),
                new BulkField('list_name', 'List name', true, ['pin', 'account_code'], ''),
                new BulkField('pin', 'PIN value', true, ['pin'], ''),
                new BulkField('code', 'Account code', true, ['account_code'], ''),
                new BulkField('enabled', 'Enabled', false, ['policy'], '1 or 0'),
            ],
            help: 'PIN lists, account codes, and dial policies (tenant tables).',
        );
    }
}
