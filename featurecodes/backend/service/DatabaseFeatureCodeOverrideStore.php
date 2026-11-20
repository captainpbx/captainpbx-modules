<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\FeatureCodes\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeOverrideStore;

final class DatabaseFeatureCodeOverrideStore implements FeatureCodeOverrideStore
{
    public function __construct(
        private readonly RecordsFactory $factory,
    ) {
    }

    public function forTenant(TenantContext $context): array
    {
        $out = [];
        foreach ($this->factory->tenant('featurecodes_overrides', $context)->all() as $row) {
            $id = (string) ($row['feature_id'] ?? '');
            if ($id === '') {
                continue;
            }
            $pattern = $row['pattern'] ?? null;
            $enabled = $row['enabled'] ?? null;
            $out[$id] = [
                'pattern' => is_string($pattern) && $pattern !== '' ? $pattern : null,
                'enabled' => $enabled === null ? null : (bool) $enabled,
            ];
        }

        return $out;
    }
}
