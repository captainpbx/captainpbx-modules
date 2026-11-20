<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\SystemWatch\Service;

use CaptainPbx\CaptainCore\Database\Repository\Records;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Security\AccessDeniedException;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\Authorizer;
use CaptainPbx\CaptainCore\Security\Identity;
use CaptainPbx\CaptainCore\Tenancy\CurrentTenant;

final class NoteService
{
    public const LIST_MAX = 200;
    public const BODY_MAX = 4000;
    public const PLATFORM_SCOPE = 'SYSTEM';

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CurrentTenant $current,
        private readonly Authorizer $authorizer,
        private readonly AuthSession $session,
    ) {
    }

    /**
     * @return array{notes: list<array<string, mixed>>, total: int, scoped: bool, workspace: string}
     */
    public function list(?string $query = null): array
    {
        $identity = $this->requireReader();
        $workspace = $this->workspace();
        $visible = $this->visibleRows($identity);
        if (is_string($query) && trim($query) !== '') {
            $needle = mb_strtolower(trim($query));
            $visible = array_values(array_filter(
                $visible,
                static fn (array $row): bool => str_contains(mb_strtolower((string) ($row['body'] ?? '')), $needle),
            ));
        }
        $total = count($visible);
        $visible = array_slice($visible, 0, self::LIST_MAX);

        return [
            'notes' => array_map(fn (array $row): array => $this->publicRow($row, $identity), $visible),
            'total' => $total,
            'scoped' => true,
            'workspace' => $workspace,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload): array
    {
        $identity = $this->requireReader();
        $body = $this->normalizeBody($payload['body'] ?? null);
        $public = $this->isPublic($payload);
        $id = $this->table()->insert([
            'scope_key' => $this->scopeKey(),
            'author_id' => $identity->id,
            'author_name' => $this->clamp($identity->username, 64),
            'body' => $body,
            'is_critical' => $public ? 1 : 0,
        ]);

        return $this->get($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $id): array
    {
        $identity = $this->requireReader();

        return $this->publicRow($this->requireVisible($id, $identity), $identity);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function update(string $id, array $payload): array
    {
        $identity = $this->requireReader();
        $row = $this->requireOwned($id, $identity);
        $patch = [];
        if (array_key_exists('body', $payload)) {
            $patch['body'] = $this->normalizeBody($payload['body']);
        }
        if (array_key_exists('visibility', $payload) || array_key_exists('is_critical', $payload)) {
            $patch['is_critical'] = $this->isPublic($payload) ? 1 : 0;
        }
        if ($patch === []) {
            return $this->publicRow($row, $identity);
        }
        $this->table()->update($id, $patch);

        return $this->get($id);
    }

    public function delete(string $id): void
    {
        $identity = $this->requireReader();
        $this->requireOwned($id, $identity);
        $this->table()->delete($id);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function visibleRows(Identity $identity): array
    {
        $rows = $this->table()->filter(
            [['scope_key', '=', $this->scopeKey()]],
            'updated_at',
            'DESC',
            800,
        );
        $mine = $identity->id;
        $visible = [];
        foreach ($rows as $row) {
            if ((string) ($row['author_id'] ?? '') === $mine || $this->asBool($row['is_critical'] ?? 0)) {
                $visible[] = $row;
            }
        }
        usort($visible, static function (array $a, array $b): int {
            $crit = ((int) ($b['is_critical'] ?? 0)) <=> ((int) ($a['is_critical'] ?? 0));
            if ($crit !== 0) {
                return $crit;
            }

            return strcmp((string) ($b['updated_at'] ?? ''), (string) ($a['updated_at'] ?? ''));
        });

        return $visible;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireVisible(string $id, Identity $identity): array
    {
        $row = $this->table()->find($id);
        if ($row === null || (string) ($row['scope_key'] ?? '') !== $this->scopeKey()) {
            throw new NotFoundException('Note not found');
        }
        $mine = (string) ($row['author_id'] ?? '') === $identity->id;
        if (!$mine && !$this->asBool($row['is_critical'] ?? 0)) {
            throw new NotFoundException('Note not found');
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireOwned(string $id, Identity $identity): array
    {
        $row = $this->requireVisible($id, $identity);
        if ((string) ($row['author_id'] ?? '') !== $identity->id) {
            throw new NotFoundException('Note not found');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRow(array $row, Identity $identity): array
    {
        $mine = (string) ($row['author_id'] ?? '') === $identity->id;

        $public = $this->asBool($row['is_critical'] ?? 0);

        return [
            'id' => (string) ($row['id'] ?? ''),
            'body' => (string) ($row['body'] ?? ''),
            'visibility' => $public ? 'public' : 'personal',
            'is_critical' => $public,
            'mine' => $mine,
            'author' => (string) ($row['author_name'] ?? ''),
            'created_at' => (string) ($row['created_at'] ?? ''),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    private function normalizeBody(mixed $value): string
    {
        $body = trim(is_string($value) ? $value : '');
        if ($body === '') {
            throw new ValidationException(['body' => ['required']]);
        }
        if (strlen($body) > self::BODY_MAX) {
            $body = substr($body, 0, self::BODY_MAX);
        }

        return $body;
    }

    private function requireReader(): Identity
    {
        $identity = $this->session->requireIdentity();
        $this->authorizer->authorize($identity, 'systemwatch.read');
        if (!$this->current->context()->isTenant() && !$identity->isPlatformAdmin) {
            throw new AccessDeniedException('Platform notepad is for system administrators only');
        }

        return $identity;
    }

    private function workspace(): string
    {
        return $this->current->context()->isTenant() ? 'tenant' : 'system';
    }

    private function scopeKey(): string
    {
        $tenantId = $this->current->context()->tenantIdOrNull();
        if (is_string($tenantId) && $tenantId !== '') {
            return $tenantId;
        }

        return self::PLATFORM_SCOPE;
    }

    private function table(): Records
    {
        return $this->factory->system('pulse_notes');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function isPublic(array $payload): bool
    {
        if (array_key_exists('visibility', $payload)) {
            $raw = is_string($payload['visibility']) ? strtolower(trim($payload['visibility'])) : '';
            if ($raw === 'public') {
                return true;
            }
            if ($raw === 'personal' || $raw === 'private') {
                return false;
            }
            throw new ValidationException(['visibility' => ['invalid']]);
        }

        return $this->asBool($payload['is_critical'] ?? false);
    }

    private function asBool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    private function clamp(string $text, int $max): string
    {
        return strlen($text) > $max ? substr($text, 0, $max) : $text;
    }
}
