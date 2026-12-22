<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Dialplan;

use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Dialplan\CallStep;
use CaptainPbx\CaptainCore\Dialplan\CallStepDirectory;
use CaptainPbx\Modules\CaptainForge\Config\ForgeItems;

/** Offers scripts and dialplan pieces to the IVR of the organizations that may use them. */
final class ForgeCallSteps implements CallStepDirectory
{
    public function __construct(
        private readonly ForgeItems $items,
    ) {
    }

    public function available(TenantContext $context): array
    {
        $out = [];
        $shared = null;
        foreach ($this->items->all() as $item) {
            if (!$item['everyone'] && !isset(($shared ??= $this->items->sharedWith($context->tenantId()))[$item['id']])) {
                continue;
            }
            $out[] = new CallStep($item['kind'], $item['id'], $item['name'], ForgeItems::context($item['id']), $item['results'], $item['way'] === 'digits');
        }
        usort($out, static fn (CallStep $a, CallStep $b): int => strcasecmp($a->name, $b->name));

        return $out;
    }
}
