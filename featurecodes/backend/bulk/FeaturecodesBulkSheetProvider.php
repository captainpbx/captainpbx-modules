<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\FeatureCodes\Bulk;

use CaptainPbx\CaptainCore\Bulk\BulkField;
use CaptainPbx\CaptainCore\Bulk\BulkRecordType;
use CaptainPbx\CaptainCore\Bulk\BulkSheet;
use CaptainPbx\CaptainCore\Bulk\BulkSheetProvider;

final class FeaturecodesBulkSheetProvider implements BulkSheetProvider
{
    public function packId(): string
    {
        return 'featurecodes';
    }

    public function sheet(): BulkSheet
    {
        return new BulkSheet(
            packId: 'featurecodes',
            label: 'Feature codes',
            recordTypes: [
                new BulkRecordType('override', 'Override', 'featurecodes_overrides'),
            ],
            fields: [
                new BulkField('feature_key', 'Feature code', true, [], 'Catalog key (e.g. call.blind_xfer)'),
                new BulkField('digits', 'Digits', true, [], ''),
                new BulkField('enabled', 'Enabled', false, [], '1 or 0'),
            ],
            help: 'Tenant feature-code overrides.',
        );
    }
}
