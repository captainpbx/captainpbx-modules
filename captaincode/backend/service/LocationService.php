<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainCode\Service;

use CaptainPbx\CaptainCore\Config\ApplyState;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;

/** Rooms and areas staff key in when calling a code (usually the room number). */
final class LocationService
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly PromptLookup $prompts,
        private readonly CodeAudio $audio,
        private readonly ApplyState $apply,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(TenantContext $ctx): array
    {
        return array_map(fn (array $r): array => $this->present($r), $this->rows($ctx)->filter([], 'number'));
    }

    /** @return array<string, mixed>|null */
    public function byNumber(TenantContext $ctx, string $number): ?array
    {
        $row = $this->rows($ctx)->where(['number' => $number])[0] ?? null;

        return $row === null ? null : $this->present($row);
    }

    /**
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    public function save(TenantContext $ctx, ?string $id, array $p): array
    {
        $old = null;
        if ($id !== null) {
            $old = $this->rows($ctx)->find($id);
            if ($old === null) {
                throw new NotFoundException('Location not found');
            }
        }
        $data = $this->validate($ctx, $p + ($old ?? []), $id);
        if ($id === null) {
            $id = $this->rows($ctx)->insert($data);
        } else {
            $this->rows($ctx)->update($id, $data);
        }
        $row = (array) $this->rows($ctx)->find($id);
        $this->audio->prepareLocation($ctx, $row);
        $this->apply->markPending();

        return $this->present($row);
    }

    public function delete(TenantContext $ctx, string $id): void
    {
        if ($this->rows($ctx)->find($id) === null) {
            throw new NotFoundException('Location not found');
        }
        $this->rows($ctx)->forceDelete($id);
        $this->apply->markPending();
    }

    /**
     * Rows from a spreadsheet: number, name, department, building, floor. Existing numbers are updated.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{created: int, updated: int, errors: list<array{row: int, message: string}>}
     */
    public function import(TenantContext $ctx, array $rows, bool $dryRun): array
    {
        $created = 0;
        $updated = 0;
        $errors = [];
        $seen = [];
        foreach (array_slice($rows, 0, 5000) as $i => $raw) {
            $number = trim((string) ($raw['number'] ?? ''));
            if (isset($seen[$number])) {
                $errors[] = ['row' => $i + 1, 'message' => 'Number ' . $number . ' is listed twice.'];
                continue;
            }
            $seen[$number] = true;
            $existing = $number === '' ? null : ($this->rows($ctx)->where(['number' => $number])[0] ?? null);
            try {
                $data = $this->validate($ctx, $raw, $existing !== null ? (string) $existing['id'] : null);
            } catch (ValidationException $e) {
                $errors[] = ['row' => $i + 1, 'message' => implode(' ', array_merge(...array_values($e->errors())))];
                continue;
            }
            if ($dryRun) {
                $existing === null ? ++$created : ++$updated;
                continue;
            }
            if ($existing === null) {
                $this->rows($ctx)->insert($data);
                ++$created;
            } else {
                $this->rows($ctx)->update((string) $existing['id'], $data);
                ++$updated;
            }
        }
        if (!$dryRun && ($created + $updated) > 0) {
            foreach ($this->rows($ctx)->all() as $row) {
                $this->audio->prepareLocation($ctx, $row);
            }
            $this->apply->markPending();
        }

        return ['created' => $created, 'updated' => $updated, 'errors' => $errors];
    }

    public function exportCsv(TenantContext $ctx): string
    {
        $fh = fopen('php://temp', 'w+');
        fputcsv($fh, ['number', 'name', 'department', 'building', 'floor'], escape: '');
        foreach ($this->rows($ctx)->filter([], 'number') as $r) {
            fputcsv($fh, [(string) $r['number'], (string) $r['name'], (string) ($r['department'] ?? ''), (string) ($r['building'] ?? ''), (string) ($r['floor'] ?? '')], escape: '');
        }
        rewind($fh);

        return (string) stream_get_contents($fh);
    }

    /**
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    private function validate(TenantContext $ctx, array $p, ?string $id): array
    {
        $errors = [];
        $number = trim((string) ($p['number'] ?? ''));
        if (preg_match('/^[0-9]{1,8}$/', $number) !== 1) {
            $errors['number'][] = 'Use 1 to 8 digits (what staff key in, usually the room number).';
        } else {
            foreach ($this->rows($ctx)->where(['number' => $number]) as $r) {
                if ((string) $r['id'] !== (string) $id) {
                    $errors['number'][] = 'Another location already uses ' . $number . '.';
                }
            }
        }
        $name = mb_substr(trim((string) ($p['name'] ?? '')), 0, 128);
        if ($name === '') {
            $errors['name'][] = 'Enter how the location is spoken, for example "ICU room 12".';
        }
        $prompt = trim((string) ($p['prompt_id'] ?? ''));
        if ($prompt !== '' && !$this->prompts->exists($ctx, $prompt)) {
            $errors['prompt_id'][] = 'That recording is no longer in Sounds → Prompts.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $opt = static fn (string $k, int $max): ?string => ($v = mb_substr(trim((string) ($p[$k] ?? '')), 0, $max)) === '' ? null : $v;

        return [
            'number' => $number,
            'name' => $name,
            'department' => $opt('department', 128),
            'building' => $opt('building', 64),
            'floor' => $opt('floor', 32),
            'prompt_id' => $prompt === '' ? null : $prompt,
            'enabled' => filter_var($p['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
        ];
    }

    /** @return array<string, mixed> */
    private function present(array $r): array
    {
        return [
            'id' => (string) $r['id'],
            'number' => (string) $r['number'],
            'name' => (string) $r['name'],
            'department' => (string) ($r['department'] ?? ''),
            'building' => (string) ($r['building'] ?? ''),
            'floor' => (string) ($r['floor'] ?? ''),
            'prompt_id' => $r['prompt_id'] !== null ? (string) $r['prompt_id'] : null,
            'enabled' => (bool) $r['enabled'],
        ];
    }

    private function rows(TenantContext $ctx): \CaptainPbx\CaptainCore\Database\Repository\Records
    {
        return $this->factory->tenant('captaincode_locations', $ctx);
    }
}
