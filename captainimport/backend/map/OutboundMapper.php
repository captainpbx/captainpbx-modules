<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Map;

final class OutboundMapper
{
    /**
     * @param list<array<string, mixed>> $routes
     * @param list<array<string, mixed>> $pinsets
     * @param list<array<string, mixed>> $usage
     * @return list<array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}>
     */
    public function map(array $routes, array $pinsets, array $usage, array $extensionRoutes = []): array
    {
        $items = [];
        // Routes that only some extensions may use: route id => extension numbers.
        $allowed = [];
        foreach ($extensionRoutes as $row) {
            $rid = is_array($row) ? trim((string) ($row['route_id'] ?? '')) : '';
            $ext = is_array($row) ? trim((string) ($row['exten'] ?? '')) : '';
            if ($rid !== '' && preg_match('/^[0-9]+$/', $ext) === 1) {
                $allowed[$rid][$ext] = true;
            }
        }
        $emergency = false;
        foreach ($routes as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['route_id'] ?? $row['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                $name = 'Route ' . $id;
            }
            $key = 'route:' . $id;
            if ($this->truthy($row['emergency_route'] ?? false)) {
                $emergency = true;
            }
            if ($this->set($row['time_group_id'] ?? null) || $this->set($row['calendar_id'] ?? null) || $this->set($row['calendar_group_id'] ?? null)) {
                $items[] = $this->item('outbound_route', $key, [
                    'source_id' => $key,
                    'name' => $name,
                ], 'skip', [['severity' => 'info', 'code' => 'time_group_deferred', 'field' => 'time']]);
                continue;
            }
            $issues = [];
            $patterns = [];
            $rawPatterns = $row['patterns'] ?? [];
            if (is_string($rawPatterns)) {
                $decoded = json_decode($rawPatterns, true);
                $rawPatterns = is_array($decoded) ? $decoded : [];
            }
            if (is_array($rawPatterns)) {
                foreach ($rawPatterns as $pattern) {
                    if (!is_array($pattern)) {
                        continue;
                    }
                    $prefix = trim((string) ($pattern['match_pattern_prefix'] ?? ''));
                    $pass = trim((string) ($pattern['match_pattern_pass'] ?? $pattern['match'] ?? ''));
                    $match = $prefix . $pass;
                    if ($match === '' || preg_match('/^[0-9A-Z+*#!.XNZ\[\]-]+$/i', $match) !== 1) {
                        $issues[] = ['severity' => 'warning', 'code' => 'pattern_invalid', 'field' => 'patterns'];
                        continue;
                    }
                    $cid = ltrim(trim((string) ($pattern['match_cid'] ?? '')), '_');
                    $patterns[] = [
                        'match' => $match,
                        'match_cid' => preg_match('/^[0-9A-Z+*#!.XNZ\[\]-]+$/i', $cid) === 1 ? $cid : '',
                        'prepend' => trim((string) ($pattern['prepend_digits'] ?? $pattern['prepend'] ?? '')),
                        'prefix_remove' => $prefix,
                    ];
                }
            }
            if (isset($allowed[$id]) && $this->truthy($row['emergency_route'] ?? false)) {
                // Emergency numbers must work from every phone, so an extension limit is not copied here.
                $issues[] = ['severity' => 'info', 'code' => 'emergency_route_open_to_all', 'field' => 'patterns'];
            } elseif (isset($allowed[$id]) && $patterns !== []) {
                // Only the listed extensions may use this route: one line per extension, matched on the caller.
                $limited = [];
                foreach ($patterns as $pattern) {
                    if ($pattern['match_cid'] !== '') {
                        $limited[] = $pattern;
                        continue;
                    }
                    foreach (array_keys($allowed[$id]) as $ext) {
                        $limited[] = ['match_cid' => (string) $ext] + $pattern;
                    }
                }
                $patterns = $limited;
                $issues[] = ['severity' => 'warning', 'code' => 'route_limited_to_extensions', 'field' => 'patterns', 'message_params' => ['count' => count($allowed[$id])]];
            }
            $trunkRefs = [];
            $rawTrunks = $row['trunks'] ?? [];
            if (is_string($rawTrunks)) {
                $decoded = json_decode($rawTrunks, true);
                $rawTrunks = is_array($decoded) ? $decoded : [];
            }
            if (is_array($rawTrunks)) {
                foreach ($rawTrunks as $trunk) {
                    $trunkId = is_array($trunk) ? trim((string) ($trunk['trunk_id'] ?? $trunk['trunkid'] ?? '')) : trim((string) $trunk);
                    if ($trunkId !== '') {
                        $trunkRefs[] = 'trunk:' . $trunkId;
                    }
                }
            }
            $status = 'new';
            if ($patterns === []) {
                $status = 'skip';
                $issues[] = ['severity' => 'warning', 'code' => 'pattern_invalid', 'field' => 'patterns'];
            }
            if ($trunkRefs === []) {
                $status = 'skip';
                $issues[] = ['severity' => 'warning', 'code' => 'no_trunk', 'field' => 'trunk_ids'];
            }
            if ($this->truthy($row['intracompany_route'] ?? false)) {
                $issues[] = ['severity' => 'info', 'code' => 'intracompany', 'field' => 'name'];
            }
            if (trim((string) ($row['mohclass'] ?? '')) !== '') {
                $issues[] = ['severity' => 'info', 'code' => 'route_moh', 'field' => 'moh'];
            }
            // Route caller ID: "override" always uses it; otherwise the old system used it only for desks without
            // their own caller ID, which here means the desk's own number wins.
            $routeCid = trim((string) ($row['outcid'] ?? ''));
            $override = str_contains(strtolower((string) ($row['outcid_mode'] ?? '')), 'override');
            if ($routeCid !== '' && !$override) {
                $issues[] = ['severity' => 'info', 'code' => 'route_cid_fallback', 'field' => 'outbound_cid'];
            }
            $items[] = $this->item('outbound_route', $key, [
                'source_id' => $key,
                'name' => $this->clip($name, 128),
                'patterns' => $patterns,
                'trunk_refs' => $trunkRefs,
                'emergency' => $this->truthy($row['emergency_route'] ?? false),
                'enabled' => true,
                // Routes are tried in order; keep the old order.
                'priority' => max(1, (int) ($row['seq'] ?? 0) + 1),
                'outbound_cid' => $override ? $routeCid : '',
                'cid_mode' => $override && $routeCid !== '' ? 'force' : 'keep_extension',
            ], $status, $issues);
            $pin = trim((string) ($row['password'] ?? ''));
            if ($pin !== '' && $status === 'new') {
                $pinOk = preg_match('/^[0-9]{3,12}$/', $pin) === 1;
                $items[] = $this->item('calling_policy', 'policy:route:' . $id, [
                    'source_id' => 'policy:route:' . $id,
                    'name' => $this->clip($name . ' PIN', 128),
                    'pin' => $pin,
                    'route_ref' => $key,
                    'pin_scope' => 'listed_routes',
                ], $pinOk ? 'new' : 'skip', [[
                    'severity' => $pinOk ? 'info' : 'warning',
                    'code' => $pinOk ? 'pin_route' : 'pin_invalid',
                    'field' => 'pin',
                ]]);
            }
        }
        $usedBy = [];
        foreach ($usage as $row) {
            if (!is_array($row)) {
                continue;
            }
            $pinsetId = trim((string) ($row['pinsets_id'] ?? $row['pinset_id'] ?? ''));
            $routeId = trim((string) ($row['route_id'] ?? $row['foreign_id'] ?? ''));
            if ($pinsetId !== '' && $routeId !== '') {
                $usedBy[$pinsetId] = 'route:' . $routeId;
            }
        }
        foreach ($pinsets as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['pinsets_id'] ?? $row['id'] ?? ''));
            $pins = $this->pins($row['passwords'] ?? $row['pins'] ?? '');
            if ($id === '' || $pins === []) {
                continue;
            }
            $name = trim((string) ($row['description'] ?? $row['name'] ?? ''));
            if ($name === '') {
                $name = 'PIN list ' . $id;
            }
            $valid = [];
            foreach ($pins as $pin) {
                if (preg_match('/^[0-9]{3,12}$/', $pin) === 1) {
                    $valid[] = $pin;
                }
            }
            $routeRef = $usedBy[$id] ?? '';
            $payload = [
                'source_id' => 'policy:pinset:' . $id,
                'name' => $this->clip($name, 128),
                'pin' => $valid,
                'pin_scope' => $routeRef !== '' ? 'listed_routes' : 'all_non_emergency',
            ];
            if ($routeRef !== '') {
                $payload['route_ref'] = $routeRef;
            }
            $items[] = $this->item('calling_policy', 'policy:pinset:' . $id, $payload, $valid === [] ? 'skip' : 'new', [[
                'severity' => $valid === [] ? 'warning' : 'info',
                'code' => $valid === [] ? 'pin_invalid' : 'pinset_scope',
                'field' => 'pin',
            ]]);
        }
        if ($routes !== [] && !$emergency) {
            $items[] = $this->item('calling_policy', 'policy:emergency-missing', [
                'source_id' => 'policy:emergency-missing',
                'name' => 'Emergency',
            ], 'skip', [['severity' => 'warning', 'code' => 'emergency_missing', 'field' => 'emergency']]);
        }

        return $items;
    }

    /** @return list<string> */
    private function pins(mixed $value): array
    {
        if (is_array($value)) {
            $parts = $value;
        } else {
            $parts = preg_split('/[\s,]+/', trim((string) $value)) ?: [];
        }
        $out = [];
        foreach ($parts as $part) {
            $pin = trim((string) $part);
            if ($pin !== '') {
                $out[] = $pin;
            }
        }

        return $out;
    }

    private function set(mixed $value): bool
    {
        $text = trim((string) $value);

        return $text !== '' && $text !== '0';
    }

    private function truthy(mixed $value): bool
    {
        if (is_array($value)) {
            return $value !== [];
        }
        $text = strtolower(trim((string) $value));

        return in_array($text, ['1', 'true', 'yes', 'on'], true);
    }

    private function clip(string $value, int $max): string
    {
        return strlen($value) <= $max ? $value : substr($value, 0, $max);
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<array<string, mixed>> $issues
     * @return array{kind: string, natural_key: string, payload: array<string, mixed>, status: string, issues: list<array<string, mixed>>}
     */
    private function item(string $kind, string $key, array $payload, string $status, array $issues): array
    {
        return [
            'kind' => $kind,
            'natural_key' => $key,
            'payload' => $payload,
            'status' => $status,
            'issues' => $issues,
        ];
    }
}
