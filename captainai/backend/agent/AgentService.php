<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Agent;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Destination\DestinationUsage;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiSpeech;
use CaptainPbx\Modules\CaptainAi\Service\CaptainAiVendorService;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class AgentService
{
    public const MAX_AGENTS = 50;

    public const MAX_TRANSFERS = 9;

    public const MAX_FAQS = 30;

    /** A fallback must not lead back to an AI agent, so menus and app steps are left out. */
    public const FALLBACK_TYPES = ['extension', 'ringgroup', 'queue', 'voicemail', 'hangup'];

    public const TRANSFER_TYPES = ['extension', 'ringgroup', 'queue', 'voicemail', 'ivr'];

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly DestinationRegistry $destinations,
        private readonly CaptainAiVendorService $vendors,
        private readonly TenantLookup $tenants,
        private readonly ExtensionLookup $extensions,
        private readonly AmiClient $ami,
        private readonly ApplyState $apply,
        private readonly CaptainAiSpeech $speech,
        /** @var iterable<DestinationUsage> */
        #[AutowireIterator('captain.destination_usage')]
        private readonly iterable $usage = [],
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(TenantContext $ctx): array
    {
        return array_map(self::present(...), $this->rows($ctx));
    }

    /** @return list<array<string, mixed>> */
    public function rows(TenantContext $ctx): array
    {
        return array_values($this->factory->tenant('captainai_agents', $ctx)->filter([], 'name'));
    }

    /** @return array<string, mixed>|null */
    public function row(TenantContext $ctx, ?string $id): ?array
    {
        return $id === null || $id === '' ? null : $this->factory->tenant('captainai_agents', $ctx)->find($id);
    }

    /** @return array<string, mixed> */
    public function get(TenantContext $ctx, string $id): array
    {
        return self::present($this->row($ctx, $id) ?? throw new NotFoundException('Unknown agent.'));
    }

    /**
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    public function create(TenantContext $ctx, array $in): array
    {
        $records = $this->factory->tenant('captainai_agents', $ctx);
        if ($records->count() >= self::MAX_AGENTS) {
            throw new ValidationException(['name' => ['An organization can have at most ' . self::MAX_AGENTS . ' agents.']]);
        }

        $id = $records->insert($this->clean($ctx, $in));
        $this->apply->markPending();

        return $this->get($ctx, $id);
    }

    /**
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    public function update(TenantContext $ctx, string $id, array $in): array
    {
        $old = $this->get($ctx, $id);
        $this->factory->tenant('captainai_agents', $ctx)->update($id, $this->clean($ctx, $in + $old));
        $new = $this->get($ctx, $id);
        // The other settings are read when a call starts.
        if (self::routing($new) !== self::routing($old)) {
            $this->apply->markPending();
        }

        return $new;
    }

    public function delete(TenantContext $ctx, string $id): void
    {
        $this->get($ctx, $id);
        $used = [];
        foreach ($this->usage as $u) {
            $used = [...$used, ...$u->usedBy($ctx, 'ai_agent', $id)];
        }
        if ($used !== []) {
            throw new ConflictException('This agent is still used in ' . implode(', ', array_slice($used, 0, 5)) . '. Remove it there first, or switch the agent off: callers then go to its fallback.');
        }
        $this->factory->tenant('captainai_agents', $ctx)->delete($id);
        $this->apply->markPending();
    }

    /**
     * The parts of an agent that are written into the dialplan.
     *
     * @param array<string, mixed> $a
     * @return list<mixed>
     */
    private static function routing(array $a): array
    {
        return [$a['name'], $a['fallback'], $a['language'], $a['voice'], $a['handoff'], $a['protection']['blocked'], array_map(static fn (array $t): array => [$t['key'], $t['name'], $t['type'], $t['id'], $t['arg']], $a['transfers'])];
    }

    /** True when a vendor is switched on for voice agents. */
    public function ready(): bool
    {
        return $this->vendors->agentCredentials() !== null;
    }

    /**
     * Voices of the vendor that runs voice agents, or of the one that would: agents can be prepared before
     * the platform switches a vendor on. Empty when there is none.
     *
     * @return list<array{id: string, label: string, language: string, gender?: string, sample?: string}>
     */
    public function voices(): array
    {
        $vendor = $this->vendors->agentCredentials() ?? $this->vendors->agentVendors(true)[0] ?? null;

        return $vendor === null ? [] : $this->speech->agentVoices($vendor['vendor'], $vendor['api_key']);
    }

    /** @return string the number that rings; it is the caller of the test */
    public function testCall(TenantContext $ctx, string $id, string $extensionId): string
    {
        $agent = $this->get($ctx, $id);
        $ext = null;
        foreach ($this->extensions->compileHints() as $e) {
            if ($e['tenant_id'] === $ctx->tenantId() && $e['id'] === $extensionId) {
                $ext = $e;
            }
        }
        if ($ext === null) {
            throw new ValidationException(['extension_id' => ['Choose an extension of this organization.']]);
        }
        $slug = (string) $this->tenants->slug((string) $ctx->tenantId());
        $ok = $slug !== '' && $this->ami->originateDialplan([
            'channel' => 'Local/' . $ext['number'] . '@' . EndpointName::extensions($slug) . '/n',
            'context' => EndpointName::aiAgent($slug, $id),
            'exten' => 's',
            'priority' => '1',
            'callerid' => '"' . (preg_replace('/[^A-Za-z0-9 ._-]/', '', $agent['name']) ?: 'Voice agent') . '" <' . $ext['number'] . '>',
            'timeout' => 30000,
            'account' => (string) $ctx->tenantId(),
            'variables' => ['__CAPTAIN_AI_TEST' => '1'],
        ]);
        if (!$ok) {
            throw new ValidationException(['extension_id' => ['The phone system did not start the call. Press Sync & Apply, then try again.']]);
        }

        return (string) $ext['number'];
    }

    /**
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    private function clean(TenantContext $ctx, array $in): array
    {
        $errors = [];
        $text = static fn (string $k, int $max): string => mb_substr(trim(is_scalar($in[$k] ?? null) ? (string) $in[$k] : ''), 0, $max);
        $name = $text('name', 64);
        $prompt = $text('prompt', 12000) ?: AgentDefaults::PROMPT;
        if ($name === '') {
            $errors['name'] = ['Give the agent a name.'];
        }
        $faqs = self::faqs($in['faqs'] ?? []);
        $facts = AgentDefaults::facts($in['facts'] ?? null);
        $own = mb_strlen($prompt) + mb_strlen($text('about', 12000) . implode('', $facts)) + array_sum(array_map(static fn (array $f): int => mb_strlen($f['q'] . $f['a']) + 7, $faqs));
        if ($own > AgentDefaults::MAX_OWN_TEXT) {
            $errors['about'] = ['Instructions, facts and ready answers are too long together: ' . number_format($own) . ' of ' . number_format(AgentDefaults::MAX_OWN_TEXT) . ' characters.'];
        }
        $language = $text('language', 16) ?: 'en';
        if (preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})?$/', $language) !== 1) {
            $errors['language'] = ['Unknown language.'];
        }
        $voice = $text('voice', 64);
        if (preg_match('/^[A-Za-z0-9._-]*$/', $voice) !== 1) {
            $errors['voice'] = ['Unknown voice.'];
        }
        $fallback = is_array($in['fallback'] ?? null) ? $in['fallback'] : [];
        $ref = $this->target($ctx, $fallback, self::FALLBACK_TYPES);
        if ($ref === null) {
            $errors['fallback'] = ['Choose where calls go when the agent cannot talk: an extension, ring group, queue, voicemail or hang up.'];
        }
        $email = $text('notify_email', 190);
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['notify_email'] = ['Use one email address, or leave it empty.'];
        }
        $transfers = [];
        foreach (is_array($in['transfers'] ?? null) ? array_slice($in['transfers'], 0, self::MAX_TRANSFERS) : [] as $i => $t) {
            $t = is_array($t) ? $t : [];
            $to = $this->target($ctx, $t, self::TRANSFER_TYPES);
            $label = mb_substr(trim((string) ($t['name'] ?? '')), 0, 64);
            if ($to === null || $label === '') {
                $errors['transfers'] = ['Every transfer needs a name and a destination inside this organization.'];
                continue;
            }
            $key = (string) ($t['key'] ?? '');
            // Keys are never reused, so an old dialplan can not send a caller to a newer choice.
            if (preg_match('/^t[0-9a-f]{8}$/', $key) !== 1 || in_array($key, array_column($transfers, 'key'), true)) {
                $key = 't' . bin2hex(random_bytes(4));
            }
            $transfers[] = [
                'key' => $key,
                'name' => $label,
                'when' => mb_substr(trim((string) ($t['when'] ?? '')), 0, 300),
                'type' => $to->type,
                'id' => $to->id,
                'arg' => $to->arg,
            ];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return [
            'name' => $name,
            'enabled' => !isset($in['enabled']) || !empty($in['enabled']) ? 1 : 0,
            'language' => $language,
            'voice' => $voice,
            'greeting' => $text('greeting', 1000),
            'prompt' => $prompt,
            'about' => $text('about', 12000),
            'facts' => json_encode($facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'notify_email' => $email,
            'max_seconds' => max(60, min(3600, (int) ($in['max_seconds'] ?? 600))),
            'silence_seconds' => max(5, min(120, (int) ($in['silence_seconds'] ?? 20))),
            'fallback_type' => $ref->type,
            'fallback_id' => $ref->id,
            'fallback_arg' => $ref->arg,
            'memory' => json_encode(AgentMemory::clean($in['memory'] ?? null), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'handoff' => json_encode(AgentHandoff::clean($in['handoff'] ?? null), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'faqs' => json_encode($faqs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'protection' => json_encode(AgentProtection::clean($in['protection'] ?? null), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'transfers' => json_encode($transfers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * @param array<string, mixed> $in
     * @param list<string> $types
     */
    private function target(TenantContext $ctx, array $in, array $types): ?DestinationRef
    {
        $type = (string) ($in['type'] ?? '');
        if (!in_array($type, $types, true)) {
            return null;
        }
        $ref = new DestinationRef($type, trim((string) ($in['id'] ?? '')) ?: null, trim((string) ($in['arg'] ?? '')) ?: null);

        return $this->destinations->exists($ctx, $ref) ? $ref : null;
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    public static function present(array $r): array
    {
        return [
            'id' => (string) $r['id'],
            'name' => (string) $r['name'],
            'enabled' => (bool) $r['enabled'],
            'language' => (string) $r['language'],
            'voice' => (string) $r['voice'],
            'greeting' => (string) $r['greeting'],
            'prompt' => (string) $r['prompt'],
            'about' => (string) ($r['about'] ?? ''),
            'facts' => AgentDefaults::facts(json_decode((string) ($r['facts'] ?? ''), true)),
            'notify_email' => (string) $r['notify_email'],
            'max_seconds' => (int) $r['max_seconds'],
            'silence_seconds' => (int) $r['silence_seconds'],
            'fallback' => ['type' => (string) $r['fallback_type'], 'id' => $r['fallback_id'], 'arg' => $r['fallback_arg']],
            'protection' => AgentProtection::of($r),
            'memory' => AgentMemory::of($r),
            'handoff' => AgentHandoff::of($r),
            'faqs' => self::faqs(json_decode((string) ($r['faqs'] ?? ''), true)),
            'transfers' => self::transfers($r),
        ];
    }

    /** @return list<array{q: string, a: string}> */
    public static function faqs(mixed $in): array
    {
        $out = [];
        foreach (is_array($in) ? $in : [] as $x) {
            $text = static fn (string $k, int $n): string => mb_substr(trim(is_array($x) && is_scalar($x[$k] ?? null) ? (string) $x[$k] : ''), 0, $n);
            if ($text('q', 1) !== '' && $text('a', 1) !== '' && count($out) < self::MAX_FAQS) {
                $out[] = ['q' => $text('q', 300), 'a' => $text('a', 1000)];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $agent row */
    public static function faqPrompt(array $agent): string
    {
        $list = self::faqs(json_decode((string) ($agent['faqs'] ?? ''), true));

        return $list === [] ? '' : "\nAnswers from our team. Use them in your own short words when they fit:\n"
            . implode("\n", array_map(static fn (array $x): string => 'Q: ' . $x['q'] . "\nA: " . $x['a'], $list));
    }

    /**
     * @param array<string, mixed> $r
     * @return list<array{key: string, name: string, when: string, type: string, id: ?string, arg: ?string}>
     */
    public static function transfers(array $r): array
    {
        $list = json_decode((string) ($r['transfers'] ?? ''), true);

        return is_array($list) ? array_values($list) : [];
    }
}
