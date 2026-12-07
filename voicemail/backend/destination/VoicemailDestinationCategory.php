<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Destination;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Destination\DestinationCategoryProvider;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;

/** Leave a message in a mailbox without ringing its phone first. */
final class VoicemailDestinationCategory implements DestinationCategoryProvider
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
    ) {
    }

    public function type(): string { return 'voicemail'; }
    public function label(): string { return 'Voicemail'; }
    public function order(): int { return 15; }
    public function requiresTarget(): bool { return true; }

    public function listTargets(TenantContext $context): array
    {
        $out = [];
        foreach ($this->factory->tenant('vm_mailboxes', $context)->filter([['enabled', '=', 1]]) as $box) {
            $ext = $this->extension($context, $box);
            if ($ext !== null) {
                $out[] = [
                    'id' => (string) $box['id'],
                    'label' => (string) $ext['number'] . ' — ' . (string) $ext['display_name'],
                    'meta' => ['number' => (string) $ext['number']],
                ];
            }
        }
        usort($out, static fn (array $a, array $b): int => strnatcmp($a['meta']['number'], $b['meta']['number']));

        return $out;
    }

    public function exists(TenantContext $context, ?string $id, ?string $arg = null): bool
    {
        return $this->number($context, $id) !== null;
    }

    public function compile(TenantContext $context, ?string $id, ?string $arg = null): array
    {
        $number = $this->number($context, $id);
        $slug = $this->tenants->slug($context->tenantId());
        if ($number === null || !$slug) {
            throw new \RuntimeException('Voicemail destination no longer exists');
        }

        // A status left by an earlier ring must not pick the busy greeting.
        return ['Set(VM_DIALSTATUS=)', 'Goto(tenant-' . $slug . '-vm,' . $number . ',1)'];
    }

    public function labelFor(TenantContext $context, ?string $id, ?string $arg = null): string
    {
        $number = $this->number($context, $id);

        return $number !== null ? 'Voicemail ' . $number : 'Missing voicemail';
    }

    private function number(TenantContext $context, ?string $id): ?string
    {
        $box = $id !== null && $id !== '' ? $this->factory->tenant('vm_mailboxes', $context)->find($id) : null;
        if ($box === null || empty($box['enabled'])) {
            return null;
        }
        $ext = $this->extension($context, $box);

        return $ext !== null ? (string) $ext['number'] : null;
    }

    /**
     * @param array<string, mixed> $box
     * @return array<string, mixed>|null
     */
    private function extension(TenantContext $context, array $box): ?array
    {
        $ext = $this->factory->tenant('extensions_extensions', $context)->find((string) $box['extension_id']);

        return $ext !== null && preg_match('/^\d{2,8}$/', (string) $ext['number']) === 1 && ($ext['status'] ?? 'active') === 'active' ? $ext : null;
    }
}
