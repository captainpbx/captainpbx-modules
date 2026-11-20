<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Ivr\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

final class IvrPathEventService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(?string $flowId, ?string $linkedid, int $limit): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'ivr.reports');
        $ctx = $this->current->requireTenant();
        $predicates = [];
        if ($flowId) {
            $predicates[] = ['flow_id', '=', $flowId];
        }
        if ($linkedid) {
            $predicates[] = ['linkedid', '=', $linkedid];
        }
        $rows = $this->factory->tenant('ivr_path_events', $ctx)->filter($predicates, 'entered_at', 'DESC', $limit);
        return array_map(static function (array $row): array {
            unset($row['tenant_id']);
            $row['goal_reached'] = (bool) ($row['goal_reached'] ?? false);

            return $row;
        }, $rows);
    }

    /**
     * Cradle join - no permission check (caller already authorized, e.g. cdr.read).
     *
     * @return list<array{
     *   kind: 'ivr',
     *   occurred_at: string,
     *   label: string,
     *   type: string,
     *   flow_id: string,
     *   node_id: string,
     *   node_kind: string,
     *   input: string,
     *   outcome: string,
     *   goal_reached: bool,
     *   seq: int,
     *   linkedid: string,
     *   session_id: string
     * }>
     */
    public function stepsForCradle(string $linkedid): array
    {
        $ctx = $this->current->requireTenant();
        $rows = $this->factory->tenant('ivr_path_events', $ctx)->filter(
            [['linkedid', '=', $linkedid]],
            'seq',
            'ASC',
            500,
        );
        $out = [];
        foreach ($rows as $row) {
            $label = (string) ($row['node_label'] ?? 'IVR');
            $input = trim((string) ($row['input'] ?? ''));
            $outcome = trim((string) ($row['outcome'] ?? ''));
            $detail = $label;
            if ($input !== '') {
                $detail .= ' · ' . ($input === 't' ? 'timeout' : ($input === 'i' ? 'invalid' : 'Pressed ' . $input));
            } elseif ($outcome !== '') {
                $detail .= ' · ' . $outcome;
            }
            $out[] = [
                'kind' => 'ivr',
                'occurred_at' => (string) ($row['entered_at'] ?? ''),
                'label' => $detail,
                'type' => 'ivr.' . ((string) ($row['node_kind'] ?? 'step')),
                'flow_id' => (string) ($row['flow_id'] ?? ''),
                'node_id' => (string) ($row['node_id'] ?? ''),
                'node_kind' => (string) ($row['node_kind'] ?? ''),
                'input' => $input,
                'outcome' => $outcome,
                'goal_reached' => (bool) ($row['goal_reached'] ?? false),
                'seq' => (int) ($row['seq'] ?? 0),
                'linkedid' => (string) ($row['linkedid'] ?? ''),
                'session_id' => (string) ($row['session_id'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * @param array{
     *   tenant_id?: string,
     *   tenant_slug: string,
     *   flow_id: string,
     *   flow_version: string,
     *   session_id: string,
     *   seq: int,
     *   node_id: string,
     *   node_kind: string,
     *   node_label: string,
     *   outcome: string,
     *   input: string,
     *   uniqueid: string,
     *   linkedid: string,
     *   entered_at?: string
     * } $payload
     */
    public function recordFromAmi(array $payload): void
    {
        $tenantId = trim((string) ($payload['tenant_id'] ?? ''));
        if ($tenantId === '' || !Ulid::isValid($tenantId)) {
            $hint = trim($payload['tenant_slug']);
            $resolved = $hint !== '' ? $this->tenants->idBySlugOrDomain($hint) : null;
            if (!is_string($resolved) || !Ulid::isValid($resolved)) {
                foreach ($this->tenants->activeTenants() as $tenant) {
                    if ((string) $tenant['slug'] === $hint) {
                        $resolved = (string) $tenant['id'];
                        break;
                    }
                }
            }
            $tenantId = is_string($resolved) && Ulid::isValid($resolved) ? $resolved : '';
        }
        if ($tenantId === '') {
            return;
        }
        $ctx = TenantContext::forTenant($tenantId);
        $table = $this->factory->tenant('ivr_path_events', $ctx);
        $now = trim((string) ($payload['entered_at'] ?? ''));
        if ($now === '' || strtotime($now) === false) {
            $now = gmdate('Y-m-d H:i:s');
        } else {
            $now = gmdate('Y-m-d H:i:s', strtotime($now) ?: time());
        }
        $session = $payload['session_id'] !== '' ? $payload['session_id'] : $payload['uniqueid'];
        $outcome = strtolower(trim($payload['outcome']));
        $input = strtolower(trim($payload['input']));
        $kind = strtolower(trim($payload['node_kind']));
        $destType = null;
        if ($outcome === 'exit' && $input !== '' && !in_array($input, ['t', 'i', 'timeout', 'invalid'], true)) {
            $destType = substr($payload['input'], 0, 64);
        }
        $goal = ($kind === 'destination' && $outcome === 'exit')
            || ($outcome === 'exit' && $destType !== null && !in_array($input, ['hangup', 'announcement'], true));

        $prev = $table->filter([['session_id', '=', $session]], 'seq', 'DESC', 1);
        if ($prev !== []) {
            $start = strtotime((string) ($prev[0]['entered_at'] ?? '')) ?: false;
            $end = strtotime($now) ?: false;
            $ms = ($start !== false && $end !== false) ? max(0, (int) round(($end - $start) * 1000)) : null;
            $table->update((string) $prev[0]['id'], [
                'left_at' => $now,
                'duration_ms' => $ms,
            ]);
        }

        $table->insert([
            'flow_id' => $payload['flow_id'],
            'flow_version' => substr($payload['flow_version'], 0, 64),
            'call_id' => $payload['uniqueid'],
            'linkedid' => $payload['linkedid'] !== '' ? $payload['linkedid'] : $payload['uniqueid'],
            'uniqueid' => $payload['uniqueid'],
            'session_id' => $session,
            'seq' => max(0, $payload['seq']),
            'node_id' => substr($payload['node_id'], 0, 64),
            'node_kind' => substr($payload['node_kind'], 0, 32),
            'node_label' => substr($payload['node_label'], 0, 128),
            'input' => substr($payload['input'], 0, 64),
            'outcome' => substr($payload['outcome'], 0, 128),
            'dest_type' => $destType,
            'dest_id' => null,
            'entered_at' => $now,
            'left_at' => null,
            'duration_ms' => null,
            'goal_reached' => $goal ? 1 : 0,
        ]);
    }
}
