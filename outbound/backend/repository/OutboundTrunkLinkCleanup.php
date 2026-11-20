<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Outbound\Repository;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Telephony\TrunkLinkCleanup;

final class OutboundTrunkLinkCleanup implements TrunkLinkCleanup
{
    public function __construct(private readonly RecordsFactory $factory)
    {
    }

    public function detachTrunk(TenantContext $context, string $trunkId): void
    {
        $id = trim($trunkId);
        if ($id === '') {
            return;
        }
        $links = $this->factory->tenant('outbound_route_trunks', $context);
        foreach ($links->where(['trunk_id' => $id]) as $row) {
            $links->delete((string) $row['id']);
        }
    }
}
