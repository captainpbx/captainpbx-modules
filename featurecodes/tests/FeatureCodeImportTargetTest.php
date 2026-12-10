<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\FeatureCodes\Tests;

use CaptainPbx\CaptainCore\Importing\ImportTarget;
use CaptainPbx\Modules\FeatureCodes\Importing\FeatureCodeImportTarget;
use CaptainPbx\Tests\Importing\ImportTargetHttpContractTestCase;

final class FeatureCodeImportTargetTest extends ImportTargetHttpContractTestCase
{
    protected function target(): ImportTarget
    {
        return static::getContainer()->get(FeatureCodeImportTarget::class);
    }

    protected function sampleRecord(): array
    {
        return [
            'feature_id' => 'voicemail.check',
            'pattern' => '*96',
            'enabled' => true,
        ];
    }

    protected function otherTenantRecord(): array
    {
        return [
            'feature_id' => 'voicemail.check',
            'pattern' => '*95',
            'enabled' => true,
        ];
    }
}
