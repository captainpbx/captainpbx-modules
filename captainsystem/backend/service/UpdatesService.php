<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainSystem\Service;

use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Ops\SystemAgent;
use CaptainPbx\CaptainCore\Ops\SystemAgentResult;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Debian package lock + operator-driven upgrades. PHP never runs apt.
 */
final class UpdatesService
{
    public function __construct(
        private readonly SystemAgent $agent,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function get(): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainsystem.read');

        return $this->snapshot();
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function apply(array $payload): array
    {
        $this->authorizer->authorize($this->session->requireIdentity(), 'captainsystem.write');
        $action = strtolower(trim((string) ($payload['action'] ?? '')));
        if (!in_array($action, ['check', 'apply'], true)) {
            throw new ValidationException(['action' => ['invalid']]);
        }
        if ($action === 'apply') {
            $scope = strtolower(trim((string) ($payload['scope'] ?? 'safe')));
            if ($scope === 'stack') {
                throw new ConflictException(
                    'The appliance stack is held. This page does not update PHP, Node, MariaDB, or Nginx.',
                );
            }
            if ($scope !== 'safe') {
                throw new ValidationException(['scope' => ['invalid']]);
            }
        }
        if ($this->environment === 'test') {
            $out = $this->fixture();
            $out['checked_at'] = $action === 'check' ? 'test' : $out['checked_at'];
            $out['apply'] = [
                'queued' => false,
                'applied' => false,
                'message' => 'Test environment does not change Debian packages.',
            ];

            return $out;
        }
        if ($action === 'check') {
            $result = $this->agent->call('apt.check');
            $out = $this->fromAgent($result, 'checked');
            $out['apply'] = [
                'queued' => false,
                'applied' => $result->ok,
                'message' => $result->ok
                    ? $result->message
                    : (string) ($result->error ?? 'apt.check failed'),
            ];

            return $out;
        }
        $result = $this->agent->call('apt.apply', ['scope' => 'safe']);
        $out = $this->fromAgent($result, $result->ok ? $result->message : 'apply failed');
        $out['apply'] = [
            'queued' => false,
            'applied' => $result->ok,
            'message' => $result->ok
                ? $result->message
                : (string) ($result->error ?? 'apt.apply failed'),
        ];

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        if ($this->environment === 'test') {
            return $this->fixture();
        }
        $result = $this->agent->call('apt.status');

        return $this->fromAgent($result, 'status');
    }

    /**
     * @return array<string, mixed>
     */
    private function fromAgent(SystemAgentResult $result, string $fallbackMessage): array
    {
        $data = $result->ok ? $result->data : [];

        return [
            'locked' => (bool) ($data['locked'] ?? true),
            'holds_applied' => (bool) ($data['holds_applied'] ?? false),
            'held' => $this->stringList($data['held'] ?? []),
            'safe' => $this->planList($data['safe'] ?? []),
            'stack' => $this->planList($data['stack'] ?? []),
            'timers_masked' => (bool) ($data['timers_masked'] ?? false),
            'allow_active' => (bool) ($data['allow_active'] ?? false),
            'checked_at' => is_string($data['checked_at'] ?? null) ? $data['checked_at'] : null,
            'frontend_note' => is_string($data['frontend_note'] ?? null)
                ? $data['frontend_note']
                : 'The admin UI is baked into the appliance image. Debian apt does not update React.',
            'agent' => $this->agentStatus($result->ok ? null : $result, $fallbackMessage),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(): array
    {
        return [
            'locked' => true,
            'holds_applied' => true,
            'held' => ['php-fpm', 'nodejs'],
            'safe' => [],
            'stack' => [],
            'timers_masked' => true,
            'allow_active' => false,
            'checked_at' => null,
            'frontend_note' => 'The admin UI is baked into the appliance image. Debian apt does not update React or the Node packages used to build it.',
            'agent' => [
                'available' => false,
                'ok' => true,
                'message' => 'Test environment does not talk to apt.',
            ],
        ];
    }

    /**
     * @return array{available: bool, ok: bool, message: string}
     */
    private function agentStatus(?SystemAgentResult $failed, string $okMessage): array
    {
        $available = $this->agent->available();
        if (!$available) {
            return [
                'available' => false,
                'ok' => false,
                'message' => 'system-agent socket is not available',
            ];
        }
        if ($failed !== null) {
            return [
                'available' => true,
                'ok' => false,
                'message' => (string) ($failed->error ?? 'apt verb failed'),
            ];
        }

        return [
            'available' => true,
            'ok' => true,
            'message' => $okMessage,
        ];
    }

    /**
     * @param mixed $value
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $row) {
            if (is_string($row) && $row !== '') {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * @param mixed $value
     * @return list<array{name: string, from: string, to: string}>
     */
    private function planList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $out[] = [
                'name' => $name,
                'from' => (string) ($row['from'] ?? ''),
                'to' => (string) ($row['to'] ?? ''),
            ];
        }

        return $out;
    }
}
