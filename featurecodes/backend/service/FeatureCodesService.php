<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\FeatureCodes\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\TransactionManager;
use CaptainPbx\CaptainCore\FeatureCode\EffectiveFeatureCode;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodePattern;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeRegistry;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class FeatureCodesService
{
    public function __construct(
        private readonly FeatureCodeRegistry $registry,
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        private readonly TransactionManager $tx,
        private readonly ApplyState $apply,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $this->auth('featurecodes.read');
        $ctx = $this->current->requireTenant();
        $codes = $this->registry->resolve($ctx);

        return array_map(static fn ($c) => $c->toArray(), $codes);
    }

    /**
     * Appliance-wide bridged-call DTMF (not overridable in P1).
     *
     * @return list<array{id: string, module: string, label: string, pattern: string, help: string}>
     */
    public function inCallCatalog(): array
    {
        $this->auth('featurecodes.read');

        return [
            [
                'id' => 'call.attended_xfer',
                'module' => 'featurecodes',
                'label' => 'Attended transfer',
                'pattern' => '*2',
                'help' => 'While you are already on a live bridged call, press *2 to start an attended (consult) transfer. Your caller is held while you dial the destination and speak with them first. Press *4 to complete the transfer and drop out, or *0 to cancel and return to the original caller. These digits only work during a call — they are not idle star codes and cannot be remapped per tenant.',
            ],
            [
                'id' => 'call.blind_xfer',
                'module' => 'featurecodes',
                'label' => 'Blind transfer',
                'pattern' => '##',
                'help' => 'While you are already on a live bridged call, press ## then dial the destination. The other party is sent there immediately without a consult leg — you do not speak to the destination first. These digits only work during a call — they are not idle star codes and cannot be remapped per tenant.',
            ],
            [
                'id' => 'call.record',
                'module' => 'featurecodes',
                'label' => 'Start / stop recording',
                'pattern' => '*1',
                'help' => 'While you are already on a live bridged call, press *1 to start or stop recording. Works when the extension, inbound route, outbound route, queue, or ring group is set to On demand (or Always, to stop). These digits only work during a call and cannot be remapped per tenant.',
            ],
            [
                'id' => 'call.record_pause',
                'module' => 'featurecodes',
                'label' => 'Pause / resume recording',
                'pattern' => '*3',
                'help' => 'While a call is being recorded, press *3 to pause the recording (for example while card numbers are spoken) and *3 again to resume. These digits only work during a live call and cannot be remapped per tenant.',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(string $featureId, array $payload): array
    {
        $this->auth('featurecodes.write');
        $ctx = $this->current->requireTenant();
        $current = $this->requireCode($ctx, $featureId);

        $pattern = $current['pattern'];
        if (array_key_exists('pattern', $payload)) {
            $raw = $payload['pattern'];
            if ($raw === null || $raw === '') {
                $pattern = $current['default_pattern'];
            } else {
                $pattern = trim((string) $raw);
                FeatureCodePattern::assertValid($pattern);
            }
        }

        $enabled = $current['enabled'];
        if (array_key_exists('enabled', $payload)) {
            $enabled = (bool) $payload['enabled'];
        }

        $patternOverride = $pattern !== $current['default_pattern'] ? $pattern : null;
        $enabledOverride = $enabled !== $current['enabled_by_default'] ? $enabled : null;

        // Hypothetical effective set for collision check before write.
        $hypothetical = [];
        foreach ($this->registry->resolve($ctx) as $code) {
            if ($code->id === $featureId) {
                $hypothetical[] = new EffectiveFeatureCode(
                    $code->id,
                    $code->moduleId,
                    $code->label,
                    $code->defaultPattern,
                    $pattern,
                    $enabled,
                    $code->enabledByDefault,
                    $patternOverride !== null,
                    $enabledOverride !== null,
                    $code->prefix,
                    $code->help,
                );
                continue;
            }
            $hypothetical[] = $code;
        }
        $this->registry->assertNoCollisions($hypothetical);

        if ($patternOverride === null && $enabledOverride === null) {
            $this->deleteOverride($ctx, $featureId);
        } else {
            $this->upsertOverride($ctx, $featureId, $patternOverride, $enabledOverride);
        }
        $this->apply->markPending();

        return $this->requireCode($ctx, $featureId);
    }

    /** @return array<string, mixed> */
    public function reset(string $featureId): array
    {
        $this->auth('featurecodes.write');
        $ctx = $this->current->requireTenant();
        $this->requireCode($ctx, $featureId);
        $this->deleteOverride($ctx, $featureId);
        $this->apply->markPending();

        return $this->requireCode($ctx, $featureId);
    }

    /** @return array<string, mixed> */
    private function requireCode(TenantContext $ctx, string $featureId): array
    {
        foreach ($this->registry->resolve($ctx) as $code) {
            if ($code->id === $featureId) {
                return $code->toArray();
            }
        }
        throw new NotFoundException('feature_code');
    }

    private function upsertOverride(TenantContext $ctx, string $featureId, ?string $pattern, ?bool $enabled): void
    {
        $this->tx->run(function () use ($ctx, $featureId, $pattern, $enabled): void {
            $records = $this->factory->tenant('featurecodes_overrides', $ctx);
            $existing = $records->where(['feature_id' => $featureId]);
            $fields = [
                'feature_id' => $featureId,
                'pattern' => $pattern,
                'enabled' => $enabled,
            ];
            if ($existing === []) {
                $records->insert($fields);
            } else {
                $records->update((string) $existing[0]['id'], $fields);
            }
        });
    }

    private function deleteOverride(TenantContext $ctx, string $featureId): void
    {
        $this->tx->run(function () use ($ctx, $featureId): void {
            $records = $this->factory->tenant('featurecodes_overrides', $ctx);
            foreach ($records->where(['feature_id' => $featureId]) as $row) {
                $records->delete((string) $row['id']);
            }
        });
    }

    private function auth(string $permission): void
    {
        $this->authorizer->authorize($this->session->requireIdentity(), $permission);
    }
}
