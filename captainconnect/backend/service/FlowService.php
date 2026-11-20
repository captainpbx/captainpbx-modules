<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Service;

use CaptainPbx\CaptainCore\Database\Repository\Records;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;

/**
 * Call flows that use an app, chosen as a destination anywhere calls are routed:
 *   flow   "Ask an app": the app answers with what to do next (one step at a time)
 *   lookup "Look up the caller": the app returns the caller's name and, if it wants, where to send them
 *   listen "Stream call audio": a copy of the call audio goes to the app; the call carries on
 *   talk   "Let an app talk with the caller": two-way audio with the app (for example a voice assistant)
 * Every one has a "then / if the app does not answer" destination, so callers never hit silence.
 */
final class FlowService
{
    public const KINDS = ['flow', 'lookup', 'listen', 'talk'];

    /** What an app may answer in an "Ask an app" step. */
    public const ACTIONS = ['transfer', 'hangup', 'play', 'gather', 'say_number', 'talk', 'continue'];

    public const MAX_STEPS = 20;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly DestinationRegistry $destinations,
        private readonly WebhookSender $sender,
        private readonly PromptLookup $prompts,
        private readonly SigningSecrets $secrets,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(TenantContext $ctx, ?string $kind = null): array
    {
        $rows = $kind === null ? $this->flows($ctx)->filter([], 'name') : $this->flows($ctx)->filter([['kind', '=', $kind]], 'name');

        return array_map(fn (array $r): array => $this->present($ctx, $r), $rows);
    }

    /** @return array<string, mixed> */
    public function row(TenantContext $ctx, string $id): array
    {
        $r = $this->flows($ctx)->find($id);
        if ($r === null) {
            throw new NotFoundException('Call flow not found');
        }

        return $r;
    }

    /** @return array<string, mixed> */
    public function get(TenantContext $ctx, string $id): array
    {
        return $this->present($ctx, $this->row($ctx, $id));
    }

    /** @param array<string, mixed> $p */
    public function save(TenantContext $ctx, ?string $id, array $p): array
    {
        $old = $id !== null ? $this->row($ctx, $id) : null;
        $kind = $old !== null ? (string) $old['kind'] : (string) ($p['kind'] ?? '');
        $errors = [];
        if (!in_array($kind, self::KINDS, true)) {
            $errors['kind'][] = 'Choose what the app should do with the call.';
        }
        $name = mb_substr(trim((string) ($p['name'] ?? '')), 0, 128);
        if ($name === '') {
            $errors['name'][] = 'Give it a name, for example "Support line assistant".';
        } else {
            foreach ($this->flows($ctx)->where(['kind' => $kind, 'name' => $name]) as $r) {
                if ((string) $r['id'] !== (string) $id) {
                    $errors['name'][] = 'This name is already used.';
                }
            }
        }
        $appId = (string) ($p['app_id'] ?? '');
        $app = $appId !== '' ? $this->factory->tenant('captainconnect_apps', $ctx)->find($appId) : null;
        if ($app === null) {
            $errors['app_id'][] = 'Choose the app.';
        }
        $url = trim((string) ($p['url'] ?? ''));
        $audio = in_array($kind, ['listen', 'talk'], true);
        try {
            AppService::assertUrl($url, 'url');
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
            if ($audio && !in_array($scheme, ['wss', 'ws'], true)) {
                $errors['url'][] = 'Live audio needs a WebSocket address starting with wss://.';
            }
            if (!$audio && !in_array($scheme, ['https', 'http'], true)) {
                $errors['url'][] = 'Use the app address starting with https://.';
            }
        } catch (ValidationException $e) {
            $errors += $e->errors();
        }
        $timeout = max(1, min(10, (int) ($p['timeout'] ?? 3)));
        $nextType = (string) ($p['next_type'] ?? 'hangup');
        $nextId = ($p['next_id'] ?? '') !== '' ? (string) $p['next_id'] : null;
        $nextArg = ($p['next_arg'] ?? '') !== '' ? mb_substr((string) $p['next_arg'], 0, 128) : null;
        try {
            $ref = new DestinationRef($nextType, $nextId, $nextArg);
            if (str_starts_with($nextType, 'connect_')) {
                $errors['next_type'][] = 'Choose a destination outside Captain Connect.';
            } elseif (!$this->destinations->exists($ctx, $ref)) {
                $errors['next_type'][] = 'Choose where the call goes next.';
            }
        } catch (\InvalidArgumentException) {
            $errors['next_type'][] = 'Choose where the call goes next.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $data = [
            'kind' => $kind,
            'name' => $name,
            'app_id' => $appId,
            'url' => $url,
            'timeout' => $timeout,
            'mode' => $kind === 'listen' ? 'both' : null,
            'format' => $audio ? 'standard' : null,
            'next_type' => $nextType,
            'next_id' => $nextId,
            'next_arg' => $nextArg,
            'enabled' => array_key_exists('enabled', $p) ? (filter_var($p['enabled'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0) : (int) ($old['enabled'] ?? 1),
        ];
        if ($id === null) {
            $id = $this->flows($ctx)->insert($data);
        } else {
            $this->flows($ctx)->update($id, $data);
        }

        return $this->get($ctx, $id);
    }

    public function delete(TenantContext $ctx, string $id): void
    {
        $this->row($ctx, $id);
        $this->flows($ctx)->forceDelete($id);
    }

    /** Fallback / "then" destination as dialplan lines. */
    public function nextLines(TenantContext $ctx, array $flow): array
    {
        return $this->destinations->compileOrHangup($ctx, new DestinationRef((string) $flow['next_type'], $flow['next_id'] !== null ? (string) $flow['next_id'] : null, $flow['next_arg'] !== null ? (string) $flow['next_arg'] : null));
    }

    /**
     * One step of "Ask an app" or "Look up the caller", called from the dialplan. Always returns a
     * safe instruction: anything slow, broken or unknown becomes "continue" (the fallback).
     *
     * @param array{call_id: string, from: string, to: string, digits: string, step: int} $call
     * @return array<string, string>
     */
    public function ask(TenantContext $ctx, string $flowId, array $call): array
    {
        $flow = $this->flows($ctx)->find($flowId);
        if ($flow === null || !(bool) $flow['enabled'] || !in_array((string) $flow['kind'], ['flow', 'lookup'], true) || $call['step'] > self::MAX_STEPS) {
            return ['action' => 'continue'];
        }
        $app = $this->factory->tenant('captainconnect_apps', $ctx)->find((string) $flow['app_id']);
        if ($app === null || !(bool) $app['enabled']) {
            return ['action' => 'continue'];
        }
        $lookup = (string) $flow['kind'] === 'lookup';
        $request = [
            'id' => 'req_' . bin2hex(random_bytes(8)),
            'type' => $lookup ? 'call.lookup' : 'call.flow',
            'version' => 1,
            'occurred_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'data' => array_filter([
                'call_id' => $call['call_id'],
                'from' => $call['from'],
                'to' => $call['to'],
                'flow' => (string) $flow['name'],
                'step' => $lookup ? null : $call['step'],
                'digits' => $lookup ? null : $call['digits'],
            ], static fn (mixed $v): bool => $v !== null),
        ];
        $res = $this->sender->send((string) $flow['url'], (string) $this->secrets->open((string) $app['secret']), $request, $this->secrets->open($app['prev_secret'] !== null ? (string) $app['prev_secret'] : null), (int) $flow['timeout'] * 1000);
        $reply = $res['ok'] ? json_decode($res['body'], true) : null;
        if (!is_array($reply)) {
            return ['action' => 'continue'];
        }

        return $lookup ? self::lookupStep($reply) : $this->flowStep($ctx, $reply);
    }

    /** @return array<string, string> */
    public static function lookupStep(array $reply): array
    {
        $out = ['action' => 'continue', 'name' => self::name($reply['caller_name'] ?? '')];
        $to = self::number($reply['route_to'] ?? '');
        if ($to !== '') {
            $out['action'] = 'transfer';
            $out['to'] = $to;
        }
        if (($reply['block'] ?? false) === true) {
            $out['action'] = 'hangup';
        }

        return $out;
    }

    /** @return array<string, string> */
    private function flowStep(TenantContext $ctx, array $reply): array
    {
        $action = (string) ($reply['action'] ?? '');
        $out = ['action' => in_array($action, self::ACTIONS, true) ? $action : 'continue', 'name' => self::name($reply['caller_name'] ?? '')];
        switch ($out['action']) {
            case 'transfer':
                $out['to'] = self::number($reply['to'] ?? '');
                if ($out['to'] === '') {
                    $out['action'] = 'continue';
                }
                break;
            case 'play':
            case 'gather':
                $file = $this->prompt($ctx, (string) ($reply['prompt'] ?? ''));
                if ($file === null && $out['action'] === 'play') {
                    $out['action'] = 'continue';
                    break;
                }
                $out['file'] = $file ?? '';
                if ($out['action'] === 'gather') {
                    $out['max'] = (string) max(1, min(20, (int) ($reply['max_digits'] ?? 1)));
                    $out['timeout'] = (string) max(1, min(30, (int) ($reply['timeout'] ?? 5)));
                }
                break;
            case 'say_number':
                $out['number'] = preg_replace('/\D/', '', (string) ($reply['number'] ?? '')) ?? '';
                $out['number'] = substr($out['number'], 0, 15);
                if ($out['number'] === '') {
                    $out['action'] = 'continue';
                }
                break;
            case 'talk':
                $talk = null;
                $want = (string) ($reply['live_audio'] ?? '');
                foreach ($this->flows($ctx)->where(['kind' => 'talk', 'enabled' => 1]) as $t) {
                    if ($want === '' || $want === (string) $t['name'] || $want === (string) $t['id']) {
                        $talk = $t;
                        break;
                    }
                }
                if ($talk === null) {
                    $out['action'] = 'continue';
                } else {
                    $out['talk'] = (string) $talk['id'];
                }
                break;
        }

        return $out;
    }

    /** Prompt by id or name (from Sounds → Prompts). */
    private function prompt(TenantContext $ctx, string $ref): ?string
    {
        if ($ref === '') {
            return null;
        }
        foreach ($this->prompts->listReady($ctx) as $p) {
            if ((string) $p['id'] === $ref || strcasecmp((string) $p['name'], $ref) === 0) {
                return $this->prompts->playbackPath($ctx, (string) $p['id']);
            }
        }

        return null;
    }

    private static function number(mixed $v): string
    {
        $s = preg_replace('/[\s().-]/', '', is_scalar($v) ? (string) $v : '') ?? '';

        return preg_match('/^\+?[0-9*#]{2,32}$/', $s) === 1 ? $s : '';
    }

    /** Caller name safe for the phone display and the dialplan. */
    private static function name(mixed $v): string
    {
        $s = is_scalar($v) ? (string) $v : '';
        $s = preg_replace('/[^\p{L}\p{N} .\'&\/-]/u', '', $s) ?? '';

        return mb_substr(trim($s), 0, 40);
    }

    /** @return array<string, mixed> */
    private function present(TenantContext $ctx, array $r): array
    {
        $app = $this->factory->tenant('captainconnect_apps', $ctx)->find((string) $r['app_id']);
        $next = '';
        try {
            $next = $this->destinations->labelFor($ctx, new DestinationRef((string) $r['next_type'], $r['next_id'] !== null ? (string) $r['next_id'] : null, $r['next_arg'] !== null ? (string) $r['next_arg'] : null));
        } catch (\Throwable) {
        }

        return [
            'id' => (string) $r['id'],
            'kind' => (string) $r['kind'],
            'name' => (string) $r['name'],
            'app_id' => (string) $r['app_id'],
            'app_name' => (string) ($app['name'] ?? ''),
            'url' => (string) $r['url'],
            'timeout' => (int) $r['timeout'],
            'next_type' => (string) $r['next_type'],
            'next_id' => $r['next_id'] !== null ? (string) $r['next_id'] : null,
            'next_arg' => $r['next_arg'] !== null ? (string) $r['next_arg'] : null,
            'next_label' => $next,
            'enabled' => (bool) $r['enabled'],
        ];
    }

    private function flows(TenantContext $ctx): Records
    {
        return $this->factory->tenant('captainconnect_flows', $ctx);
    }
}
