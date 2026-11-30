<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Audit\Repository;

use CaptainPbx\CaptainCore\Database\Audit\AuditEvent;
use CaptainPbx\CaptainCore\Database\Audit\AuditHook;
use CaptainPbx\CaptainCore\Database\Clock;
use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Ulid;
use CaptainPbx\CaptainCore\Http\RequestIdSubscriber;
use CaptainPbx\CaptainCore\Security\AuthSession;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class DatabaseAuditHook implements AuditHook
{
    private const AUTH_ACTIONS = ['login.success', 'login.failure', 'logout'];

    /**
     * Volume / seed / self tables - not operator CRUD from the UI or API.
     *
     * @var list<string>
     */
    public const SKIP_TABLES = [
        'audit_events',
        'auth_login_events',
        'auth_account_preferences',
        'framework_schema_migrations',
        'captaincore_job_schedules',
        'captaincore_job_runs',
        'pulse_notes',
        'cdr_records',
        'cdr_events',
        'cdr_report_daily',
        'cel_ingest_checkpoint',
        'users_roles',
        'users_role_permissions',
        'users_user_identities',
        'endpointwatch_endpoint_samples',
        'endpointwatch_endpoint_events',
        'endpointwatch_reg_history',
        'endpointwatch_trunk_samples',
        'endpointwatch_trunk_hourly',
        'endpointwatch_trunk_reg_history',
        'endpointwatch_alert_state',
        'endpointwatch_alerts_active',
        'ivr_path_events',
        'vm_messages',
        'recordings_items',
        'queue_call_facts',
        'queue_attempt_facts',
        'parking_lot_spaces',
        'cdr_link_aliases',
        'outreach_attempts',
        'outreach_speech_cache',
        'captainremind_touches',
    ];

    private const NOISE_FIELDS = [
        'updated_at',
        'created_at',
        'deleted_at',
        'registered',
        'registered_at',
        'apply_state',
        'failed_login_count',
        'locked_until',
        'last_login_at',
        'password_changed_at',
    ];

    private ?bool $hasRequestJson = null;

    private ?bool $hasActorUsername = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly Clock $clock,
        private readonly RequestStack $requestStack,
        private readonly AuthSession $session,
        /** @var iterable<\CaptainPbx\CaptainCore\Database\Audit\AuditSkipTables> */
        #[\Symfony\Component\DependencyInjection\Attribute\AutowireIterator('captain.audit_skip_tables')]
        private readonly iterable $skipSources = [],
    ) {
    }

    /** @var array<string, true>|null */
    private ?array $moduleSkips = null;

    private function skippedByModule(string $table): bool
    {
        if ($this->moduleSkips === null) {
            $this->moduleSkips = [];
            foreach ($this->skipSources as $source) {
                foreach ($source->auditSkipTables() as $t) {
                    $this->moduleSkips[$t] = true;
                }
            }
        }

        return isset($this->moduleSkips[$table]);
    }

    public function record(AuditEvent $event): void
    {
        if (in_array($event->action, self::AUTH_ACTIONS, true)) {
            $this->insert($event);

            return;
        }
        if (in_array($event->table, self::SKIP_TABLES, true) || $this->skippedByModule($event->table)) {
            return;
        }
        if ($this->isNoiseUpdate($event)) {
            return;
        }
        $this->insert($event);
    }

    private function insert(AuditEvent $event): void
    {
        $request = $this->requestStack->getCurrentRequest();
        [$actorId, $actorUsername] = $this->actor($event);
        $context = $this->requestContext($request);
        $now = $this->clock->now()->format('Y-m-d H:i:s.u');
        $table = $this->connection->quoteIdentifier('audit_events');
        $columns = [
            'id',
            'subject_tenant_id',
            'actor_user_id',
            'action',
            'entity_type',
            'entity_id',
            'before_json',
            'after_json',
            'ip_address',
            'user_agent',
            'request_id',
        ];
        $values = [
            Ulid::generate(),
            $event->tenantId,
            $actorId,
            $event->action,
            $event->table,
            $event->entityId,
            $event->before === null ? null : json_encode($event->before),
            $event->after === null ? null : json_encode($event->after),
            $context['ip'] ?? null,
            $context['user_agent'] ?? null,
            $context['request_id'] ?? null,
        ];
        if ($this->hasRequestJsonColumn()) {
            $columns[] = 'request_json';
            $values[] = $context === [] ? null : json_encode($context);
        }
        if ($this->hasActorUsernameColumn()) {
            $columns[] = 'actor_username';
            $values[] = $actorUsername;
        }
        $columns[] = 'created_at';
        $columns[] = 'updated_at';
        $values[] = $now;
        $values[] = $now;
        $quoted = implode(', ', array_map($this->connection->quoteIdentifier(...), $columns));
        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $this->connection->execute(
            'INSERT INTO ' . $table . ' (' . $quoted . ') VALUES (' . $placeholders . ')',
            $values,
        );
    }

    /**
     * @return array{0: ?string, 1: ?string} actor user id (ULID) and login / token name
     */
    private function actor(AuditEvent $event): array
    {
        $identity = null;
        try {
            $identity = $this->session->identity();
        } catch (\Throwable) {
            $identity = null;
        }
        $id = $identity !== null && Ulid::isValid($identity->id) ? $identity->id : null;
        $username = $identity !== null ? trim($identity->username) : '';
        if ($username === '') {
            $after = $event->after ?? [];
            $before = $event->before ?? [];
            $username = trim((string) (
                $after['login']
                ?? $after['username']
                ?? $after['by']
                ?? $after['number']
                ?? $after['member_name']
                ?? $before['number']
                ?? $before['member_name']
                ?? ''
            ));
        }
        if ($username === '') {
            $username = null;
        }

        return [$id, $username];
    }

    private function hasRequestJsonColumn(): bool
    {
        return $this->hasRequestJson ??= $this->columnExists('audit_events', 'request_json');
    }

    private function hasActorUsernameColumn(): bool
    {
        return $this->hasActorUsername ??= $this->columnExists('audit_events', 'actor_username');
    }

    private function columnExists(string $table, string $column): bool
    {
        if ($this->connection->driver() === 'mysql') {
            $row = $this->connection->selectOne(
                'SELECT COLUMN_NAME AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$table, $column],
            );

            return $row !== null;
        }
        foreach ($this->connection->select(
            'PRAGMA table_info(' . $this->connection->quoteIdentifier($table) . ')',
        ) as $row) {
            if ((string) ($row['name'] ?? '') === $column) {
                return true;
            }
        }

        return false;
    }

    /**
     * Safe request snapshot - no cookies, tokens, or body.
     *
     * @return array<string, string>
     */
    private function requestContext(?Request $request): array
    {
        if ($request === null) {
            return [];
        }
        $requestId = $request->attributes->get(RequestIdSubscriber::ATTRIBUTE);
        $out = [
            'ip' => $request->getClientIp(),
            'forwarded_for' => $request->headers->get('X-Forwarded-For'),
            'method' => $request->getMethod(),
            'path' => $request->getPathInfo(),
            'host' => $request->getHttpHost(),
            'scheme' => $request->getScheme(),
            'origin' => $request->headers->get('Origin'),
            'referer' => $request->headers->get('Referer'),
            'user_agent' => $request->headers->get('User-Agent'),
            'accept_language' => $request->headers->get('Accept-Language'),
            'request_id' => is_string($requestId) ? $requestId : null,
        ];
        $clean = [];
        foreach ($out as $key => $value) {
            if (is_string($value) && trim($value) !== '') {
                $clean[$key] = trim($value);
            }
        }

        return $clean;
    }

    private function isNoiseUpdate(AuditEvent $event): bool
    {
        if ($event->action !== 'update' || $event->before === null || $event->after === null) {
            return false;
        }
        foreach ($event->after as $key => $value) {
            if (in_array((string) $key, self::NOISE_FIELDS, true) || $key === 'id' || $key === 'tenant_id') {
                continue;
            }
            if (($event->before[$key] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }
}
