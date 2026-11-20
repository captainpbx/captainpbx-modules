<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CallingPolicy\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\TransactionManager;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeRegistry;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Telephony\CallingPolicyLookup;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\CaptainCore\Security\SecretBox;

final class CallingPolicyService implements CallingPolicyLookup
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly TransactionManager $tx,
        private readonly ApplyState $apply,
        private readonly DestinationRegistry $destinations,
        private readonly FeatureCodeRegistry $features,
        private readonly SecretBox $secrets,
    ) {
    }

    public function effectiveOutsidePolicyId(string $tenantId, string $extensionNumber): ?string
    {
        return $this->effectiveSlot($tenantId, $extensionNumber, 'outside');
    }

    public function effectiveInternalPolicyId(string $tenantId, string $extensionNumber): ?string
    {
        return $this->effectiveSlot($tenantId, $extensionNumber, 'internal');
    }

    public function extensionPolicyMap(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $tid = (string) $tenant['id'];
            $slug = (string) $tenant['slug'];
            $ctx = TenantContext::forTenant($tid);
            $this->migrateLegacySlots($ctx);
            foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $ext) {
                $num = (string) ($ext['number'] ?? '');
                if ($num === '') {
                    continue;
                }
                $outside = $this->effectiveOutsidePolicyId($tid, $num);
                $internal = $this->effectiveInternalPolicyId($tid, $num);
                if ($outside === null && $internal === null) {
                    continue;
                }
                $out[] = [
                    'tenant_id' => $tid,
                    'tenant_slug' => $slug,
                    'number' => $num,
                    'outside_policy_id' => $outside ?? '',
                    'internal_policy_id' => $internal ?? '',
                ];
            }
        }

        return $out;
    }

    public function compileSets(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $this->migrateLegacySlots($ctx);
            $outside = [];
            $internal = [];
            foreach ($this->factory->tenant('calling_policies', $ctx)->all() as $row) {
                if ((int) ($row['enabled'] ?? 1) !== 1) {
                    continue;
                }
                $hydrated = $this->hydrate($row, $ctx, false);
                if (($hydrated['kind'] ?? 'outside') === 'internal') {
                    $internal[] = $hydrated;
                } else {
                    $outside[] = $hydrated;
                }
            }
            $routePatterns = $this->outboundRoutePatterns($ctx);
            $out[] = [
                'context' => $ctx,
                'tenant_id' => (string) $tenant['id'],
                'tenant_slug' => (string) $tenant['slug'],
                'policies' => $outside,
                'internal_policies' => $internal,
                'route_patterns' => $routePatterns,
                'extension_map' => array_values(array_filter(
                    $this->extensionPolicyMap(),
                    static fn (array $m): bool => $m['tenant_id'] === (string) $tenant['id'],
                )),
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $this->auth('callingpolicy.read');
        $ctx = $this->current->requireTenant();
        $this->migrateLegacySlots($ctx);
        $out = [];
        foreach ($this->factory->tenant('calling_policies', $ctx)->all() as $row) {
            $out[] = $this->hydrate($row, $ctx, true);
        }
        usort($out, static fn (array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']));

        return $out;
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $this->auth('callingpolicy.read');
        $ctx = $this->current->requireTenant();

        return $this->hydrate($this->require($ctx, $id), $ctx, true);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function create(array $payload): array
    {
        $this->auth('callingpolicy.write');
        $ctx = $this->current->requireTenant();
        $norm = $this->normalize($payload, null, $ctx);
        $id = $this->tx->run(function () use ($ctx, $norm): string {
            $id = $this->factory->tenant('calling_policies', $ctx)->insert($norm['fields']);
            $this->replaceChildren($ctx, $id, $norm);
            return $id;
        });
        $this->apply->markPending();

        return $this->hydrate($this->require($ctx, $id), $ctx, true);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function update(string $id, array $payload): array
    {
        $this->auth('callingpolicy.write');
        $ctx = $this->current->requireTenant();
        $old = $this->hydrate($this->require($ctx, $id), $ctx, true);
        $norm = $this->normalize($payload, $old, $ctx);
        $this->tx->run(function () use ($ctx, $id, $norm): void {
            $this->factory->tenant('calling_policies', $ctx)->update($id, $norm['fields']);
            $this->replaceChildren($ctx, $id, $norm);
        });
        $this->apply->markPending();

        return $this->hydrate($this->require($ctx, $id), $ctx, true);
    }

    public function delete(string $id): void
    {
        $this->auth('callingpolicy.write');
        $ctx = $this->current->requireTenant();
        $this->require($ctx, $id);
        $this->tx->run(function () use ($ctx, $id): void {
            $this->clearChildren($ctx, $id);
            foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $ext) {
                $patch = [];
                if (trim((string) ($ext['calling_outside_policy_id'] ?? '')) === $id) {
                    $patch['calling_outside_policy_id'] = null;
                }
                if (trim((string) ($ext['calling_internal_policy_id'] ?? '')) === $id) {
                    $patch['calling_internal_policy_id'] = null;
                }
                if (trim((string) ($ext['calling_policy_id'] ?? '')) === $id) {
                    $patch['calling_policy_id'] = null;
                }
                if ($patch !== []) {
                    $this->factory->tenant('extensions_extensions', $ctx)->update((string) $ext['id'], $patch);
                }
            }
            foreach ($this->factory->tenant('groups_groups', $ctx)->all() as $g) {
                $patch = [];
                if (trim((string) ($g['calling_outside_policy_id'] ?? '')) === $id) {
                    $patch['calling_outside_policy_id'] = null;
                }
                if (trim((string) ($g['calling_internal_policy_id'] ?? '')) === $id) {
                    $patch['calling_internal_policy_id'] = null;
                }
                if (trim((string) ($g['calling_policy_id'] ?? '')) === $id) {
                    $patch['calling_policy_id'] = null;
                }
                if ($patch !== []) {
                    $this->factory->tenant('groups_groups', $ctx)->update((string) $g['id'], $patch);
                }
            }
            $this->factory->tenant('calling_policies', $ctx)->delete($id);
        });
        $this->apply->markPending();
    }

    /** @return array{routes: list<array<string,mixed>>, destinations: list<array<string,mixed>>, features: list<array<string,mixed>>, pin_lists: list<array<string,mixed>>, account_lists: list<array<string,mixed>>, hours: list<array{id:string,name:string}>, extensions: list<array{id:string,number:string,display_name:string,calling_policy_id:string}>, teams: list<array{id:string,name:string,calling_policy_id:string}>} */
    public function options(): array
    {
        $this->auth('callingpolicy.read');
        $ctx = $this->current->requireTenant();
        $this->migrateLegacySlots($ctx);
        $routes = [];
        foreach ($this->factory->tenant('outbound_routes', $ctx)->all() as $r) {
            $routes[] = [
                'id' => (string) $r['id'],
                'name' => (string) $r['name'],
                'emergency' => (int) ($r['emergency'] ?? 0) === 1,
                'enabled' => (int) ($r['enabled'] ?? 1) === 1,
            ];
        }
        $destinations = $this->destinations->catalog($ctx);
        $features = [];
        foreach ($this->features->declarations() as $decl) {
            $features[] = [
                'id' => $decl->id,
                'label' => $decl->label,
                'default_digits' => $decl->defaultPattern,
            ];
        }
        $pinLists = [];
        foreach ($this->factory->tenant('calling_pin_lists', $ctx)->all() as $row) {
            $pinLists[] = [
                'id' => (string) $row['id'],
                'name' => (string) $row['name'],
                'description' => (string) ($row['description'] ?? ''),
                'pin_count' => count($this->factory->tenant('calling_pin_list_pins', $ctx)->where(['pin_list_id' => $row['id']])),
            ];
        }
        $accountLists = [];
        foreach ($this->factory->tenant('calling_account_code_lists', $ctx)->all() as $row) {
            $accountLists[] = [
                'id' => (string) $row['id'],
                'name' => (string) $row['name'],
                'description' => (string) ($row['description'] ?? ''),
                'code_count' => count($this->factory->tenant('calling_account_codes', $ctx)->where(['list_id' => $row['id']])),
            ];
        }
        $hours = [];
        try {
            foreach ($this->factory->tenant('businesshours_profiles', $ctx)->all() as $row) {
                $hours[] = ['id' => (string) $row['id'], 'name' => (string) ($row['name'] ?? $row['id'])];
            }
        } catch (\Throwable) {
            $hours = [];
        }
        $extensions = [];
        foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $row) {
            $outside = $this->slotFromRow($row, 'outside');
            $internal = $this->slotFromRow($row, 'internal');
            $extensions[] = [
                'id' => (string) $row['id'],
                'number' => (string) $row['number'],
                'display_name' => (string) ($row['display_name'] ?? ''),
                'calling_outside_policy_id' => $outside,
                'calling_internal_policy_id' => $internal,
                // Legacy alias = outside slot
                'calling_policy_id' => $outside,
            ];
        }
        $teams = [];
        foreach ($this->factory->tenant('groups_groups', $ctx)->all() as $row) {
            $outside = $this->slotFromRow($row, 'outside');
            $internal = $this->slotFromRow($row, 'internal');
            $teams[] = [
                'id' => (string) $row['id'],
                'name' => (string) ($row['name'] ?? ''),
                'calling_outside_policy_id' => $outside,
                'calling_internal_policy_id' => $internal,
                'calling_policy_id' => $outside,
            ];
        }

        return [
            'routes' => $routes,
            'destinations' => $destinations,
            'features' => $features,
            'pin_lists' => $pinLists,
            'account_lists' => $accountLists,
            'hours' => $hours,
            'extensions' => $extensions,
            'teams' => $teams,
            'starters' => $this->starterCatalog($routes),
        ];
    }

    /**
     * Create a starter (or route-only) policy and optionally assign members.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function createFromStarter(array $payload): array
    {
        $this->auth('callingpolicy.write');
        $ctx = $this->current->requireTenant();
        $this->migrateLegacySlots($ctx);
        $key = trim((string) ($payload['starter'] ?? $payload['template_key'] ?? ''));
        $name = trim((string) ($payload['name'] ?? ''));
        $routeId = trim((string) ($payload['outbound_route_id'] ?? ''));
        $built = $this->buildStarterPayload($ctx, $key, $name, $routeId);
        $created = $this->create($built);
        $extIds = $this->idList($payload['extension_ids'] ?? []);
        $teamIds = $this->idList($payload['team_ids'] ?? []);
        if ($extIds !== [] || $teamIds !== []) {
            $this->syncMembers((string) $created['id'], (string) $created['kind'], $extIds, $teamIds);
        }

        return $this->get((string) $created['id']);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function createPinList(array $payload): array
    {
        $this->auth('callingpolicy.write');
        $ctx = $this->current->requireTenant();
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            throw new ValidationException(['name' => ['required']]);
        }
        $pins = is_array($payload['pins'] ?? null) ? $payload['pins'] : [];
        $valid = $this->normalizePinValues($pins);
        if ($valid === []) {
            throw new ValidationException(['pins' => ['required']]);
        }
        $id = $this->tx->run(function () use ($ctx, $name, $payload, $valid): string {
            $id = $this->factory->tenant('calling_pin_lists', $ctx)->insert([
                'name' => $name,
                'description' => trim((string) ($payload['description'] ?? '')),
            ]);
            $this->replacePins($ctx, $id, $valid);
            return $id;
        });
        $this->apply->markPending();

        return $this->pinListRow($ctx, $id);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function updatePinList(string $id, array $payload): array
    {
        $this->auth('callingpolicy.write');
        $ctx = $this->current->requireTenant();
        if ($this->factory->tenant('calling_pin_lists', $ctx)->find($id) === null) {
            throw new NotFoundException('pin_list');
        }
        $validPins = null;
        if (array_key_exists('pins', $payload) && is_array($payload['pins'])) {
            $validPins = $this->normalizePinValues($payload['pins']);
            if ($validPins === []) {
                throw new ValidationException(['pins' => ['required']]);
            }
        }
        $this->tx->run(function () use ($ctx, $id, $payload, $validPins): void {
            $fields = [];
            if (array_key_exists('name', $payload)) {
                $name = trim((string) $payload['name']);
                if ($name === '') {
                    throw new ValidationException(['name' => ['required']]);
                }
                $fields['name'] = $name;
            }
            if (array_key_exists('description', $payload)) {
                $fields['description'] = trim((string) $payload['description']);
            }
            if ($fields !== []) {
                $this->factory->tenant('calling_pin_lists', $ctx)->update($id, $fields);
            }
            if ($validPins !== null) {
                $this->replacePins($ctx, $id, $validPins);
            }
        });
        $this->apply->markPending();

        return $this->pinListRow($ctx, $id);
    }

    public function deletePinList(string $id): void
    {
        $this->auth('callingpolicy.write');
        $ctx = $this->current->requireTenant();
        if ($this->factory->tenant('calling_pin_lists', $ctx)->find($id) === null) {
            throw new NotFoundException('pin_list');
        }
        $this->tx->run(function () use ($ctx, $id): void {
            foreach ($this->factory->tenant('calling_pin_list_pins', $ctx)->where(['pin_list_id' => $id]) as $row) {
                $this->factory->tenant('calling_pin_list_pins', $ctx)->delete((string) $row['id']);
            }
            foreach ($this->factory->tenant('calling_policies', $ctx)->where(['pin_list_id' => $id]) as $p) {
                $this->factory->tenant('calling_policies', $ctx)->update((string) $p['id'], ['pin_list_id' => null, 'pin_scope' => 'none']);
            }
            $this->factory->tenant('calling_pin_lists', $ctx)->delete($id);
        });
        $this->apply->markPending();
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function createAccountList(array $payload): array
    {
        $this->auth('callingpolicy.write');
        $ctx = $this->current->requireTenant();
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            throw new ValidationException(['name' => ['required']]);
        }
        $codes = is_array($payload['codes'] ?? null) ? $payload['codes'] : [];
        $id = $this->tx->run(function () use ($ctx, $name, $payload, $codes): string {
            $id = $this->factory->tenant('calling_account_code_lists', $ctx)->insert([
                'name' => $name,
                'description' => trim((string) ($payload['description'] ?? '')),
            ]);
            $this->replaceAccountCodes($ctx, $id, $codes);
            return $id;
        });
        $this->apply->markPending();

        return $this->accountListRow($ctx, $id);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function updateAccountList(string $id, array $payload): array
    {
        $this->auth('callingpolicy.write');
        $ctx = $this->current->requireTenant();
        if ($this->factory->tenant('calling_account_code_lists', $ctx)->find($id) === null) {
            throw new NotFoundException('account_list');
        }
        $this->tx->run(function () use ($ctx, $id, $payload): void {
            $fields = [];
            if (array_key_exists('name', $payload)) {
                $fields['name'] = trim((string) $payload['name']);
            }
            if (array_key_exists('description', $payload)) {
                $fields['description'] = trim((string) $payload['description']);
            }
            if ($fields !== []) {
                $this->factory->tenant('calling_account_code_lists', $ctx)->update($id, $fields);
            }
            if (array_key_exists('codes', $payload) && is_array($payload['codes'])) {
                $this->replaceAccountCodes($ctx, $id, $payload['codes']);
            }
        });
        $this->apply->markPending();

        return $this->accountListRow($ctx, $id);
    }

    public function deleteAccountList(string $id): void
    {
        $this->auth('callingpolicy.write');
        $ctx = $this->current->requireTenant();
        if ($this->factory->tenant('calling_account_code_lists', $ctx)->find($id) === null) {
            throw new NotFoundException('account_list');
        }
        $this->tx->run(function () use ($ctx, $id): void {
            foreach ($this->factory->tenant('calling_account_codes', $ctx)->where(['list_id' => $id]) as $row) {
                $this->factory->tenant('calling_account_codes', $ctx)->delete((string) $row['id']);
            }
            foreach ($this->factory->tenant('calling_policies', $ctx)->where(['account_code_list_id' => $id]) as $p) {
                $this->factory->tenant('calling_policies', $ctx)->update((string) $p['id'], [
                    'account_code_list_id' => null,
                    'account_code_mode' => 'off',
                ]);
            }
            $this->factory->tenant('calling_account_code_lists', $ctx)->delete($id);
        });
        $this->apply->markPending();
    }

    /** @param array<string, mixed> $payload */
    public function assignExtension(string $extensionId, array $payload): void
    {
        $this->auth('callingpolicy.write');
        $ctx = $this->current->requireTenant();
        $ext = $this->factory->tenant('extensions_extensions', $ctx)->find($extensionId);
        if ($ext === null) {
            throw new NotFoundException('extension');
        }
        $patch = $this->assignmentPatch($ctx, $payload);
        $this->factory->tenant('extensions_extensions', $ctx)->update($extensionId, $patch);
        $this->apply->markPending();
    }

    /** @param array<string, mixed> $payload */
    public function assignTeam(string $teamId, array $payload): void
    {
        $this->auth('callingpolicy.write');
        $ctx = $this->current->requireTenant();
        $team = $this->factory->tenant('groups_groups', $ctx)->find($teamId);
        if ($team === null) {
            throw new NotFoundException('team');
        }
        $patch = $this->assignmentPatch($ctx, $payload);
        $this->factory->tenant('groups_groups', $ctx)->update($teamId, $patch);
        $this->apply->markPending();
    }

    /**
     * Sync who uses a policy for its kind (clears/sets the matching slot).
     *
     * @param list<string> $extensionIds
     * @param list<string> $teamIds
     */
    public function syncMembers(string $policyId, string $kind, array $extensionIds, array $teamIds): void
    {
        $this->auth('callingpolicy.write');
        $ctx = $this->current->requireTenant();
        $pol = $this->require($ctx, $policyId);
        $kind = (string) ($pol['kind'] ?? $kind);
        if (!in_array($kind, ['internal', 'outside'], true)) {
            $kind = 'outside';
        }
        $slot = $kind === 'internal' ? 'calling_internal_policy_id' : 'calling_outside_policy_id';
        $wantExt = array_fill_keys($extensionIds, true);
        $wantTeam = array_fill_keys($teamIds, true);
        foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $ext) {
            $id = (string) $ext['id'];
            $cur = trim((string) ($ext[$slot] ?? ''));
            $want = isset($wantExt[$id]);
            if ($want && $cur !== $policyId) {
                $this->factory->tenant('extensions_extensions', $ctx)->update($id, [
                    $slot => $policyId,
                    'calling_policy_id' => $kind === 'outside' ? $policyId : ($ext['calling_policy_id'] ?? null),
                ]);
            } elseif (!$want && $cur === $policyId) {
                $patch = [$slot => null];
                if ($kind === 'outside' && trim((string) ($ext['calling_policy_id'] ?? '')) === $policyId) {
                    $patch['calling_policy_id'] = null;
                }
                $this->factory->tenant('extensions_extensions', $ctx)->update($id, $patch);
            }
        }
        foreach ($this->factory->tenant('groups_groups', $ctx)->all() as $team) {
            $id = (string) $team['id'];
            $cur = trim((string) ($team[$slot] ?? ''));
            $want = isset($wantTeam[$id]);
            if ($want && $cur !== $policyId) {
                $this->factory->tenant('groups_groups', $ctx)->update($id, [
                    $slot => $policyId,
                    'calling_policy_id' => $kind === 'outside' ? $policyId : ($team['calling_policy_id'] ?? null),
                ]);
            } elseif (!$want && $cur === $policyId) {
                $patch = [$slot => null];
                if ($kind === 'outside' && trim((string) ($team['calling_policy_id'] ?? '')) === $policyId) {
                    $patch['calling_policy_id'] = null;
                }
                $this->factory->tenant('groups_groups', $ctx)->update($id, $patch);
            }
        }
        $this->apply->markPending();
    }

    /**
     * @return array{summary: array<string, int>, by_policy: list<array{policy_id:string,name:string,count:int}>, top_dialed: list<array{dialed:string,count:int}>, events: list<array<string,mixed>>}
     */
    public function usageReport(?string $from, ?string $to, ?string $eventType, int $limit = 100): array
    {
        $this->auth('callingpolicy.reports.read');
        $ctx = $this->current->requireTenant();
        $fromTs = $from !== null && $from !== '' ? strtotime($from) : strtotime('-7 days');
        $toTs = $to !== null && $to !== '' ? strtotime($to) : time();
        if ($fromTs === false) {
            $fromTs = strtotime('-7 days') ?: 0;
        }
        if ($toTs === false) {
            $toTs = time();
        }
        $summary = [
            'blocked_internal' => 0,
            'blocked_outside' => 0,
            'blocked_pattern' => 0,
            'blocked_feature' => 0,
            'blocked_destination' => 0,
            'blocked_hours' => 0,
            'pin_ok' => 0,
            'pin_fail' => 0,
            'account_ok' => 0,
            'account_fail' => 0,
            'total' => 0,
        ];
        $byPolicy = [];
        $dialed = [];
        $events = [];
        $policyNames = [];
        foreach ($this->factory->tenant('calling_policies', $ctx)->all() as $p) {
            $policyNames[(string) $p['id']] = (string) $p['name'];
        }
        foreach ($this->factory->tenant('calling_policy_events', $ctx)->all() as $row) {
            $ts = strtotime((string) ($row['occurred_at'] ?? '')) ?: 0;
            if ($ts < $fromTs || $ts > $toTs) {
                continue;
            }
            $type = (string) ($row['event_type'] ?? '');
            if ($eventType !== null && $eventType !== '' && $type !== $eventType) {
                continue;
            }
            $summary['total']++;
            match ($type) {
                'policy_deny_internal' => $summary['blocked_internal']++,
                'policy_deny_outbound' => $summary['blocked_outside']++,
                'policy_deny_pattern' => $summary['blocked_pattern']++,
                'policy_deny_feature' => $summary['blocked_feature']++,
                'policy_deny_destination' => $summary['blocked_destination']++,
                'policy_deny_hours' => $summary['blocked_hours']++,
                'pin_success' => $summary['pin_ok']++,
                'pin_failure' => $summary['pin_fail']++,
                'account_code_success' => $summary['account_ok']++,
                'account_code_failure' => $summary['account_fail']++,
                default => null,
            };
            $pid = (string) ($row['policy_id'] ?? '');
            if ($pid !== '') {
                $byPolicy[$pid] = ($byPolicy[$pid] ?? 0) + 1;
            }
            $peer = (string) ($row['peer_or_dialed'] ?? '');
            if ($peer !== '' && str_starts_with($type, 'policy_deny')) {
                $dialed[$peer] = ($dialed[$peer] ?? 0) + 1;
            }
            $events[] = [
                'id' => (string) $row['id'],
                'event_type' => $type,
                'event_label' => $this->eventLabel($type),
                'policy_id' => $pid,
                'policy_name' => $policyNames[$pid] ?? '',
                'caller_ext' => (string) ($row['caller_ext'] ?? ''),
                'peer_or_dialed' => $peer,
                'detail' => (string) ($row['detail'] ?? ''),
                'occurred_at' => (string) ($row['occurred_at'] ?? ''),
            ];
        }
        usort($events, static fn (array $a, array $b): int => strcmp((string) $b['occurred_at'], (string) $a['occurred_at']));
        $events = array_slice($events, 0, max(1, min(500, $limit)));
        $byPolicyOut = [];
        foreach ($byPolicy as $pid => $count) {
            $byPolicyOut[] = ['policy_id' => $pid, 'name' => $policyNames[$pid] ?? $pid, 'count' => $count];
        }
        usort($byPolicyOut, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        $topDialed = [];
        foreach ($dialed as $d => $count) {
            $topDialed[] = ['dialed' => $d, 'count' => $count];
        }
        usort($topDialed, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return [
            'summary' => $summary,
            'by_policy' => array_slice($byPolicyOut, 0, 20),
            'top_dialed' => array_slice($topDialed, 0, 20),
            'events' => $events,
        ];
    }

    public function exportCsv(?string $from, ?string $to, ?string $eventType): string
    {
        $this->auth('callingpolicy.reports.export');
        $report = $this->usageReport($from, $to, $eventType, 5000);
        $lines = ['When,What happened,Caller,Number or peer,Policy,Detail'];
        foreach ($report['events'] as $e) {
            $lines[] = $this->csvRow([
                $e['occurred_at'],
                $e['event_label'],
                $e['caller_ext'],
                $e['peer_or_dialed'],
                $e['policy_name'],
                $e['detail'],
            ]);
        }

        return implode("\n", $lines) . "\n";
    }

    /** @param array<string, mixed> $payload */
    public function recordEvent(array $payload): void
    {
        // AMI consumer / internal - no HTTP auth
        $tenantId = trim((string) ($payload['tenant_id'] ?? ''));
        if ($tenantId === '') {
            return;
        }
        $ctx = TenantContext::forTenant($tenantId);
        $this->factory->tenant('calling_policy_events', $ctx)->insert([
            'event_type' => substr(trim((string) ($payload['event_type'] ?? 'unknown')), 0, 48),
            'policy_id' => ($payload['policy_id'] ?? null) ?: null,
            'caller_ext' => substr(trim((string) ($payload['caller_ext'] ?? '')), 0, 64),
            'peer_or_dialed' => substr(trim((string) ($payload['peer_or_dialed'] ?? '')), 0, 128),
            'route_id' => ($payload['route_id'] ?? null) ?: null,
            'detail' => substr(trim((string) ($payload['detail'] ?? '')), 0, 255),
            'occurred_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    private function eventLabel(string $type): string
    {
        return match ($type) {
            'policy_deny_internal' => 'Blocked internal call',
            'policy_deny_outbound' => 'Blocked outside call',
            'policy_deny_pattern' => 'Blocked number pattern',
            'policy_deny_feature' => 'Blocked feature code',
            'policy_deny_destination' => 'Blocked destination',
            'policy_deny_hours' => 'Blocked after hours',
            'pin_challenge' => 'PIN requested',
            'pin_success' => 'PIN accepted',
            'pin_failure' => 'PIN rejected',
            'account_code_success' => 'Account code accepted',
            'account_code_failure' => 'Account code rejected',
            default => $type,
        };
    }

    /** @param list<string|int|float|null> $cells */
    private function csvRow(array $cells): string
    {
        return implode(',', array_map(static function ($c): string {
            $s = (string) $c;
            if (str_contains($s, ',') || str_contains($s, '"') || str_contains($s, "\n")) {
                return '"' . str_replace('"', '""', $s) . '"';
            }

            return $s;
        }, $cells));
    }

    /** @return array<string, mixed> */
    private function require(TenantContext $ctx, string $id): array
    {
        $row = $this->factory->tenant('calling_policies', $ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('calling_policy');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row, TenantContext $ctx, bool $withMembers): array
    {
        $id = (string) $row['id'];
        $peers = [];
        foreach ($this->factory->tenant('calling_policy_internal_peers', $ctx)->where(['policy_id' => $id]) as $p) {
            $peers[] = (string) $p['peer_policy_id'];
        }
        $routes = [];
        foreach ($this->factory->tenant('calling_policy_outbound_routes', $ctx)->where(['policy_id' => $id]) as $p) {
            $routes[] = (string) $p['outbound_route_id'];
        }
        $closedRoutes = [];
        foreach ($this->factory->tenant('calling_policy_closed_outbound_routes', $ctx)->where(['policy_id' => $id]) as $p) {
            $closedRoutes[] = (string) $p['outbound_route_id'];
        }
        $pinRoutes = [];
        foreach ($this->factory->tenant('calling_policy_pin_routes', $ctx)->where(['policy_id' => $id]) as $p) {
            $pinRoutes[] = (string) $p['outbound_route_id'];
        }
        $acctRoutes = [];
        foreach ($this->factory->tenant('calling_policy_account_code_routes', $ctx)->where(['policy_id' => $id]) as $p) {
            $acctRoutes[] = (string) $p['outbound_route_id'];
        }
        $denies = [];
        foreach ($this->factory->tenant('calling_policy_pattern_denies', $ctx)->where(['policy_id' => $id]) as $p) {
            $denies[] = [
                'match' => (string) $p['match_pattern'],
                'label' => (string) ($p['label'] ?? ''),
                'sort_order' => (int) ($p['sort_order'] ?? 0),
            ];
        }
        usort($denies, static fn (array $a, array $b): int => $a['sort_order'] <=> $b['sort_order']);
        $destinations = [];
        foreach ($this->factory->tenant('calling_policy_destinations', $ctx)->where(['policy_id' => $id]) as $p) {
            $destinations[] = [
                'type' => (string) $p['destination_type'],
                'id' => (string) ($p['destination_id'] ?? ''),
            ];
        }
        $featureIds = [];
        foreach ($this->factory->tenant('calling_policy_features', $ctx)->where(['policy_id' => $id]) as $p) {
            $featureIds[] = (string) $p['feature_id'];
        }
        $members = ['extensions' => [], 'teams' => []];
        if ($withMembers) {
            $kind = (string) ($row['kind'] ?? 'outside');
            $slot = $kind === 'internal' ? 'calling_internal_policy_id' : 'calling_outside_policy_id';
            foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $e) {
                $match = trim((string) ($e[$slot] ?? ''));
                if ($match === '' && $kind !== 'internal') {
                    $match = trim((string) ($e['calling_policy_id'] ?? ''));
                }
                if ($match !== $id) {
                    continue;
                }
                $members['extensions'][] = [
                    'id' => (string) $e['id'],
                    'number' => (string) $e['number'],
                    'display_name' => (string) ($e['display_name'] ?? ''),
                ];
            }
            foreach ($this->factory->tenant('groups_groups', $ctx)->all() as $g) {
                $match = trim((string) ($g[$slot] ?? ''));
                if ($match === '' && $kind !== 'internal') {
                    $match = trim((string) ($g['calling_policy_id'] ?? ''));
                }
                if ($match !== $id) {
                    continue;
                }
                $members['teams'][] = [
                    'id' => (string) $g['id'],
                    'name' => (string) ($g['name'] ?? ''),
                ];
            }
        }

        $kind = (string) ($row['kind'] ?? 'outside');
        if (!in_array($kind, ['internal', 'outside'], true)) {
            $kind = 'outside';
        }
        $outboundMode = $this->normalizeOutboundMode(
            (string) ($row['outbound_mode'] ?? ''),
            $kind,
            $routes,
            $ctx,
            (string) ($row['template_key'] ?? ''),
        );
        $summary = $this->plainSummary($kind, (string) ($row['internal_mode'] ?? 'all'), $outboundMode, $routes, $ctx);

        return [
            'id' => $id,
            'name' => (string) $row['name'],
            'description' => (string) ($row['description'] ?? ''),
            'kind' => $kind,
            'template_key' => (string) ($row['template_key'] ?? ''),
            'enabled' => (int) ($row['enabled'] ?? 1) === 1,
            'internal_mode' => (string) ($row['internal_mode'] ?? 'all'),
            'outbound_mode' => $outboundMode,
            'destinations_mode' => (string) ($row['destinations_mode'] ?? 'all'),
            'features_mode' => (string) ($row['features_mode'] ?? 'all'),
            'pin_list_id' => (string) ($row['pin_list_id'] ?? ''),
            'pin_scope' => (string) ($row['pin_scope'] ?? 'none'),
            'account_code_mode' => (string) ($row['account_code_mode'] ?? 'off'),
            'account_code_list_id' => (string) ($row['account_code_list_id'] ?? ''),
            'business_hours_profile_id' => (string) ($row['business_hours_profile_id'] ?? ''),
            'closed_mode' => (string) ($row['closed_mode'] ?? 'unchanged'),
            'deny_sound' => (string) ($row['deny_sound'] ?? ''),
            'internal_peer_policy_ids' => $peers,
            'outbound_route_ids' => $routes,
            'closed_outbound_route_ids' => $closedRoutes,
            'pin_route_ids' => $pinRoutes,
            'account_code_route_ids' => $acctRoutes,
            'pattern_denies' => $denies,
            'destinations' => $destinations,
            'feature_ids' => $featureIds,
            'summary' => $summary,
            'summary_inside' => $kind === 'internal' ? $summary : '',
            'summary_outside' => $kind === 'outside' ? $summary : '',
            'members' => $members,
            'member_count' => count($members['extensions']) + count($members['teams']),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed>|null $existing
     * @return array{fields: array<string, mixed>, peers: list<string>, routes: list<string>, closed_routes: list<string>, pin_routes: list<string>, acct_routes: list<string>, denies: list<array{match:string,label:string,sort_order:int}>, destinations: list<array{type:string,id:string}>, features: list<string>}
     */
    private function normalize(array $payload, ?array $existing, TenantContext $ctx): array
    {
        $name = trim((string) ($payload['name'] ?? $existing['name'] ?? ''));
        if ($name === '') {
            throw new ValidationException(['name' => ['required']]);
        }
        $kind = (string) ($payload['kind'] ?? $existing['kind'] ?? 'outside');
        if (!in_array($kind, ['internal', 'outside'], true)) {
            throw new ValidationException(['kind' => ['invalid']]);
        }
        $templateKey = trim((string) ($payload['template_key'] ?? $existing['template_key'] ?? ''));
        $internal = (string) ($payload['internal_mode'] ?? $existing['internal_mode'] ?? 'all');
        if (!in_array($internal, ['all', 'same_policy', 'same_team', 'allow_policies'], true)) {
            throw new ValidationException(['internal_mode' => ['invalid']]);
        }
        $destMode = (string) ($payload['destinations_mode'] ?? $existing['destinations_mode'] ?? 'all');
        if (!in_array($destMode, ['all', 'allow_list', 'deny_list'], true)) {
            throw new ValidationException(['destinations_mode' => ['invalid']]);
        }
        $featMode = (string) ($payload['features_mode'] ?? $existing['features_mode'] ?? 'all');
        if (!in_array($featMode, ['all', 'allow_list', 'deny_list'], true)) {
            throw new ValidationException(['features_mode' => ['invalid']]);
        }
        $pinScope = (string) ($payload['pin_scope'] ?? $existing['pin_scope'] ?? 'none');
        if (!in_array($pinScope, ['none', 'listed_routes', 'all_non_emergency'], true)) {
            throw new ValidationException(['pin_scope' => ['invalid']]);
        }
        $acctMode = (string) ($payload['account_code_mode'] ?? $existing['account_code_mode'] ?? 'off');
        if (!in_array($acctMode, ['off', 'optional', 'required_listed', 'required_non_emergency'], true)) {
            throw new ValidationException(['account_code_mode' => ['invalid']]);
        }
        $closed = (string) ($payload['closed_mode'] ?? $existing['closed_mode'] ?? 'unchanged');
        if (!in_array($closed, ['unchanged', 'deny_non_emergency_outbound', 'deny_all_outbound', 'use_closed_route_allowlist'], true)) {
            throw new ValidationException(['closed_mode' => ['invalid']]);
        }
        $enabled = array_key_exists('enabled', $payload)
            ? (bool) $payload['enabled']
            : (bool) ($existing['enabled'] ?? true);

        $peers = $this->idList($payload['internal_peer_policy_ids'] ?? $existing['internal_peer_policy_ids'] ?? []);
        $routes = $kind === 'internal'
            ? []
            : $this->idList($payload['outbound_route_ids'] ?? $existing['outbound_route_ids'] ?? []);
        $outboundMode = 'none';
        if ($kind === 'internal') {
            // Internal policies only gate desk-to-desk; outside fields stay empty/defaults.
            $destMode = 'all';
            $featMode = 'all';
            $pinScope = 'none';
            $acctMode = 'off';
            $closed = 'unchanged';
            $routes = [];
            $outboundMode = 'none';
        } else {
            $outboundMode = $this->resolveOutboundMode($payload, $existing, $routes, $ctx);
            if ($outboundMode === 'none' || $outboundMode === 'all') {
                // "all" is intentional - dialplan expands to every usable Outside route at apply time.
                $routes = [];
            }
        }
        $closedRoutes = $this->idList($payload['closed_outbound_route_ids'] ?? $existing['closed_outbound_route_ids'] ?? []);
        $pinRoutes = $this->idList($payload['pin_route_ids'] ?? $existing['pin_route_ids'] ?? []);
        $acctRoutes = $this->idList($payload['account_code_route_ids'] ?? $existing['account_code_route_ids'] ?? []);
        $deniesIn = is_array($payload['pattern_denies'] ?? null)
            ? $payload['pattern_denies']
            : ($existing['pattern_denies'] ?? []);
        $denies = [];
        if ($kind === 'outside') {
            foreach ($deniesIn as $i => $d) {
                if (!is_array($d)) {
                    continue;
                }
                $match = ltrim(trim((string) ($d['match'] ?? '')), '_');
                if ($match === '' || !preg_match('/^[0-9A-Za-z*#XxNnZz.\[\]\-_!+@]+$/', $match)) {
                    throw new ValidationException(['pattern_denies' => ['invalid_pattern']]);
                }
                $denies[] = [
                    'match' => $match,
                    'label' => trim((string) ($d['label'] ?? '')),
                    'sort_order' => (int) ($d['sort_order'] ?? $i),
                ];
            }
        }
        $destIn = is_array($payload['destinations'] ?? null) ? $payload['destinations'] : ($existing['destinations'] ?? []);
        $destinations = [];
        if ($kind === 'outside') {
            foreach ($destIn as $d) {
                if (!is_array($d)) {
                    continue;
                }
                $type = trim((string) ($d['type'] ?? ''));
                if ($type === '') {
                    continue;
                }
                $destinations[] = ['type' => $type, 'id' => trim((string) ($d['id'] ?? ''))];
            }
        }
        $features = $kind === 'outside'
            ? $this->idList($payload['feature_ids'] ?? $existing['feature_ids'] ?? [])
            : [];

        $pinList = $kind === 'outside'
            ? trim((string) ($payload['pin_list_id'] ?? $existing['pin_list_id'] ?? ''))
            : '';
        $acctList = $kind === 'outside'
            ? trim((string) ($payload['account_code_list_id'] ?? $existing['account_code_list_id'] ?? ''))
            : '';
        $bh = $kind === 'outside'
            ? trim((string) ($payload['business_hours_profile_id'] ?? $existing['business_hours_profile_id'] ?? ''))
            : '';

        return [
            'fields' => [
                'name' => $name,
                'description' => trim((string) ($payload['description'] ?? $existing['description'] ?? '')),
                'kind' => $kind,
                'template_key' => $templateKey !== '' ? $templateKey : null,
                'enabled' => $enabled,
                'internal_mode' => $kind === 'internal' ? $internal : 'all',
                'outbound_mode' => $outboundMode,
                'destinations_mode' => $destMode,
                'features_mode' => $featMode,
                'pin_list_id' => $pinList !== '' ? $pinList : null,
                'pin_scope' => $pinScope,
                'account_code_mode' => $acctMode,
                'account_code_list_id' => $acctList !== '' ? $acctList : null,
                'business_hours_profile_id' => $bh !== '' ? $bh : null,
                'closed_mode' => $closed,
                'deny_sound' => trim((string) ($payload['deny_sound'] ?? $existing['deny_sound'] ?? '')) ?: null,
            ],
            'peers' => $kind === 'internal' ? $peers : [],
            'routes' => $routes,
            'closed_routes' => $kind === 'outside' ? $closedRoutes : [],
            'pin_routes' => $kind === 'outside' ? $pinRoutes : [],
            'acct_routes' => $kind === 'outside' ? $acctRoutes : [],
            'denies' => $denies,
            'destinations' => $destinations,
            'features' => $features,
        ];
    }

    /** @param array{peers: list<string>, routes: list<string>, closed_routes: list<string>, pin_routes: list<string>, acct_routes: list<string>, denies: list<array{match:string,label:string,sort_order:int}>, destinations: list<array{type:string,id:string}>, features: list<string>} $norm */
    private function replaceChildren(TenantContext $ctx, string $policyId, array $norm): void
    {
        $this->clearChildren($ctx, $policyId);
        foreach ($norm['peers'] as $peer) {
            $this->factory->tenant('calling_policy_internal_peers', $ctx)->insert([
                'policy_id' => $policyId,
                'peer_policy_id' => $peer,
            ]);
        }
        foreach ($norm['routes'] as $rid) {
            $this->factory->tenant('calling_policy_outbound_routes', $ctx)->insert([
                'policy_id' => $policyId,
                'outbound_route_id' => $rid,
            ]);
        }
        foreach ($norm['closed_routes'] as $rid) {
            $this->factory->tenant('calling_policy_closed_outbound_routes', $ctx)->insert([
                'policy_id' => $policyId,
                'outbound_route_id' => $rid,
            ]);
        }
        foreach ($norm['pin_routes'] as $rid) {
            $this->factory->tenant('calling_policy_pin_routes', $ctx)->insert([
                'policy_id' => $policyId,
                'outbound_route_id' => $rid,
            ]);
        }
        foreach ($norm['acct_routes'] as $rid) {
            $this->factory->tenant('calling_policy_account_code_routes', $ctx)->insert([
                'policy_id' => $policyId,
                'outbound_route_id' => $rid,
            ]);
        }
        foreach ($norm['denies'] as $d) {
            $this->factory->tenant('calling_policy_pattern_denies', $ctx)->insert([
                'policy_id' => $policyId,
                'match_pattern' => $d['match'],
                'label' => $d['label'],
                'sort_order' => $d['sort_order'],
            ]);
        }
        foreach ($norm['destinations'] as $d) {
            $this->factory->tenant('calling_policy_destinations', $ctx)->insert([
                'policy_id' => $policyId,
                'destination_type' => $d['type'],
                'destination_id' => $d['id'] !== '' ? $d['id'] : null,
            ]);
        }
        foreach ($norm['features'] as $fid) {
            $this->factory->tenant('calling_policy_features', $ctx)->insert([
                'policy_id' => $policyId,
                'feature_id' => $fid,
            ]);
        }
    }

    private function clearChildren(TenantContext $ctx, string $policyId): void
    {
        foreach ([
            'calling_policy_internal_peers',
            'calling_policy_outbound_routes',
            'calling_policy_closed_outbound_routes',
            'calling_policy_pin_routes',
            'calling_policy_account_code_routes',
            'calling_policy_pattern_denies',
            'calling_policy_destinations',
            'calling_policy_features',
        ] as $table) {
            foreach ($this->factory->tenant($table, $ctx)->where(['policy_id' => $policyId]) as $row) {
                $this->factory->tenant($table, $ctx)->delete((string) $row['id']);
            }
        }
    }

    /** @param list<mixed> $pins */
    private function replacePins(TenantContext $ctx, string $listId, array $pins): void
    {
        foreach ($this->factory->tenant('calling_pin_list_pins', $ctx)->where(['pin_list_id' => $listId]) as $row) {
            $this->factory->tenant('calling_pin_list_pins', $ctx)->delete((string) $row['id']);
        }
        foreach ($this->normalizePinValues($pins) as $row) {
            $this->factory->tenant('calling_pin_list_pins', $ctx)->insert([
                'pin_list_id' => $listId,
                'pin_hash' => password_hash($row['pin'], PASSWORD_DEFAULT),
                'pin_enc' => $this->secrets->encrypt($row['pin']),
                'label' => $row['label'],
            ]);
        }
    }

    /**
     * @param list<mixed> $pins
     * @return list<array{pin: string, label: string}>
     */
    private function normalizePinValues(array $pins): array
    {
        $out = [];
        $seen = [];
        foreach ($pins as $pin) {
            $plain = is_array($pin) ? trim((string) ($pin['pin'] ?? '')) : trim((string) $pin);
            if ($plain === '' || !preg_match('/^[0-9]{3,12}$/', $plain)) {
                continue;
            }
            if (isset($seen[$plain])) {
                continue;
            }
            $seen[$plain] = true;
            $out[] = [
                'pin' => $plain,
                'label' => is_array($pin) ? trim((string) ($pin['label'] ?? '')) : '',
            ];
        }

        return $out;
    }

    /** @param list<mixed> $codes */
    private function replaceAccountCodes(TenantContext $ctx, string $listId, array $codes): void
    {
        foreach ($this->factory->tenant('calling_account_codes', $ctx)->where(['list_id' => $listId]) as $row) {
            $this->factory->tenant('calling_account_codes', $ctx)->delete((string) $row['id']);
        }
        foreach ($codes as $code) {
            $plain = is_array($code) ? trim((string) ($code['code'] ?? '')) : trim((string) $code);
            if ($plain === '' || !preg_match('/^[0-9A-Za-z]{2,32}$/', $plain)) {
                continue;
            }
            $label = is_array($code) ? trim((string) ($code['label'] ?? '')) : '';
            $this->factory->tenant('calling_account_codes', $ctx)->insert([
                'list_id' => $listId,
                'code_hash' => password_hash($plain, PASSWORD_DEFAULT),
                'code_enc' => $this->secrets->encrypt($plain),
                'label' => $label,
            ]);
        }
    }

    /** @return list<string> plaintext PINs for dialplan compile only */
    public function decryptPinsForList(TenantContext $ctx, string $listId): array
    {
        $out = [];
        foreach ($this->factory->tenant('calling_pin_list_pins', $ctx)->where(['pin_list_id' => $listId]) as $row) {
            $enc = (string) ($row['pin_enc'] ?? '');
            if ($enc === '') {
                continue;
            }
            try {
                $out[] = $this->secrets->decrypt($enc);
            } catch (\Throwable) {
                continue;
            }
        }

        return $out;
    }

    /** @return list<string> */
    public function decryptAccountCodesForList(TenantContext $ctx, string $listId): array
    {
        $out = [];
        foreach ($this->factory->tenant('calling_account_codes', $ctx)->where(['list_id' => $listId]) as $row) {
            $enc = (string) ($row['code_enc'] ?? '');
            if ($enc === '') {
                continue;
            }
            try {
                $out[] = $this->secrets->decrypt($enc);
            } catch (\Throwable) {
                continue;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function pinListRow(TenantContext $ctx, string $id): array
    {
        $row = $this->factory->tenant('calling_pin_lists', $ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('pin_list');
        }

        return [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'description' => (string) ($row['description'] ?? ''),
            'pin_count' => count($this->factory->tenant('calling_pin_list_pins', $ctx)->where(['pin_list_id' => $id])),
        ];
    }

    /** @return array<string, mixed> */
    private function accountListRow(TenantContext $ctx, string $id): array
    {
        $row = $this->factory->tenant('calling_account_code_lists', $ctx)->find($id);
        if ($row === null) {
            throw new NotFoundException('account_list');
        }

        return [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'description' => (string) ($row['description'] ?? ''),
            'code_count' => count($this->factory->tenant('calling_account_codes', $ctx)->where(['list_id' => $id])),
        ];
    }

    /**
     * @return array<string, array{id:string,name:string,emergency:bool,patterns:list<array{match:string,prepend:string,prefix_remove:string,strip:int}>}>
     */
    private function outboundRoutePatterns(TenantContext $ctx): array
    {
        $out = [];
        foreach ($this->factory->tenant('outbound_routes', $ctx)->all() as $route) {
            if ((int) ($route['enabled'] ?? 1) !== 1) {
                continue;
            }
            $id = (string) $route['id'];
            $patterns = [];
            foreach ($this->factory->tenant('outbound_patterns', $ctx)->where(['route_id' => $id]) as $p) {
                $patterns[] = [
                    'match' => ltrim((string) ($p['match_pattern'] ?? ''), '_'),
                    'prepend' => (string) ($p['prepend'] ?? ''),
                    'prefix_remove' => (string) ($p['prefix_remove'] ?? ''),
                    'strip' => (int) ($p['strip_count'] ?? 0),
                ];
            }
            $out[$id] = [
                'id' => $id,
                'name' => (string) ($route['name'] ?? ''),
                'emergency' => (int) ($route['emergency'] ?? 0) === 1,
                'patterns' => $patterns,
            ];
        }

        return $out;
    }

    /** @param mixed $raw @return list<string> */
    private function idList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $v) {
            $s = trim((string) $v);
            if ($s !== '') {
                $out[$s] = $s;
            }
        }

        return array_values($out);
    }

    private function auth(string $perm): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), $perm);
    }

    private function effectiveSlot(string $tenantId, string $extensionNumber, string $slot): ?string
    {
        $ctx = TenantContext::forTenant($tenantId);
        $ext = null;
        foreach ($this->factory->tenant('extensions_extensions', $ctx)->all() as $row) {
            if ((string) ($row['number'] ?? '') === $extensionNumber) {
                $ext = $row;
                break;
            }
        }
        if ($ext === null) {
            return null;
        }
        $direct = $this->slotFromRow($ext, $slot);
        if ($direct !== '') {
            // Phone/user assignment always wins over the team default (even if the
            // assigned policy is missing/disabled - then that slot is unrestricted).
            return $this->policyExists($ctx, $direct, $slot) ? $direct : null;
        }
        $teamId = trim((string) ($ext['team_id'] ?? ''));
        if ($teamId === '') {
            return null;
        }
        $team = $this->factory->tenant('groups_groups', $ctx)->find($teamId);
        if ($team === null) {
            return null;
        }
        $fromTeam = $this->slotFromRow($team, $slot);
        if ($fromTeam !== '' && $this->policyExists($ctx, $fromTeam, $slot)) {
            return $fromTeam;
        }

        return null;
    }

    /** @param array<string, mixed> $row */
    private function slotFromRow(array $row, string $slot): string
    {
        if ($slot === 'internal') {
            return trim((string) ($row['calling_internal_policy_id'] ?? ''));
        }
        $outside = trim((string) ($row['calling_outside_policy_id'] ?? ''));
        if ($outside !== '') {
            return $outside;
        }

        return trim((string) ($row['calling_policy_id'] ?? ''));
    }

    private function policyExists(TenantContext $ctx, string $id, ?string $expectedKind = null): bool
    {
        $row = $this->factory->tenant('calling_policies', $ctx)->find($id);
        if ($row === null || (int) ($row['enabled'] ?? 1) !== 1) {
            return false;
        }
        if ($expectedKind === null) {
            return true;
        }
        $kind = (string) ($row['kind'] ?? 'outside');
        if ($expectedKind === 'internal') {
            return $kind === 'internal';
        }

        return $kind !== 'internal';
    }

    /** One-shot: copy legacy calling_policy_id → outside slot; stamp kind on old rows. */
    private function migrateLegacySlots(TenantContext $ctx): void
    {
        static $done = [];
        $key = $ctx->tenantId();
        if (isset($done[$key])) {
            return;
        }
        $done[$key] = true;
        try {
            foreach ($this->factory->tenant('calling_policies', $ctx)->all() as $row) {
                $id = (string) $row['id'];
                $patch = [];
                $kind = trim((string) ($row['kind'] ?? ''));
                if ($kind === '') {
                    $kind = 'outside';
                    $patch['kind'] = 'outside';
                }
                $routes = [];
                foreach ($this->factory->tenant('calling_policy_outbound_routes', $ctx)->where(['policy_id' => $id]) as $p) {
                    $routes[] = (string) $p['outbound_route_id'];
                }
                $mode = $this->normalizeOutboundMode(
                    (string) ($row['outbound_mode'] ?? ''),
                    $kind === 'internal' ? 'internal' : 'outside',
                    $routes,
                    $ctx,
                    (string) ($row['template_key'] ?? ''),
                );
                if (trim((string) ($row['outbound_mode'] ?? '')) !== $mode) {
                    $patch['outbound_mode'] = $mode;
                }
                if ($patch !== []) {
                    $this->factory->tenant('calling_policies', $ctx)->update($id, $patch);
                }
            }
            foreach (['extensions_extensions', 'groups_groups'] as $table) {
                foreach ($this->factory->tenant($table, $ctx)->all() as $row) {
                    $legacy = trim((string) ($row['calling_policy_id'] ?? ''));
                    $outside = trim((string) ($row['calling_outside_policy_id'] ?? ''));
                    if ($legacy !== '' && $outside === '') {
                        $this->factory->tenant($table, $ctx)->update((string) $row['id'], [
                            'calling_outside_policy_id' => $legacy,
                        ]);
                    }
                }
            }
        } catch (\Throwable) {
            // Columns may not exist until migrate - caller will fail loudly elsewhere.
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function assignmentPatch(TenantContext $ctx, array $payload): array
    {
        $patch = [];
        $hasOutside = array_key_exists('calling_outside_policy_id', $payload)
            || array_key_exists('calling_policy_id', $payload);
        $hasInternal = array_key_exists('calling_internal_policy_id', $payload);
        if ($hasOutside) {
            $pid = trim((string) ($payload['calling_outside_policy_id'] ?? $payload['calling_policy_id'] ?? ''));
            if ($pid !== '' && !$this->policyExists($ctx, $pid, 'outside')) {
                throw new ValidationException(['calling_outside_policy_id' => ['unknown']]);
            }
            $patch['calling_outside_policy_id'] = $pid !== '' ? $pid : null;
            $patch['calling_policy_id'] = $pid !== '' ? $pid : null;
        }
        if ($hasInternal) {
            $pid = trim((string) ($payload['calling_internal_policy_id'] ?? ''));
            if ($pid !== '' && !$this->policyExists($ctx, $pid, 'internal')) {
                throw new ValidationException(['calling_internal_policy_id' => ['unknown']]);
            }
            $patch['calling_internal_policy_id'] = $pid !== '' ? $pid : null;
        }
        if ($patch === []) {
            // Legacy single-field clients
            $pid = trim((string) ($payload['calling_policy_id'] ?? ''));
            if ($pid !== '' && !$this->policyExists($ctx, $pid, 'outside')) {
                throw new ValidationException(['calling_policy_id' => ['unknown']]);
            }
            $patch['calling_outside_policy_id'] = $pid !== '' ? $pid : null;
            $patch['calling_policy_id'] = $pid !== '' ? $pid : null;
        }

        return $patch;
    }

    /**
     * @param list<string> $routeIds
     */
    private function plainSummary(string $kind, string $internalMode, string $outboundMode, array $routeIds, TenantContext $ctx): string
    {
        if ($kind === 'internal') {
            return match ($internalMode) {
                'same_policy' => 'Only phones on this rule',
                'same_team' => 'Same team only',
                'allow_policies' => 'Selected rules only',
                default => 'Anyone inside',
            };
        }
        if ($outboundMode === 'none') {
            return 'No outside calls';
        }
        if ($outboundMode === 'all') {
            return 'All outside lines';
        }
        $usable = $this->usableOutboundRouteNames($ctx);
        if (count($routeIds) === 1) {
            $name = $usable[$routeIds[0]] ?? '';
            return $name !== '' ? 'Only: ' . $name : 'Only some outside lines';
        }
        if ($routeIds === []) {
            return 'Only some outside lines';
        }

        return 'Only some outside lines (' . count($routeIds) . ')';
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed>|null $existing
     * @param list<string> $routes
     */
    private function resolveOutboundMode(array $payload, ?array $existing, array $routes, TenantContext $ctx): string
    {
        $raw = trim((string) ($payload['outbound_mode'] ?? ''));
        if (in_array($raw, ['none', 'all', 'selected'], true)) {
            return $raw;
        }
        $outside = trim((string) ($payload['outside'] ?? ''));
        if ($outside === 'none') {
            return 'none';
        }
        if ($outside === 'all') {
            return 'all';
        }
        if ($outside === 'some' || $outside === 'selected') {
            return 'selected';
        }
        $templateKey = trim((string) ($payload['template_key'] ?? $existing['template_key'] ?? ''));
        $existingMode = trim((string) ($existing['outbound_mode'] ?? ''));
        if (in_array($existingMode, ['none', 'all', 'selected'], true)) {
            return $this->normalizeOutboundMode($existingMode, 'outside', $routes, $ctx, $templateKey);
        }

        return $this->normalizeOutboundMode('', 'outside', $routes, $ctx, $templateKey);
    }

    /** @param list<string> $routeIds */
    private function inferOutboundMode(array $routeIds, TenantContext $ctx): string
    {
        if ($routeIds === []) {
            return 'none';
        }
        $usable = array_keys($this->usableOutboundRouteNames($ctx));
        if ($usable !== [] && count(array_intersect($usable, $routeIds)) === count($usable)) {
            return 'all';
        }

        return 'selected';
    }

    /**
     * @param list<string> $routeIds
     */
    private function normalizeOutboundMode(string $stored, string $kind, array $routeIds, TenantContext $ctx, string $templateKey = ''): string
    {
        if ($kind === 'internal') {
            return 'none';
        }
        if (in_array($stored, ['none', 'all', 'selected'], true)) {
            // Migration defaulted everything to none - recover from linked routes / office starter.
            if ($stored === 'none' && $routeIds !== []) {
                return $this->inferOutboundMode($routeIds, $ctx);
            }
            if ($stored === 'none' && $routeIds === [] && $templateKey === 'office') {
                return 'all';
            }

            return $stored;
        }
        if ($templateKey === 'office') {
            return 'all';
        }
        if ($templateKey === 'lobby') {
            return 'none';
        }

        return $this->inferOutboundMode($routeIds, $ctx);
    }

    /** @return array<string, string> id => name */
    private function usableOutboundRouteNames(TenantContext $ctx): array
    {
        $usable = [];
        foreach ($this->factory->tenant('outbound_routes', $ctx)->all() as $r) {
            if ((int) ($r['enabled'] ?? 1) !== 1 || (int) ($r['emergency'] ?? 0) === 1) {
                continue;
            }
            $usable[(string) $r['id']] = (string) ($r['name'] ?? '');
        }

        return $usable;
    }

    /**
     * @param list<array{id:string,name:string,emergency:bool,enabled:bool}> $routes
     * @return list<array{key:string,title:string,blurb:string,kind:string}>
     */
    private function starterCatalog(array $routes): array
    {
        $starters = [
            [
                'key' => 'lobby',
                'title' => 'Lobby / front desk',
                'blurb' => 'Outside rule: blocks outside calls (emergency still works). Desk-to-desk needs a separate Inside rule.',
                'kind' => 'outside',
            ],
            [
                'key' => 'office',
                'title' => 'Normal office',
                'blurb' => 'Outside rule: all outside lines. Desk-to-desk needs a separate Inside rule if you want limits.',
                'kind' => 'outside',
            ],
            [
                'key' => 'staff_inside',
                'title' => 'Staff only inside',
                'blurb' => 'Inside rule: only phones on this rule may call each other. Outside lines need a separate Outside rule.',
                'kind' => 'internal',
            ],
            [
                'key' => 'team_inside',
                'title' => 'Within team only',
                'blurb' => 'Inside rule: only others on the same Team. Outside lines need a separate Outside rule.',
                'kind' => 'internal',
            ],
        ];
        foreach ($routes as $r) {
            if (!$r['enabled'] || $r['emergency']) {
                continue;
            }
            $starters[] = [
                'key' => 'route:' . $r['id'],
                'title' => 'Only allow: ' . $r['name'],
                'blurb' => 'Outside rule: only this Outside route. Desk-to-desk needs a separate Inside rule.',
                'kind' => 'outside',
                'more' => true,
            ];
        }

        return $starters;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildStarterPayload(TenantContext $ctx, string $key, string $name, string $routeId): array
    {
        $allRouteIds = [];
        foreach ($this->factory->tenant('outbound_routes', $ctx)->all() as $r) {
            if ((int) ($r['enabled'] ?? 1) === 1 && (int) ($r['emergency'] ?? 0) !== 1) {
                $allRouteIds[] = (string) $r['id'];
            }
        }
        if (str_starts_with($key, 'route:')) {
            $routeId = substr($key, 6);
            $key = 'route_only';
        }
        if ($key === 'route_only' && $routeId !== '') {
            $routeName = '';
            foreach ($this->factory->tenant('outbound_routes', $ctx)->all() as $r) {
                if ((string) $r['id'] === $routeId) {
                    $routeName = (string) ($r['name'] ?? '');
                    break;
                }
            }

            return [
                'name' => $name !== '' ? $name : ('Only: ' . ($routeName !== '' ? $routeName : 'route')),
                'kind' => 'outside',
                'template_key' => 'route:' . $routeId,
                'enabled' => true,
                'internal_mode' => 'all',
                'outbound_mode' => 'selected',
                'outbound_route_ids' => [$routeId],
            ];
        }

        return match ($key) {
            'lobby' => [
                'name' => $name !== '' ? $name : 'Lobby — no outside',
                'kind' => 'outside',
                'template_key' => 'lobby',
                'enabled' => true,
                'internal_mode' => 'all',
                'outbound_mode' => 'none',
                'outbound_route_ids' => [],
            ],
            'office' => [
                'name' => $name !== '' ? $name : 'Normal office — all lines',
                'kind' => 'outside',
                'template_key' => 'office',
                'enabled' => true,
                'internal_mode' => 'all',
                'outbound_mode' => 'all',
                'outbound_route_ids' => [],
            ],
            'staff_inside' => [
                'name' => $name !== '' ? $name : 'Staff only inside',
                'kind' => 'internal',
                'template_key' => 'staff_inside',
                'enabled' => true,
                'internal_mode' => 'same_policy',
                'outbound_route_ids' => [],
            ],
            'team_inside' => [
                'name' => $name !== '' ? $name : 'Within team only',
                'kind' => 'internal',
                'template_key' => 'team_inside',
                'enabled' => true,
                'internal_mode' => 'same_team',
                'outbound_route_ids' => [],
            ],
            default => throw new ValidationException(['starter' => ['unknown']]),
        };
    }
}
