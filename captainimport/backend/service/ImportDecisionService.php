<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Importing\ImportMode;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class ImportDecisionService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly AuthSession $session,
    ) {
    }

    /**
     * @param array<string, mixed> $patch
     * @return array<string, mixed>
     */
    public function save(string $jobId, string $sourceKey, array $patch): array
    {
        $ctx = $this->current->requireTenant();
        if ($this->factory->tenant('captainimport_jobs', $ctx)->find($jobId) === null) {
            throw new NotFoundException('Import job not found');
        }
        $sourceKey = trim($sourceKey);
        if ($sourceKey === '') {
            throw new ValidationException(['source_key' => ['required']]);
        }
        $current = $this->get($jobId, $sourceKey);
        $next = array_merge($current, $this->clean($patch));
        $table = $this->factory->tenant('captainimport_decisions', $ctx);
        $found = null;
        foreach ($table->where(['job_id' => $jobId, 'source_key' => $sourceKey]) as $row) {
            $found = $row;
            break;
        }
        $identity = $this->session->requireIdentity();
        if ($found === null) {
            $table->insert([
                'job_id' => $jobId,
                'source_key' => $sourceKey,
                'decision_json' => json_encode($next, JSON_THROW_ON_ERROR),
                'updated_by' => $identity->id,
            ]);
        } else {
            $table->update((string) $found['id'], [
                'decision_json' => json_encode($next, JSON_THROW_ON_ERROR),
                'updated_by' => $identity->id,
            ]);
        }

        return $next;
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $jobId, string $sourceKey): array
    {
        $ctx = $this->current->requireTenant();
        foreach ($this->factory->tenant('captainimport_decisions', $ctx)->where(['job_id' => $jobId, 'source_key' => $sourceKey]) as $row) {
            $decoded = json_decode((string) ($row['decision_json'] ?? ''), true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function all(string $jobId): array
    {
        $ctx = $this->current->requireTenant();
        $out = [];
        foreach ($this->factory->tenant('captainimport_decisions', $ctx)->where(['job_id' => $jobId]) as $row) {
            $decoded = json_decode((string) ($row['decision_json'] ?? ''), true);
            $out[(string) $row['source_key']] = is_array($decoded) ? $decoded : [];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $decision
     */
    public function included(array $item, array $decision): bool
    {
        if ((string) ($item['kind'] ?? '') === 'team') {
            return true;
        }
        if (array_key_exists('include', $decision)) {
            return (bool) $decision['include'];
        }

        return !in_array((string) ($item['status'] ?? ''), ['skip', 'blocked'], true);
    }

    /**
     * @param array<string, mixed> $decision
     */
    public function mode(array $decision): ImportMode
    {
        $raw = (string) ($decision['mode'] ?? 'create_only');

        return ImportMode::tryFrom($raw) ?? ImportMode::CreateOnly;
    }

    /**
     * @param array<string, mixed> $patch
     * @return array<string, mixed>
     */
    private function clean(array $patch): array
    {
        $out = [];
        if (array_key_exists('name', $patch)) {
            $name = trim((string) $patch['name']);
            if (mb_strlen($name) > 128) {
                $name = mb_substr($name, 0, 128);
            }
            $out['name'] = $name;
        }
        if (array_key_exists('include', $patch)) {
            $out['include'] = (bool) $patch['include'];
        }
        if (isset($patch['mode']) && ImportMode::tryFrom((string) $patch['mode']) !== null) {
            $out['mode'] = (string) $patch['mode'];
        }
        if (array_key_exists('number', $patch)) {
            $out['number'] = preg_replace('/\D+/', '', (string) $patch['number']) ?? '';
        }
        if (array_key_exists('person_ref', $patch)) {
            $out['person_ref'] = trim((string) $patch['person_ref']);
        }
        if (array_key_exists('drop_email', $patch)) {
            $out['drop_email'] = (bool) $patch['drop_email'];
        }
        if (array_key_exists('email', $patch)) {
            $out['email'] = strtolower(trim((string) $patch['email']));
        }
        if (array_key_exists('username', $patch)) {
            $out['username'] = strtolower(trim((string) $patch['username']));
        }
        if (array_key_exists('link_login', $patch)) {
            $out['link_login'] = strtolower(trim((string) $patch['link_login']));
        }
        if (array_key_exists('owner_ref', $patch)) {
            $out['owner_ref'] = trim((string) $patch['owner_ref']);
        }
        if (array_key_exists('destination_type', $patch)) {
            $out['destination_type'] = trim((string) $patch['destination_type']);
        }
        if (array_key_exists('destination_id', $patch)) {
            $out['destination_id'] = trim((string) $patch['destination_id']);
        }

        return $out;
    }
}
