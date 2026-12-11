<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Outbound\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\TransactionManager;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\CaptainCore\Telephony\TrunkDirectory;

final class OutboundService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly TenantLookup $tenants,
        private readonly TrunkDirectory $trunks,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly TransactionManager $tx,
        private readonly ApplyState $apply,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $this->auth('outbound.read');
        return $this->listIn($this->current->requireTenant());
    }

    /**
     * @return list<array{key: string, label: string, example: string, help: string}>
     */
    public function alertVariables(): array
    {
        $this->auth('outbound.read');
        return OutboundAlertTemplate::catalog();
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{subject: string, body: string, variables: list<array{key: string, label: string, example: string, help: string}>}
     */
    public function previewAlertEmail(array $payload): array
    {
        $this->auth('outbound.read');
        $renderer = new OutboundAlertTemplate();
        $subject = trim((string) ($payload['notify_email_subject'] ?? ''));
        $body = (string) ($payload['notify_email_body'] ?? '');
        if ($subject === '') {
            $subject = OutboundAlertTemplate::defaultSubject();
        }
        if (trim($body) === '') {
            $body = OutboundAlertTemplate::defaultBody();
        }
        $sample = OutboundAlertTemplate::sampleVars();
        if (isset($payload['vars']) && is_array($payload['vars'])) {
            foreach ($payload['vars'] as $k => $v) {
                if (is_scalar($v) || $v === null) {
                    $sample[strtolower((string) $k)] = $v === null ? '' : (string) $v;
                }
            }
        }

        return [
            'subject' => $renderer->render($subject, $sample),
            'body' => $renderer->render($body, $sample),
            'variables' => OutboundAlertTemplate::catalog(),
        ];
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $this->auth('outbound.read');
        return $this->hydrate($this->require($this->current->requireTenant(), $id), $this->current->requireTenant());
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function create(array $payload): array
    {
        $this->auth('outbound.write');
        $ctx = $this->current->requireTenant();
        [$fields, $patterns, $trunkIds] = $this->normalize($payload, []);
        $id = $this->tx->run(function () use ($ctx, $fields, $patterns, $trunkIds): string {
            $id = $this->factory->tenant('outbound_routes', $ctx)->insert($fields);
            $this->replaceChildren($ctx, $id, $patterns, $trunkIds);
            return $id;
        });
        $this->apply->markPending();
        return $this->hydrate($this->require($ctx, $id), $ctx);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function update(string $id, array $payload): array
    {
        $this->auth('outbound.write');
        $ctx = $this->current->requireTenant();
        $old = $this->hydrate($this->require($ctx, $id), $ctx);
        [$fields, $patterns, $trunkIds] = $this->normalize($payload, $old);
        $this->tx->run(function () use ($ctx, $id, $fields, $patterns, $trunkIds): void {
            $this->factory->tenant('outbound_routes', $ctx)->update($id, $fields);
            $this->replaceChildren($ctx, $id, $patterns, $trunkIds);
        });
        $this->apply->markPending();
        return $this->hydrate($this->require($ctx, $id), $ctx);
    }

    public function delete(string $id): void
    {
        $this->auth('outbound.write');
        $ctx = $this->current->requireTenant();
        $this->require($ctx, $id);
        $this->tx->run(function () use ($ctx, $id): void {
            $this->deleteWhere($this->factory->tenant('outbound_patterns', $ctx), 'route_id', $id);
            $this->deleteWhere($this->factory->tenant('outbound_route_trunks', $ctx), 'route_id', $id);
            $this->factory->tenant('outbound_routes', $ctx)->delete($id);
        });
        $this->apply->markPending();
    }

    /** @param list<string> $ids */
    public function reorder(array $ids): void
    {
        $this->auth('outbound.write');
        $ctx = $this->current->requireTenant();
        $known = array_column($this->factory->tenant('outbound_routes', $ctx)->all(), null, 'id');
        if (count($ids) !== count($known) || array_diff($ids, array_keys($known)) !== []) {
            throw new ValidationException(['ids' => ['must_include_all_routes']]);
        }
        foreach (array_values($ids) as $i => $id) {
            $this->factory->tenant('outbound_routes', $ctx)->update($id, ['priority' => $i + 1]);
        }
        $this->apply->markPending();
    }

    /** @return list<array{tenant_slug: string, context: TenantContext, routes: list<array<string, mixed>>}> */
    public function compileSets(): array
    {
        $out = [];
        foreach ($this->tenants->activeTenants() as $tenant) {
            $ctx = TenantContext::forTenant((string) $tenant['id']);
            $out[] = ['tenant_slug' => (string) $tenant['slug'], 'context' => $ctx, 'routes' => $this->listIn($ctx)];
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function trunkOptions(): array
    {
        $this->auth('outbound.read');
        return $this->trunks->listForTenant($this->current->requireTenant());
    }

    /** @return list<array<string, mixed>> */
    private function listIn(TenantContext $ctx): array
    {
        return array_map(fn (array $r): array => $this->hydrate($r, $ctx), $this->factory->tenant('outbound_routes', $ctx)->filter([], 'priority'));
    }

    /** @return array<string, mixed> */
    private function require(TenantContext $ctx, string $id): array
    {
        return $this->factory->tenant('outbound_routes', $ctx)->find($id) ?? throw new NotFoundException('Outbound route not found');
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function hydrate(array $row, TenantContext $ctx): array
    {
        unset($row['tenant_id']);
        $row['enabled'] = (bool) $row['enabled'];
        $row['emergency'] = (bool) $row['emergency'];
        $row['notify_email_enabled'] = (bool) ($row['notify_email_enabled'] ?? false);
        $row['notify_email'] = (string) ($row['notify_email'] ?? '');
        $row['notify_excess'] = (bool) ($row['notify_excess'] ?? false);
        $row['notify_in_app'] = array_key_exists('notify_in_app', $row) ? (bool) $row['notify_in_app'] : true;
        $row['notify_email_subject'] = (string) ($row['notify_email_subject'] ?? '');
        $row['notify_email_body'] = (string) ($row['notify_email_body'] ?? '');
        if ($row['notify_email_subject'] === '') {
            $row['notify_email_subject'] = OutboundAlertTemplate::defaultSubject();
        }
        if (trim($row['notify_email_body']) === '') {
            $row['notify_email_body'] = OutboundAlertTemplate::defaultBody();
        }
        $patterns = $this->factory->tenant('outbound_patterns', $ctx)->filter([['route_id', '=', $row['id']]], 'sort_order');
        $row['patterns'] = array_map(static fn (array $p): array => [
            'match' => (string) $p['match_pattern'], 'prepend' => (string) $p['prepend'],
            'prefix_remove' => (string) $p['prefix_remove'], 'strip' => (int) $p['strip_count'],
            'match_cid' => (string) ($p['match_cid'] ?? ''),
        ], $patterns);
        $links = $this->factory->tenant('outbound_route_trunks', $ctx)->filter([['route_id', '=', $row['id']]], 'sort_order');
        $row['trunk_ids'] = array_values(array_map(static fn (array $r): string => (string) $r['trunk_id'], $links));
        return $row;
    }

    private function prepend(string $raw): string
    {
        $raw = trim($raw);
        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        return (str_starts_with($raw, '+') ? '+' : '') . $digits;
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>, 2: list<string>} */
    private function normalize(array $payload, array $old): array
    {
        $name = trim((string) ($payload['name'] ?? $old['name'] ?? ''));
        $patterns = $payload['patterns'] ?? $old['patterns'] ?? [];
        $trunkIds = $payload['trunk_ids'] ?? $old['trunk_ids'] ?? [];
        if ($name === '' || !is_array($patterns) || $patterns === [] || !is_array($trunkIds) || $trunkIds === []) {
            throw new ValidationException(['route' => ['name_patterns_and_trunks_required']]);
        }
        $cleanPatterns = [];
        foreach ($patterns as $pattern) {
            if (!is_array($pattern)) continue;
            $match = ltrim(trim((string) ($pattern['match'] ?? '')), '_');
            if ($match === '' || preg_match('/^[0-9A-Z+*#!.XNZ\[\]-]+$/i', $match) !== 1) {
                throw new ValidationException(['patterns' => ['invalid']]);
            }
            // Optional: only callers whose extension number matches this pattern use this line of the route.
            $cid = ltrim(trim((string) ($pattern['match_cid'] ?? '')), '_');
            if ($cid !== '' && preg_match('/^[0-9A-Z+*#!.XNZ\[\]-]+$/i', $cid) !== 1) {
                throw new ValidationException(['patterns' => ['invalid_caller_match']]);
            }
            $cleanPatterns[] = [
                'match_cid' => strtoupper($cid),
                'match' => $match, // A leading + is kept (international format); otherwise digits only.
                'prepend' => $this->prepend((string) ($pattern['prepend'] ?? '')),
                'prefix_remove' => preg_replace('/\D+/', '', (string) ($pattern['prefix_remove'] ?? '')) ?? '',
                'strip' => max(0, min(32, (int) ($pattern['strip'] ?? 0))),
            ];
        }
        $cleanTrunks = [];
        foreach (array_values(array_unique(array_map('strval', $trunkIds))) as $id) {
            $this->trunks->assertRoutable($id, $this->current->context()->isTenant() ? $this->current->requireTenant() : throw new ValidationException(['tenant' => ['required']]));
            $cleanTrunks[] = $id;
        }
        $cidMode = (string) ($payload['cid_mode'] ?? $old['cid_mode'] ?? 'keep_extension');
        $record = (string) ($payload['record'] ?? $old['record'] ?? 'inherit');
        $notifyEmail = trim((string) ($payload['notify_email'] ?? $old['notify_email'] ?? ''));
        $notifyEmailEnabled = array_key_exists('notify_email_enabled', $payload)
            ? !empty($payload['notify_email_enabled'])
            : !empty($old['notify_email_enabled'] ?? false);
        if ($notifyEmailEnabled && ($notifyEmail === '' || filter_var($notifyEmail, FILTER_VALIDATE_EMAIL) === false)) {
            throw new ValidationException(['notify_email' => ['valid_email_required']]);
        }
        $notifyExcess = array_key_exists('notify_excess', $payload)
            ? !empty($payload['notify_excess'])
            : !empty($old['notify_excess'] ?? false);
        $notifyInApp = array_key_exists('notify_in_app', $payload)
            ? !empty($payload['notify_in_app'])
            : (array_key_exists('notify_in_app', $old) ? !empty($old['notify_in_app']) : true);
        $subject = trim((string) ($payload['notify_email_subject'] ?? $old['notify_email_subject'] ?? ''));
        $body = (string) ($payload['notify_email_body'] ?? $old['notify_email_body'] ?? '');
        if ($subject === '') {
            $subject = OutboundAlertTemplate::defaultSubject();
        }
        if (trim($body) === '') {
            $body = OutboundAlertTemplate::defaultBody();
        }
        if (strlen($subject) > 255) {
            throw new ValidationException(['notify_email_subject' => ['too_long']]);
        }
        return [[
            'name' => $name, 'priority' => max(1, (int) ($payload['priority'] ?? $old['priority'] ?? 100)),
            'emergency' => !empty($payload['emergency'] ?? $old['emergency'] ?? false) ? 1 : 0,
            'enabled' => array_key_exists('enabled', $payload) ? (!empty($payload['enabled']) ? 1 : 0) : (!empty($old['enabled'] ?? true) ? 1 : 0),
            'outbound_cid' => trim((string) ($payload['outbound_cid'] ?? $old['outbound_cid'] ?? '')),
            'cid_mode' => in_array($cidMode, ['force','keep_extension','keep_trunk_default'], true) ? $cidMode : 'keep_extension',
            'record' => in_array($record, ['inherit','yes','no','ondemand'], true) ? $record : 'inherit',
            'notify_email_enabled' => $notifyEmailEnabled ? 1 : 0,
            'notify_email' => $notifyEmail,
            'notify_excess' => $notifyExcess ? 1 : 0,
            'notify_in_app' => $notifyInApp ? 1 : 0,
            'notify_email_subject' => $subject,
            'notify_email_body' => $body,
        ], $cleanPatterns, $cleanTrunks];
    }

    /** @param list<array<string, mixed>> $patterns @param list<string> $trunkIds */
    private function replaceChildren(TenantContext $ctx, string $id, array $patterns, array $trunkIds): void
    {
        $p = $this->factory->tenant('outbound_patterns', $ctx);
        $t = $this->factory->tenant('outbound_route_trunks', $ctx);
        $this->deleteWhere($p, 'route_id', $id);
        $this->deleteWhere($t, 'route_id', $id);
        foreach ($patterns as $i => $row) {
            $p->insert(['route_id' => $id, 'match_pattern' => $row['match'], 'prepend' => $row['prepend'], 'prefix_remove' => $row['prefix_remove'], 'strip_count' => $row['strip'], 'match_cid' => $row['match_cid'] !== '' ? $row['match_cid'] : null, 'sort_order' => $i]);
        }
        foreach ($trunkIds as $i => $trunkId) $t->insert(['route_id' => $id, 'trunk_id' => $trunkId, 'sort_order' => $i]);
    }

    private function deleteWhere(object $records, string $key, string $value): void
    {
        foreach ($records->where([$key => $value]) as $row) $records->delete((string) $row['id']);
    }
    private function auth(string $permission): void { $this->authorizer->authorize($this->session->requireIdentity(), $permission); }
}
