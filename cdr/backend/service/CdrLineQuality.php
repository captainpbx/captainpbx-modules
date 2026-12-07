<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CDR\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Telephony\CallLineQuality;

/** The worst leg of a call stands for the call. */
final class CdrLineQuality implements CallLineQuality
{
    public function __construct(private readonly RecordsFactory $factory)
    {
    }

    public function lineQuality(TenantContext $context, array $linkedids): array
    {
        if ($linkedids === []) {
            return [];
        }
        $out = [];
        foreach ($this->factory->tenant('cdr_records', $context)->filter([['linkedid', 'IN', array_values(array_unique($linkedids))]], 'id', 'ASC', 2000) as $r) {
            $mos = (int) ($r['mos_x100'] ?? 0);
            $id = (string) $r['linkedid'];
            if ($mos <= 0 || (isset($out[$id]) && $out[$id]['mos_x100'] <= $mos)) {
                continue;
            }
            $out[$id] = [
                'mos_x100' => $mos,
                'jitter_ms' => (int) ($r['rtp_jitter_ms'] ?? 0),
                'lost_x100' => (int) ($r['rtp_lost_x100'] ?? 0),
                'rtt_ms' => (int) ($r['rtp_rtt_ms'] ?? 0),
            ];
        }

        return $out;
    }
}
