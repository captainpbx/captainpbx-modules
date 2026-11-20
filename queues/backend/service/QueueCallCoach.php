<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Service;

use CaptainPbx\CaptainCore\Asterisk\AmiClient;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Telephony\DeviceDirectory;
use CaptainPbx\Modules\Queues\Port\CallCoach;

final class QueueCallCoach implements CallCoach
{
    public function __construct(
        private readonly AmiClient $ami,
        private readonly DeviceDirectory $devices,
        private readonly AppLogger $log,
    ) {
    }

    public function start(
        TenantContext $context,
        string $mode,
        string $supervisorExtensionId,
        string $agentExtensionId,
        ?string $queueId = null,
    ): array {
        $mode = CoachMode::normalize($mode);
        if ($supervisorExtensionId === '' || $agentExtensionId === '') {
            throw new ValidationException(['extension_id' => ['required']]);
        }
        if ($supervisorExtensionId === $agentExtensionId) {
            throw new ValidationException(['extension_id' => ['self']]);
        }
        $spy = $this->spyTarget($agentExtensionId);
        if ($spy === null) {
            throw new ValidationException(['extension_id' => ['not_on_call']]);
        }
        $ring = $this->ringTarget($supervisorExtensionId);
        if ($ring === null) {
            throw new ValidationException(['extension_id' => ['supervisor_phone']]);
        }
        $ok = $this->ami->originateApplication([
            'channel' => 'PJSIP/' . $ring,
            'application' => 'ChanSpy',
            'data' => 'PJSIP/' . $spy . ',' . CoachMode::chanSpyOptions($mode),
            'callerid' => $this->callerId($mode),
            'timeout' => 25000,
        ]);
        $this->log->info('queuecommand', 'coach.' . $mode, $ok ? 'Coach started' : 'Coach originate failed', [
            'tenant_id' => $context->tenantId(),
            'queue_id' => $queueId,
            'supervisor_extension_id' => $supervisorExtensionId,
            'agent_extension_id' => $agentExtensionId,
            'spy' => $spy,
            'ring' => $ring,
        ]);
        if (!$ok) {
            return ['ok' => false, 'mode' => $mode, 'message' => 'originate_failed'];
        }

        return ['ok' => true, 'mode' => $mode];
    }

    private function callerId(string $mode): string
    {
        return match ($mode) {
            CoachMode::WHISPER => 'Whisper',
            CoachMode::BARGE => 'Barge',
            default => 'Listen',
        };
    }

    private function spyTarget(string $extensionId): ?string
    {
        $states = $this->ami->endpointStates();
        foreach ($this->devices->forExtension($extensionId) as $device) {
            $endpoint = $this->endpoint($device);
            if ($endpoint === '' || empty($device['enabled'])) {
                continue;
            }
            if ($this->isInUse($states[$endpoint] ?? '')) {
                return $endpoint;
            }
        }

        return null;
    }

    private function ringTarget(string $extensionId): ?string
    {
        $devices = $this->devices->forExtension($extensionId);
        $webrtc = null;
        $registered = null;
        $any = null;
        foreach ($devices as $device) {
            $endpoint = $this->endpoint($device);
            if ($endpoint === '' || empty($device['enabled'])) {
                continue;
            }
            $any ??= $endpoint;
            if (!empty($device['registered'])) {
                $registered ??= $endpoint;
            }
            if (($device['type'] ?? '') === 'webrtc') {
                $webrtc = $endpoint;
                if (!empty($device['registered'])) {
                    return $endpoint;
                }
            }
        }

        return $webrtc ?? $registered ?? $any;
    }

    /** @param array<string, mixed> $device */
    private function endpoint(array $device): string
    {
        $id = trim((string) ($device['endpoint'] ?? $device['endpoint_id'] ?? ''));

        return $id;
    }

    private function isInUse(string $state): bool
    {
        $state = strtolower(str_replace(['_', '-'], ' ', trim($state)));

        return in_array($state, ['in use', 'busy', 'ringing', 'on hold'], true);
    }
}
