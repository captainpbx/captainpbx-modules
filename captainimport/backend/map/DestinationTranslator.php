<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Map;

/**
 * Source "context,exten,priority" strings become a Captain destination.
 * Unmapped strings are blockers with a picker. They are never stored as hangup.
 */
final class DestinationTranslator
{
    /**
     * @param array<string, mixed> $context language, setcid, and miscdest rows keyed by id
     * @return array{
     *   type: string,
     *   ref: string,
     *   arg: string,
     *   deferred: bool,
     *   blocked: bool,
     *   builtin: bool,
     *   issues: list<array<string, mixed>>
     * }
     */
    public function translate(string $raw, array $context = []): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return $this->builtin('hangup', [[
                'severity' => 'warning',
                'code' => 'dest_empty',
                'field' => 'destination',
            ]]);
        }
        $parts = array_map('trim', explode(',', $raw));
        $contextName = strtolower($parts[0] ?? '');
        $exten = $parts[1] ?? '';
        $extenLower = strtolower($exten);

        if ($contextName === 'from-did-direct' || ($contextName === 'ext-local' && preg_match('/^[0-9]+$/', $exten) === 1)) {
            return $this->mapped('extension', 'number:' . $exten, '', true);
        }
        if ($contextName === 'ext-local' && preg_match('/^vm([busi])([0-9]+)$/i', $exten, $vm) === 1) {
            $arg = match (strtolower($vm[1])) {
                'b' => 'busy',
                'u' => 'unavail',
                's' => 'nomsg',
                default => 'instructions',
            };

            return $this->mapped('voicemail', 'number:' . $vm[2], $arg, true, [[
                'severity' => 'info',
                'code' => 'vm_variant',
                'field' => 'destination',
                'message_params' => ['variant' => $arg],
            ]]);
        }
        if ($contextName === 'ext-findmefollow' && preg_match('/^FM([0-9]+)$/i', $exten, $fm) === 1) {
            return $this->mapped('extension', 'number:' . $fm[1], '', true);
        }
        if ($contextName === 'ext-group' && preg_match('/^[0-9]+$/', $exten) === 1) {
            return $this->mapped('ringgroup', 'ringgroup:' . $exten, '', true);
        }
        if ($contextName === 'ext-queues' && preg_match('/^[0-9]+$/', $exten) === 1) {
            return $this->mapped('queue', 'queue:' . $exten, '', true);
        }
        if (preg_match('/^queuecallback-([0-9]+)$/', $contextName, $callback) === 1) {
            return $this->queueCallback($raw, $callback[1], $context);
        }
        if (preg_match('/^ivr-([0-9]+)$/', $contextName, $ivr) === 1 && $extenLower === 's') {
            return $this->mapped('ivr', 'ivr:src-' . $ivr[1], '', true);
        }
        if ($contextName === 'timeconditions' && $exten !== '') {
            return $this->mapped('businesshours', 'profile:' . $exten, '', true);
        }
        if ($contextName === 'app-daynight' && $exten !== '') {
            return $this->mapped('businesshours', 'profile:daynight:' . $exten, '', true);
        }
        if (preg_match('/^app-announcement-([0-9]+)$/', $contextName, $ann) === 1 && $extenLower === 's') {
            return $this->mapped('announcement', 'announcement:' . $ann[1], '', true);
        }
        if ($contextName === 'ext-meetme' && preg_match('/^[0-9]+$/', $exten) === 1) {
            return $this->mapped('conference', 'conference:' . $exten, '', true);
        }
        if ($contextName === 'app-pagegroups' && preg_match('/^[0-9]+$/', $exten) === 1) {
            return $this->mapped('page', 'page:' . $exten, '', true);
        }
        if ($contextName === 'app-parking' || $contextName === 'park-hints' || $contextName === 'parkplus') {
            return $this->mapped('parking', 'parking:default', '', true);
        }
        if ($contextName === 'app-blackhole' && in_array($extenLower, ['hangup', 'busy', 'congestion'], true)) {
            return $this->builtin($extenLower, []);
        }
        if ($contextName === 'app-blackhole' && in_array($extenLower, ['zapateller', 'musiconhold', 'ring', 'no-service'], true)) {
            return $this->builtin('hangup', [[
                'severity' => 'info',
                'code' => 'blackhole_nearest',
                'field' => 'destination',
                'message_params' => ['source' => $extenLower],
            ]]);
        }
        if ($contextName === 'ext-miscdests') {
            $dial = $this->lookup($context, 'miscdests', $exten, 'destdial');

            return $this->blocker($raw, 'Create a desk with no phone that always forwards to ' . ($dial !== '' ? $dial : 'that number') . ', or pick another destination.', [
                'kind' => 'forward_desk',
                'number' => $dial,
            ]);
        }
        if ($contextName === 'app-directory') {
            return $this->blocker($raw, 'There is no dial-by-name destination. Build an IVR menu, or pick another destination.');
        }
        if ($contextName === 'app-languages' || $contextName === 'app-setcid') {
            return $this->passthrough($raw, $contextName, $exten, $context);
        }
        if (in_array($contextName, ['ext-vmblast', 'ext-dynroute', 'disa', 'callback', 'customdests'], true) || str_starts_with($contextName, 'custom-')) {
            return $this->blocker($raw, 'This destination is not supported. Pick where the call should go.');
        }

        return $this->blocker($raw, 'This destination is not supported. Pick where the call should go.');
    }

    /**
     * Fields stored on a payload. Deferred targets are hangup until pass 2.
     * Blockers do not store hangup.
     *
     * @param array<string, mixed> $translated
     * @return array<string, mixed>
     */
    public function fields(array $translated, string $prefix = 'destination'): array
    {
        $refKey = $prefix === 'destination' ? 'dest_ref' : $prefix . '_ref';
        $blockedKey = $prefix === 'destination' ? 'dest_blocked' : $prefix . '_blocked';
        if (!empty($translated['blocked'])) {
            return [
                $prefix . '_type' => '',
                $blockedKey => true,
                'dest_source' => (string) ($translated['source'] ?? ''),
            ];
        }
        $deferred = !empty($translated['deferred']);
        $out = [
            $prefix . '_type' => $deferred ? 'hangup' : (string) $translated['type'],
            $refKey => $deferred ? (string) $translated['ref'] : '',
            $blockedKey => false,
        ];
        if ($prefix === 'destination') {
            $out['destination_arg'] = (string) ($translated['arg'] ?? '');
            $out['dest_deferred'] = $deferred;
            if ($deferred) {
                $out['enabled'] = false;
            }
        } else {
            $out[$prefix . '_arg'] = (string) ($translated['arg'] ?? '');
            $out[$prefix . '_deferred'] = $deferred;
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $issues
     * @return array{type: string, ref: string, arg: string, deferred: bool, blocked: bool, builtin: bool, issues: list<array<string, mixed>>, source: string}
     */
    private function mapped(string $type, string $ref, string $arg, bool $deferred, array $issues = []): array
    {
        return [
            'type' => $type,
            'ref' => $ref,
            'arg' => $arg,
            'deferred' => $deferred,
            'blocked' => false,
            'builtin' => false,
            'issues' => $issues,
            'source' => '',
        ];
    }

    /**
     * @param list<array<string, mixed>> $issues
     * @return array{type: string, ref: string, arg: string, deferred: bool, blocked: bool, builtin: bool, issues: list<array<string, mixed>>, source: string}
     */
    private function builtin(string $type, array $issues): array
    {
        return [
            'type' => $type,
            'ref' => '',
            'arg' => '',
            'deferred' => false,
            'blocked' => false,
            'builtin' => true,
            'issues' => $issues,
            'source' => '',
        ];
    }

    /**
     * @param array<string, mixed> $suggestion
     * @return array{type: string, ref: string, arg: string, deferred: bool, blocked: bool, builtin: bool, issues: list<array<string, mixed>>, source: string}
     */
    private function blocker(string $raw, string $suggestion, array $suggestionExtra = []): array
    {
        return [
            'type' => '',
            'ref' => '',
            'arg' => '',
            'deferred' => false,
            'blocked' => true,
            'builtin' => false,
            'source' => $raw,
            'issues' => [[
                'severity' => 'blocker',
                'code' => 'dest_unmapped',
                'field' => 'destination',
                'message_params' => ['source' => $raw],
                'suggestion' => ['picker' => true, 'text' => $suggestion] + $suggestionExtra,
            ]],
        ];
    }

    /**
     * @param array<string, mixed> $context
     * @return array{type: string, ref: string, arg: string, deferred: bool, blocked: bool, builtin: bool, issues: list<array<string, mixed>>, source: string}
     */
    private function queueCallback(string $raw, string $callbackId, array $context): array
    {
        // "Request a callback" belongs to a queue add-on that is not copied. Send callers to the queue that used
        // this callback, if one did; otherwise hang up, so the rest of the menu still comes in.
        foreach ($context['queues'] ?? [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $extension = trim((string) ($row['extension'] ?? $row['id'] ?? ''));
            if ($extension !== '' && trim((string) ($row['callback_id'] ?? '')) === $callbackId) {
                return $this->mapped('queue', 'queue:' . $extension, '', true, [[
                    'severity' => 'info',
                    'code' => 'queue_callback',
                    'field' => 'destination',
                    'message_params' => ['queue' => $extension],
                ]]);
            }
        }

        return $this->builtin('hangup', [[
            'severity' => 'warning',
            'code' => 'queue_callback_dropped',
            'field' => 'destination',
            'message_params' => ['source' => $raw],
        ]]);
    }

    /**
     * @param array<string, mixed> $context
     * @return array{type: string, ref: string, arg: string, deferred: bool, blocked: bool, builtin: bool, issues: list<array<string, mixed>>, source: string}
     */
    private function passthrough(string $raw, string $contextName, string $id, array $context): array
    {
        $table = $contextName === 'app-languages' ? 'languages' : 'setcid';
        $lost = $contextName === 'app-languages' ? 'language' : 'caller_id';
        $row = $this->row($context, $table, $id);
        $next = trim((string) ($row['dest'] ?? $row['destination'] ?? ''));
        $final = $next !== '' ? $this->translate($next, $context) : null;
        $text = $lost === 'language'
            ? 'The language change is not copied.'
            : 'The caller ID change is not copied.';
        if ($final !== null && $final['type'] !== '' && empty($final['blocked'])) {
            $text .= ' Suggested target: ' . $final['type'] . ' ' . $final['ref'] . '.';
        }
        $suggestion = ['picker' => true, 'text' => $text, 'lost' => $lost];
        if ($final !== null && empty($final['blocked']) && $final['type'] !== '') {
            $suggestion['destination_type'] = $final['type'];
            $suggestion['ref'] = $final['ref'];
        }

        return [
            'type' => '',
            'ref' => '',
            'arg' => '',
            'deferred' => false,
            'blocked' => true,
            'builtin' => false,
            'source' => $raw,
            'issues' => [[
                'severity' => 'blocker',
                'code' => 'passthrough_lost',
                'field' => 'destination',
                'message_params' => ['source' => $raw, 'lost' => $lost],
                'suggestion' => $suggestion,
            ]],
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function lookup(array $context, string $table, string $id, string $field): string
    {
        $row = $this->row($context, $table, $id);

        return trim((string) ($row[$field] ?? ''));
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function row(array $context, string $table, string $id): array
    {
        $rows = $context[$table] ?? [];
        if (!is_array($rows)) {
            return [];
        }
        if (isset($rows[$id]) && is_array($rows[$id])) {
            return $rows[$id];
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rid = (string) ($row['id'] ?? $row['language_id'] ?? $row['cid_id'] ?? $row['miscdests_id'] ?? '');
            if ($rid === $id) {
                return $row;
            }
        }

        return [];
    }
}
