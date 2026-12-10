<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

use CaptainPbx\CaptainCore\Database\Audit\AuditEvent;
use CaptainPbx\CaptainCore\Database\Audit\AuditHook;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\TableKind;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\ConflictException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Jobs\JobQueue;
use CaptainPbx\CaptainCore\Jobs\JobRepository;
use CaptainPbx\CaptainCore\Jobs\JobTypeCatalog;
use CaptainPbx\CaptainCore\Ops\SystemAgent;
use CaptainPbx\CaptainCore\Security\SecretBox;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;
use CaptainPbx\Modules\CaptainImport\Ingest\ImportPaths;
use CaptainPbx\Modules\CaptainImport\Ingest\SshPullPlan;
use CaptainPbx\Modules\CaptainImport\Map\HistoryDisk;
use Throwable;

/**
 * SSH credentials stay in SecretBox. File copies go through the system agent.
 */
final class ImportSshService
{
    use ClaimsStep;

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly SecretBox $secrets,
        private readonly SystemAgent $agent,
        private readonly ImportPaths $paths,
        private readonly AuditHook $audit,
        private readonly JobTypeCatalog $types,
        private readonly JobRepository $jobRepo,
        private readonly JobQueue $queue,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function save(string $jobId, array $payload): array
    {
        $ctx = $this->current->requireTenant();
        $row = $this->job($ctx, $jobId);
        $host = trim((string) ($payload['host'] ?? ''));
        $port = (int) ($payload['port'] ?? 22);
        $user = trim((string) ($payload['user'] ?? ''));
        $this->assertEndpoint($host, $port, $user);
        $auth = (string) ($payload['auth'] ?? '');
        if (!in_array($auth, ['password', 'key'], true)) {
            throw new ValidationException(['auth' => ['invalid']]);
        }
        $secret = $auth === 'password' ? (string) ($payload['password'] ?? '') : (string) ($payload['key'] ?? '');
        $previous = $this->decrypt($row);
        if (trim($secret) === '' && $previous !== null && (string) ($previous['auth'] ?? '') === $auth && (string) ($previous['host'] ?? '') === $host) {
            $secret = (string) ($previous['secret'] ?? '');
        }
        $this->assertSecret($auth, $secret);
        $sameHost = $previous !== null && (string) ($previous['host'] ?? '') === $host && (int) ($previous['port'] ?? 0) === $port;
        $blob = [
            'host' => $host,
            'port' => $port,
            'user' => $user,
            'auth' => $auth,
            'secret' => $secret,
            'host_key' => $sameHost ? (string) ($previous['host_key'] ?? '') : '',
            'fingerprint' => $sameHost ? (string) ($previous['fingerprint'] ?? '') : '',
            'confirmed' => $sameHost && !empty($previous['confirmed']),
        ];
        $settings = $this->settings($row);
        $settings['ssh'] = $this->publicSsh($blob, (string) ($settings['ssh']['pulled_at'] ?? ''));
        $this->factory->tenant('captainimport_jobs', $ctx)->update($jobId, [
            'source_kind' => 'ssh',
            'source_label' => $host,
            'ssh_enc' => $this->secrets->encrypt((string) json_encode($blob, JSON_THROW_ON_ERROR)),
            'settings_json' => json_encode($settings, JSON_THROW_ON_ERROR),
            'current_step' => 'source',
        ]);
        $this->audit->record(new AuditEvent(
            'captainimport.ssh.save',
            'captainimport_jobs',
            TableKind::TENANT,
            $jobId,
            $ctx->tenantId(),
            null,
            ['host' => $host, 'port' => $port, 'user' => $user, 'auth' => $auth],
        ));

        return $settings['ssh'];
    }

    /** @return array<string, mixed> */
    public function test(string $jobId): array
    {
        $ctx = $this->current->requireTenant();
        $cred = $this->requireCreds($this->job($ctx, $jobId));
        $result = $this->agent->call('import.ssh.test', [
            'job_id' => $jobId,
            'host' => (string) $cred['host'],
            'port' => (string) $cred['port'],
            'user' => (string) $cred['user'],
        ]);
        if (!$result->ok) {
            throw new ValidationException(['agent' => [$this->agentCode($result->error)]]);
        }
        $fingerprint = trim((string) ($result->data['fingerprint'] ?? ''));
        $hostKey = trim((string) ($result->data['host_key'] ?? ''));
        if ($fingerprint === '' || $hostKey === '') {
            throw new ValidationException(['agent' => ['no_host_key']]);
        }
        $changed = !empty($cred['confirmed']) && (string) $cred['fingerprint'] !== '' && !hash_equals((string) $cred['fingerprint'], $fingerprint);
        $this->storeKey($ctx, $jobId, $cred, $fingerprint, $hostKey, $changed ? false : !empty($cred['confirmed']) && hash_equals((string) $cred['fingerprint'], $fingerprint));
        if ($changed) {
            return ['confirmed' => false, 'host_key_changed' => true, 'fingerprint' => $fingerprint];
        }
        if (empty($cred['confirmed']) || !hash_equals((string) $cred['fingerprint'], $fingerprint)) {
            return ['confirmed' => false, 'needs_confirm' => true, 'fingerprint' => $fingerprint];
        }

        return ['confirmed' => true, 'fingerprint' => $fingerprint];
    }

    /** @return array<string, mixed> */
    public function confirm(string $jobId, string $fingerprint): array
    {
        $fingerprint = trim($fingerprint);
        $ctx = $this->current->requireTenant();
        $row = $this->job($ctx, $jobId);
        $cred = $this->requireCreds($row);
        $settings = $this->settings($row);
        $offered = trim((string) ($settings['ssh']['offered_fingerprint'] ?? ''));
        $offeredKey = trim((string) ($settings['ssh']['offered_host_key'] ?? ''));
        if ($fingerprint === '' || $offered === '' || !hash_equals($offered, $fingerprint) || $offeredKey === '') {
            throw new ValidationException(['fingerprint' => ['mismatch']]);
        }
        $cred['fingerprint'] = $fingerprint;
        $cred['host_key'] = $offeredKey;
        $login = $this->agent->call('import.ssh.login', $this->agentArgs($cred, ['job_id' => $jobId]));
        if (!$login->ok) {
            throw new ValidationException(['agent' => [$this->agentCode($login->error)]]);
        }
        $cred['confirmed'] = true;
        $this->writeBlob($ctx, $jobId, $cred, (string) ($settings['ssh']['pulled_at'] ?? ''));

        return $this->publicSsh($cred, (string) ($settings['ssh']['pulled_at'] ?? ''));
    }

    /** @return array<string, mixed> */
    public function pull(string $jobId): array
    {
        return $this->enqueue($jobId, 'full');
    }

    /** @return array<string, mixed> */
    public function delta(string $jobId): array
    {
        return $this->enqueue($jobId, 'delta');
    }

    public function run(string $scopeKey): string
    {
        $parts = explode(':', $scopeKey, 2);
        if (count($parts) !== 2) {
            throw new \RuntimeException('bad_scope');
        }
        $ctx = TenantContext::forTenant($parts[0]);
        $jobId = $parts[1];
        if (!$this->claimStep($ctx, $jobId, 'source')) {
            return 'noop';
        }
        try {
            return $this->copy($ctx, $jobId);
        } catch (Throwable $e) {
            $this->mark($ctx, $jobId, ['phase' => 'failed']);
            $this->touchStep($ctx, $jobId, 'failed', null, null);

            throw $e;
        }
    }

    /** @return array<string, mixed> */
    private function enqueue(string $jobId, string $mode): array
    {
        $ctx = $this->current->requireTenant();
        $row = $this->job($ctx, $jobId);
        $cred = $this->requireCreds($row);
        if (empty($cred['confirmed']) || trim((string) ($cred['host_key'] ?? '')) === '') {
            throw new ValidationException(['host_key' => ['confirm']]);
        }
        $settings = $this->settings($row);
        $marker = (string) ($settings['ssh']['pulled_at'] ?? '');
        $plan = SshPullPlan::request($mode, $marker);
        SshPullPlan::assertAllowlisted($plan['paths'], $mode);
        $dest = $this->paths->jobDir($jobId) . '/pull';
        if (!is_dir($dest) && !@mkdir($dest, 0700, true) && !is_dir($dest)) {
            throw new ValidationException(['dest' => ['unwritable']]);
        }
        $free = @disk_free_space($dest);
        if (HistoryDisk::belowMargin($free === false ? false : (float) $free)) {
            throw new ValidationException(['disk' => ['low']]);
        }
        $type = $this->types->get('captainimport.ssh_pull');
        if ($type === null) {
            throw new \RuntimeException('ssh_pull_job_missing');
        }
        $scope = $ctx->tenantId() . ':' . $jobId;
        $schedule = $this->jobRepo->ensureSchedule($type, $scope);
        if ($this->pullBusy((string) $schedule['id'])) {
            throw new ConflictException('A pull is already running for this import');
        }
        $total = count($plan['paths']) + count($plan['databases']);
        $this->mark($ctx, $jobId, [
            'phase' => 'queued',
            'pull_mode' => $mode,
            'files' => 0,
            'warnings' => '',
            'progress_done' => 0,
            'progress_total' => $total,
        ]);
        $this->touchStep($ctx, $jobId, 'queued', 0, $total);
        $run = $this->jobRepo->createRun($schedule);
        $this->queue->push([
            'run_id' => (string) $run['id'],
            'schedule_id' => (string) $schedule['id'],
            'type_id' => $type->id,
            'scope_key' => $scope,
            'timeout_seconds' => $type->timeoutSeconds,
        ]);

        return [
            'queued' => true,
            'run_id' => (string) $run['id'],
            'mode' => $mode,
            'progress_total' => $total,
        ];
    }

    private function copy(TenantContext $ctx, string $jobId): string
    {
        $row = $this->job($ctx, $jobId);
        $cred = $this->requireCreds($row);
        if (empty($cred['confirmed']) || trim((string) ($cred['host_key'] ?? '')) === '') {
            throw new ValidationException(['host_key' => ['confirm']]);
        }
        $settings = $this->settings($row);
        $mode = (string) ($settings['ssh']['pull_mode'] ?? '');
        $marker = (string) ($settings['ssh']['pulled_at'] ?? '');
        $plan = SshPullPlan::request($mode, $marker);
        SshPullPlan::assertAllowlisted($plan['paths'], $mode);
        $dest = $this->paths->jobDir($jobId) . '/pull';
        if (!is_dir($dest) && !@mkdir($dest, 0700, true) && !is_dir($dest)) {
            throw new ValidationException(['dest' => ['unwritable']]);
        }
        $total = count($plan['paths']) + count($plan['databases']);
        $done = 0;
        $files = 0;
        $warnings = [];
        $this->mark($ctx, $jobId, ['phase' => 'running', 'progress_total' => $total]);
        foreach ($plan['paths'] as $path) {
            $result = $this->agent->call('import.ssh.pull_files', $this->agentArgs($cred, [
                'job_id' => $jobId,
                'dest' => $dest,
                'mode' => $plan['mode'],
                'paths' => $path,
                'newer_than' => $plan['newer_than'],
            ]));
            if (!$result->ok) {
                throw new ValidationException(['agent' => [$this->agentCode($result->error)]]);
            }
            $files += (int) ($result->data['files'] ?? 0);
            $warning = trim((string) ($result->data['warning'] ?? ''));
            if ($warning !== '') {
                $warnings[] = $warning;
            }
            $done++;
            $this->mark($ctx, $jobId, [
                'phase' => 'running',
                'files' => $files,
                'warnings' => implode(',', $warnings),
                'progress_done' => $done,
                'progress_total' => $total,
            ]);
            $this->touchStep($ctx, $jobId, 'running', $done, $total);
        }
        foreach ($plan['databases'] as $database) {
            $dumpPath = $dest . '/' . ($database === 'asteriskcdrdb' ? 'cdr.sql' : 'asterisk.sql');
            $dump = $this->agent->call('import.ssh.pull_db', $this->agentArgs($cred, [
                'job_id' => $jobId,
                'dest' => $dumpPath,
                'database' => $database,
                'newer_than' => $plan['newer_than'],
            ]));
            if (!$dump->ok) {
                throw new ValidationException(['agent' => [$this->agentCode($dump->error)]]);
            }
            if ($database === 'asterisk') {
                $this->sealAsteriskDump($dumpPath);
            }
            $done++;
            $this->mark($ctx, $jobId, [
                'phase' => 'running',
                'files' => $files,
                'warnings' => implode(',', $warnings),
                'progress_done' => $done,
                'progress_total' => $total,
            ]);
            $this->touchStep($ctx, $jobId, 'running', $done, $total);
        }
        $pulledAt = gmdate('Y-m-d H:i:s');
        $warningText = implode(',', $warnings);
        $this->writeBlob($ctx, $jobId, $cred, $pulledAt, [
            'phase' => 'done',
            'pull_mode' => $mode,
            'files' => $files,
            'warnings' => $warningText,
            'progress_done' => $total,
            'progress_total' => $total,
        ]);
        $this->touchStep($ctx, $jobId, 'done', $total, $total);

        return $warningText === '' ? 'pulled ' . $files : 'pulled ' . $files . ' warning ' . $warningText;
    }

    /**
     * @param array<string, mixed> $cred
     * @param array<string, string> $extra
     * @return array<string, string>
     */
    private function agentArgs(array $cred, array $extra): array
    {
        return $extra + [
            'host' => (string) $cred['host'],
            'port' => (string) $cred['port'],
            'user' => (string) $cred['user'],
            'auth' => (string) $cred['auth'],
            'secret' => (string) $cred['secret'],
            'host_key' => (string) ($cred['host_key'] ?? ''),
        ];
    }

    private function agentCode(?string $error): string
    {
        $error = strtolower((string) $error);
        foreach (['path_denied', 'host_key_changed', 'auth_missing', 'ssh_missing', 'disk_low', 'owner_missing'] as $code) {
            if (str_contains($error, $code)) {
                return $code;
            }
        }
        if (str_contains($error, 'not available') || str_contains($error, 'disabled') || str_contains($error, 'cannot connect')) {
            return 'unavailable';
        }

        return 'failed';
    }

    /**
     * @param array<string, mixed> $cred
     */
    private function storeKey(TenantContext $ctx, string $jobId, array $cred, string $fingerprint, string $hostKey, bool $confirmed): void
    {
        $row = $this->job($ctx, $jobId);
        $settings = $this->settings($row);
        $cred['confirmed'] = $confirmed;
        if ($confirmed) {
            $cred['fingerprint'] = $fingerprint;
            $cred['host_key'] = $hostKey;
        }
        $settings['ssh'] = $this->publicSsh($cred, (string) ($settings['ssh']['pulled_at'] ?? ''));
        $settings['ssh']['offered_fingerprint'] = $fingerprint;
        $settings['ssh']['offered_host_key'] = $hostKey;
        $this->factory->tenant('captainimport_jobs', $ctx)->update($jobId, [
            'ssh_enc' => $this->secrets->encrypt((string) json_encode($cred, JSON_THROW_ON_ERROR)),
            'settings_json' => json_encode($settings, JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * @param array<string, mixed> $cred
     * @param array<string, mixed> $extra
     */
    private function writeBlob(TenantContext $ctx, string $jobId, array $cred, string $pulledAt, array $extra = []): void
    {
        $row = $this->job($ctx, $jobId);
        $settings = $this->settings($row);
        $settings['ssh'] = $this->publicSsh($cred, $pulledAt) + $extra;
        $this->factory->tenant('captainimport_jobs', $ctx)->update($jobId, [
            'ssh_enc' => $this->secrets->encrypt((string) json_encode($cred, JSON_THROW_ON_ERROR)),
            'settings_json' => json_encode($settings, JSON_THROW_ON_ERROR),
            'source_kind' => 'ssh',
            'source_label' => (string) $cred['host'],
        ]);
    }

    /**
     * @param array<string, mixed> $patch
     */
    private function mark(TenantContext $ctx, string $jobId, array $patch): void
    {
        try {
            $row = $this->job($ctx, $jobId);
        } catch (NotFoundException) {
            return;
        }
        $settings = $this->settings($row);
        $ssh = is_array($settings['ssh'] ?? null) ? $settings['ssh'] : [];
        unset($ssh['secret'], $ssh['password'], $ssh['key'], $ssh['offered_host_key']);
        $settings['ssh'] = array_merge($ssh, $patch);
        $this->factory->tenant('captainimport_jobs', $ctx)->update($jobId, [
            'settings_json' => json_encode($settings, JSON_THROW_ON_ERROR),
        ]);
    }

    private function touchStep(TenantContext $ctx, string $jobId, string $status, ?int $done, ?int $total): void
    {
        $steps = $this->factory->tenant('captainimport_steps', $ctx);
        foreach ($steps->where(['job_id' => $jobId, 'step_key' => 'source']) as $step) {
            $fields = ['status' => $status];
            if ($done !== null) {
                $fields['progress_done'] = $done;
            }
            if ($total !== null) {
                $fields['progress_total'] = $total;
            }
            if ($status === 'running' && $done === 0) {
                $fields['started_at'] = gmdate('Y-m-d H:i:s');
                $fields['error'] = null;
            }
            if ($status === 'done' || $status === 'failed') {
                $fields['finished_at'] = gmdate('Y-m-d H:i:s');
            }
            $steps->update((string) $step['id'], $fields);
        }
    }

    private function pullBusy(string $scheduleId): bool
    {
        if ($this->jobRepo->runningCount($scheduleId) > 0) {
            return true;
        }
        foreach ($this->jobRepo->runs()->where(['schedule_id' => $scheduleId, 'status' => 'queued']) as $unused) {
            return true;
        }

        return false;
    }

    private function sealAsteriskDump(string $path): void
    {
        if (!is_file($path)) {
            return;
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            @unlink($path);
            throw new ValidationException(['dump' => ['unreadable']]);
        }
        $sealed = $this->secrets->encrypt($raw);
        $encPath = $path . '.enc';
        if (file_put_contents($encPath, $sealed) === false) {
            unset($raw, $sealed);
            @unlink($path);
            throw new ValidationException(['dump' => ['unreadable']]);
        }
        @chmod($encPath, 0640);
        unset($raw, $sealed);
        if (!@unlink($path)) {
            @unlink($encPath);
            throw new ValidationException(['dump' => ['unreadable']]);
        }
    }

    /** @return array<string, mixed> */
    private function job(TenantContext $ctx, string $jobId): array
    {
        $row = $this->factory->tenant('captainimport_jobs', $ctx)->find($jobId);
        if ($row === null) {
            throw new NotFoundException('Import job not found');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function requireCreds(array $row): array
    {
        $cred = $this->decrypt($row);
        if ($cred === null || trim((string) ($cred['secret'] ?? '')) === '') {
            throw new ValidationException(['ssh' => ['missing']]);
        }

        return $cred;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function decrypt(array $row): ?array
    {
        $enc = trim((string) ($row['ssh_enc'] ?? ''));
        if ($enc === '') {
            return null;
        }
        $decoded = json_decode($this->secrets->decrypt($enc), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function settings(array $row): array
    {
        $decoded = json_decode((string) ($row['settings_json'] ?? ''), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $cred
     * @return array<string, mixed>
     */
    private function publicSsh(array $cred, string $pulledAt): array
    {
        return [
            'host' => (string) ($cred['host'] ?? ''),
            'port' => (int) ($cred['port'] ?? 22),
            'user' => (string) ($cred['user'] ?? ''),
            'auth' => (string) ($cred['auth'] ?? ''),
            'confirmed' => !empty($cred['confirmed']),
            'fingerprint' => (string) ($cred['fingerprint'] ?? ''),
            'pulled_at' => $pulledAt,
        ];
    }

    private function assertEndpoint(string $host, int $port, string $user): void
    {
        $errors = [];
        $name = preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(?:\.(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?))*$/', $host) === 1;
        $ip = preg_match('/^(?:\d{1,3}\.){3}\d{1,3}$/', $host) === 1;
        if (!$name && !$ip) {
            $errors['host'][] = 'invalid';
        }
        if ($port < 1 || $port > 65535) {
            $errors['port'][] = 'invalid';
        }
        if (preg_match('/^[A-Za-z0-9._-]{1,32}$/', $user) !== 1) {
            $errors['user'][] = 'invalid';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
    }

    private function assertSecret(string $auth, string $secret): void
    {
        if (trim($secret) === '' || str_contains($secret, "\0") || strlen($secret) > 16384) {
            throw new ValidationException([$auth => ['invalid']]);
        }
        if ($auth === 'key' && !str_contains($secret, 'PRIVATE KEY')) {
            throw new ValidationException(['key' => ['invalid']]);
        }
    }
}
