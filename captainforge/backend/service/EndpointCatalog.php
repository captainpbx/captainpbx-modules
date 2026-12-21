<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Service;

use CaptainPbx\CaptainCore\Config\ConfigFragment;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Telephony\TrunkDirectory;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainForge\Config\CustomFileRenderer;
use CaptainPbx\Modules\CaptainForge\Config\CustomFilesOverlay;

/** Phones and trunks a template can be used for, with names people know. */
final class EndpointCatalog
{
    public function __construct(
        private readonly TenantLookup $tenants,
        private readonly TrunkDirectory $trunks,
    ) {
    }

    /**
     * @param list<ConfigFragment> $generated
     * @return list<array{id: string, kind: string, label: string, organization: string}>
     */
    public function all(array $generated): array
    {
        $trunkNames = [];
        $domains = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $organization = $this->tenants->name($tenant['id']) ?? $tenant['slug'];
            $domains[strtolower($tenant['sip_domain'])] = $organization;
            foreach ($this->trunks->listForTenant(TenantContext::forTenant($tenant['id'])) as $trunk) {
                $trunkNames[$trunk['endpoint']] = [$trunk['name'], $organization];
            }
        }
        $ours = CustomFilesOverlay::ours('pjsip', $generated);
        $callerIds = self::callerIds($ours);
        $out = [];
        foreach (CustomFileRenderer::sections($ours) as $id => $types) {
            $id = (string) $id;
            if (!in_array('endpoint', $types, true) || str_starts_with($id, 'anonymous')) {
                continue;
            }
            if (isset($trunkNames[$id])) {
                $out[] = ['id' => $id, 'kind' => 'trunk', 'label' => $trunkNames[$id][0], 'organization' => $trunkNames[$id][1]];
                continue;
            }
            [$user, $domain] = array_pad(explode('@', $id, 2), 2, '');
            $name = $callerIds[$id] ?? '';
            $out[] = [
                'id' => $id,
                'kind' => str_starts_with($id, 'trunk-') ? 'trunk' : 'phone',
                'label' => $name === '' ? $user : $user . ' ' . $name,
                'organization' => $domains[strtolower($domain)] ?? $domain,
            ];
        }
        usort($out, static fn (array $a, array $b): int => [$a['kind'] === 'trunk' ? 0 : 1, $a['organization'], $a['label']] <=> [$b['kind'] === 'trunk' ? 0 : 1, $b['organization'], $b['label']]);

        return $out;
    }

    /** @return array<string, string> */
    private static function callerIds(string $text): array
    {
        $out = [];
        $section = '';
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^\[([^\]]+)\]/', $line, $m) === 1) {
                $section = $m[1];
            } elseif (preg_match('/^callerid\s*=\s*"([^"]*)"/', $line, $m) === 1) {
                $out[$section] = $m[1];
            }
        }

        return $out;
    }
}
