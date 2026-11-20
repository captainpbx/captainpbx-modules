<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Config;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/**
 * Where a "talk to us" key sends the person: one extension per (reminder type, key), compiled from
 * the destination picked in the type editor (queue, ring group, extension, IVR, voicemail, …).
 */
final class CaptainRemindDestinationDialplanProvider implements DialplanProvider
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
        private readonly DestinationRegistry $destinations,
    ) {
    }

    public static function context(string $slug): string
    {
        return 'tenant-' . $slug . '-remind-dest';
    }

    public static function exten(string $typeId, string $digit): string
    {
        return 't' . strtolower($typeId) . 'k' . $digit;
    }

    public function fragments(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $slug = (string) ($tenant['slug'] ?? '');
            if ($slug === '' || preg_match('/^[a-z0-9-]+$/', $slug) !== 1) {
                continue;
            }
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $name = self::context($slug);
            $body = '[' . $name . "]\n";
            $any = false;
            try {
                $types = $this->factory->tenant('captainremind_types', $ctx)->all();
            } catch (\Throwable) {
                $types = [];
            }
            foreach ($types as $type) {
                $keys = json_decode((string) ($type['keys_map'] ?? '[]'), true);
                foreach (is_array($keys) ? $keys : [] as $key) {
                    if (($key['action'] ?? '') !== 'transfer' || !is_array($key['dest'] ?? null)) {
                        continue;
                    }
                    $ref = new DestinationRef(
                        (string) ($key['dest']['type'] ?? 'hangup'),
                        $key['dest']['id'] ?? null,
                        $key['dest']['arg'] ?? null,
                    );
                    $exten = self::exten((string) $type['id'], (string) $key['key']);
                    $body .= 'exten => ' . $exten . ',1,NoOp(CaptainPBX reminder transfer ' . preg_replace('/[^A-Za-z0-9 ]/', '', (string) $type['name']) . ")\n";
                    foreach ($this->destinations->compileOrHangup($ctx, $ref) as $line) {
                        $body .= ' same => n,' . $line . "\n";
                    }
                    $any = true;
                }
            }
            if (!$any) {
                $body .= "exten => s,1,Hangup()\n";
            }
            $out[] = new DialplanFragment($name, $body, 'captainremind');
        }

        return $out;
    }
}
