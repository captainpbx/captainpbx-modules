<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\EndpointWatch\Service;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Asterisk\PjsipChannelName;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Telephony\TrunkDirectory;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/**
 * Live trunk-leg counts for one tenant. AMI is appliance-wide; only this tenant's endpoints count.
 */
final class TrunkUsageService
{
    public function __construct(
        private readonly AmiClient $ami,
        private readonly TrunkDirectory $trunks,
        private readonly TenantLookup $tenants,
    ) {
    }

    /**
     * @return array{
     *   overall: array{current: int, inbound: int, outbound: int},
     *   trunks: list<array<string, mixed>>
     * }
     */
    public function liveForTenant(TenantContext $ctx): array
    {
        $slug = $this->tenants->slug($ctx->tenantId()) ?? '';
        $inboundContext = $slug !== '' ? EndpointName::fromPstn($slug) : '';
        $catalog = $this->trunks->listForTenant($ctx);
        $byEndpoint = [];
        $per = [];
        foreach ($catalog as $trunk) {
            $id = (string) $trunk['id'];
            $endpoint = (string) $trunk['endpoint'];
            $byEndpoint[$endpoint] = $id;
            $per[$id] = [
                'id' => $id,
                'name' => (string) $trunk['name'],
                'endpoint' => $endpoint,
                'direction' => (string) $trunk['direction'],
                'enabled' => !empty($trunk['enabled']),
                'max_channels' => max(0, (int) ($trunk['max_channels'] ?? 0)),
                'current' => 0,
                'inbound' => 0,
                'outbound' => 0,
                'utilization' => null,
                'channels' => [],
            ];
        }
        $overall = ['current' => 0, 'inbound' => 0, 'outbound' => 0];
        foreach ($this->ami->coreShowChannels() as $row) {
            $channel = (string) ($row['channel'] ?? '');
            $endpoint = isset($row['endpoint']) && is_string($row['endpoint']) && $row['endpoint'] !== ''
                ? $row['endpoint']
                : PjsipChannelName::endpoint($channel);
            if ($endpoint === null || !isset($byEndpoint[$endpoint])) {
                continue;
            }
            $id = $byEndpoint[$endpoint];
            $dir = $inboundContext !== '' && (string) ($row['context'] ?? '') === $inboundContext
                ? 'inbound'
                : 'outbound';
            $per[$id]['current']++;
            $per[$id][$dir]++;
            $overall['current']++;
            $overall[$dir]++;
            $per[$id]['channels'][] = [
                'channel' => $channel,
                'state' => (string) ($row['state'] ?? ''),
                'caller_number' => (string) ($row['caller_number'] ?? ''),
                'caller_name' => (string) ($row['caller_name'] ?? ''),
                'connected_number' => (string) ($row['connected_number'] ?? ''),
                'connected_name' => (string) ($row['connected_name'] ?? ''),
                'direction' => $dir,
                'duration' => (int) ($row['duration'] ?? 0),
            ];
        }
        foreach ($per as &$row) {
            $cap = (int) $row['max_channels'];
            $row['utilization'] = $cap > 0 ? min(100, (int) round(100 * $row['current'] / $cap)) : null;
        }
        unset($row);

        return ['overall' => $overall, 'trunks' => array_values($per)];
    }
}
