<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Service;

use CaptainPbx\CaptainCore\Config\ConfigurationManager;
use CaptainPbx\CaptainCore\Database\Repository\Records;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\Http\NotFoundException;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\Modules\CaptainForge\Config\CustomFileRenderer;
use CaptainPbx\Modules\CaptainForge\Config\CustomFiles;
use CaptainPbx\Modules\CaptainForge\Config\ForgeItems;

/** Ready-made templates (files in this module) and the ones admins save (database). */
final class TemplateService
{
    public const PARTS = ['config', 'agi', 'dialplan'];
    /** Stands for the context name, which must differ in every copy. */
    public const CONTEXT = '{{context}}';
    private const TYPES = ['text', 'number', 'target'];
    private const MAX_FIELDS = 12;

    private readonly Records $own;

    public function __construct(
        RecordsFactory $factory,
        private readonly ForgeAccess $access,
        private readonly ConfigurationManager $config,
        private readonly EndpointCatalog $endpoints,
        private readonly ItemService $items,
        private readonly ForgeItems $saved,
        private readonly AppLogger $log,
    ) {
        $this->own = $factory->global('captainforge_templates');
    }

    /** @return array{ready: list<array<string, mixed>>, own: list<array<string, mixed>>, targets: list<array<string, string>>} */
    public function list(string $part): array
    {
        $this->access->read();
        $own = array_map(self::present(...), $this->own->where(['part' => $part]));
        usort($own, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return [
            'ready' => self::ready($part),
            'own' => $own,
            'targets' => $part === 'config' ? $this->endpoints->all($this->config->generateBase()) : [],
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function ready(string $part): array
    {
        $raw = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/' . $part . '.json');
        $all = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);

        // Longer texts are written as a list of lines, so they stay readable in the file.
        return array_map(static fn (array $t): array => ['text' => is_array($t['text']) ? implode("\n", $t['text']) : $t['text']] + $t, $all);
    }

    /**
     * Put the answers into a template. Nothing is saved.
     *
     * @param array<string, mixed> $values
     * @return array{file: string, text: string, results: list<string>}
     */
    public function fill(string $id, array $values): array
    {
        $this->access->read();
        $template = null;
        $part = 'config';
        foreach (self::PARTS as $one) {
            foreach (self::ready($one) as $candidate) {
                if ($candidate['id'] === $id) {
                    $template = $candidate;
                    $part = $one;
                }
            }
        }
        if ($template === null) {
            $row = $this->own->find($id) ?? throw new NotFoundException('Unknown template');
            $template = self::present($row);
            $part = (string) $row['part'];
        }
        $errors = [];
        $sets = [[]];
        foreach ($template['fields'] as $field) {
            $name = (string) $field['name'];
            $raw = $values[$name] ?? $field['default'] ?? '';
            $value = is_scalar($raw) ? trim((string) $raw) : '';
            $all = [$value];
            if ($field['type'] === 'target') {
                $all = $this->targets($value);
                if ($all === []) {
                    $errors[$name] = ['Choose a trunk or phone.'];
                    continue;
                }
            } elseif (!self::fits($part, $field, $value)) {
                $errors[$name] = ['This value cannot be used here.'];
                continue;
            }
            $next = [];
            foreach ($all as $one) {
                foreach ($sets as $set) {
                    $next[] = $set + ['{{' . $name . '}}' => $one];
                }
            }
            $sets = $next;
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $text = implode("\n\n", array_map(static fn (array $set): string => strtr((string) $template['text'], $set), $sets));

        if ($part === 'dialplan') {
            $text = str_replace(self::CONTEXT, $this->freeContext((string) ($template['name'] ?? $template['id'])), $text);
        }

        return ['file' => (string) $template['file'], 'text' => $text, 'results' => $template['results'] ?? []];
    }

    /** A context name like the template, with a number when it is taken. */
    private function freeContext(string $wish): string
    {
        $base = trim(substr((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($wish)), 0, 40), '-');
        $base = 'my-' . ($base === '' ? 'dialplan' : $base);
        $taken = $this->items->takenContexts($this->saved->all('dialplan'));
        for ($name = $base, $n = 2; isset($taken[$name]); $n++) {
            $name = $base . '-' . $n;
        }

        return $name;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload): array
    {
        $identity = $this->access->write();
        $part = (string) ($payload['part'] ?? 'config');
        if (!in_array($part, self::PARTS, true)) {
            throw new ValidationException(['part' => ['Unknown kind of template.']]);
        }
        $name = trim((string) ($payload['name'] ?? ''));
        $description = trim((string) ($payload['description'] ?? ''));
        $file = (string) ($payload['file'] ?? '');
        $text = trim(str_replace(["\r\n", "\r"], "\n", (string) ($payload['text'] ?? '')));
        $errors = [];
        if ($name === '' || mb_strlen($name) > 80) {
            $errors['name'] = ['Give the template a name of up to 80 characters.'];
        }
        if (mb_strlen($description) > 255) {
            $errors['description'] = ['Use up to 255 characters.'];
        }
        $files = ['agi' => [...ItemRules::LANGUAGES, 'web', 'digits', 'remote'], 'dialplan' => ['dialplan']];
        if (!($part === 'config' ? CustomFiles::has($file) : in_array($file, $files[$part], true))) {
            $errors['file'] = ['Choose one of the listed files.'];
        }
        $most = $part === 'agi' ? ItemRules::MAX_CODE : CustomFileRenderer::MAX_BYTES;
        if ($text === '' || strlen($text) > $most) {
            $errors['text'] = ['The template needs text, up to ' . number_format($most) . ' characters.'];
        }
        $fields = $this->cleanFields($payload['fields'] ?? [], $text);
        $results = array_filter(is_array($payload['results'] ?? null) ? $payload['results'] : [], static fn (mixed $r): bool => is_string($r) && preg_match('/^[A-Za-z0-9_-]{1,24}$/', $r) === 1);
        if ($fields === null) {
            $errors['fields'] = ['Every blank needs a question and must be used in the text.'];
        }
        foreach ($this->own->where(['part' => $part]) as $row) {
            if (mb_strtolower((string) $row['name']) === mb_strtolower($name)) {
                $errors['name'] = ['You already have a template with this name.'];
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $id = $this->own->insert([
            'part' => $part,
            'file' => $file,
            'name' => $name,
            'description' => $description === '' ? null : $description,
            'contents' => $text,
            'fields_json' => json_encode($fields, JSON_THROW_ON_ERROR),
            'results' => $results === [] ? null : implode(',', array_slice($results, 0, 30)),
            'saved_by' => $identity->username,
        ]);
        $this->log->info('CaptainForge', 'template.create', 'Template saved', ['name' => $name, 'file' => $file]);

        return self::present($this->own->find($id) ?? throw new NotFoundException('Unknown template'));
    }

    public function delete(string $id): void
    {
        $this->access->write();
        if ($this->own->find($id) === null) {
            throw new NotFoundException('Unknown template');
        }
        $this->own->forceDelete($id);
    }

    /** @return list<string> */
    private function targets(string $value): array
    {
        $out = [];
        foreach ($this->endpoints->all($this->config->generateBase()) as $target) {
            if ($target['id'] === $value || ($value === '*trunks' && $target['kind'] === 'trunk') || ($value === '*phones' && $target['kind'] === 'phone')) {
                $out[] = $target['id'];
            }
        }

        return $out;
    }

    /**
     * @return list<array{name: string, label: string, type: string}>|null
     */
    private function cleanFields(mixed $raw, string $text): ?array
    {
        if (!is_array($raw) || count($raw) > self::MAX_FIELDS) {
            return null;
        }
        $out = [];
        foreach ($raw as $field) {
            if (!is_array($field)) {
                return null;
            }
            $name = (string) ($field['name'] ?? '');
            $label = trim((string) ($field['label'] ?? ''));
            $type = (string) ($field['type'] ?? 'text');
            if (preg_match('/^[a-z][a-z0-9_]{0,30}$/', $name) !== 1 || $name === 'context' || isset($out[$name]) || $label === '' || mb_strlen($label) > 80
                || !in_array($type, self::TYPES, true) || !str_contains($text, '{{' . $name . '}}')) {
                return null;
            }
            $out[$name] = ['name' => $name, 'label' => $label, 'type' => $type];
        }
        preg_match_all('/\{\{([a-z][a-z0-9_]*)\}\}/', $text, $m);

        return array_diff($m[1], array_keys($out), ['context']) === [] ? array_values($out) : null;
    }

    /**
     * What is typed goes into the middle of a text, so it must never end the place it is put in.
     *
     * @param array<string, mixed> $field
     */
    private static function fits(string $part, array $field, string $value): bool
    {
        $never = ['config' => '/[\x00-\x1f;\[\]{}]/', 'agi' => '/[\x00-\x1f\x7f"\'\\\\`$]|\{\{/', 'dialplan' => '/[\x00-\x1f\x7f"\'\\\\`$;,(){}\[\]]/'];
        if ($value === '' || strlen($value) > 500 || preg_match($never[$part], $value) === 1 || $value[0] === '#') {
            return false;
        }

        return match ($field['type']) {
            'number' => preg_match('/^\d{1,9}$/', $value) === 1 && (int) $value >= (int) ($field['min'] ?? 0) && (int) $value <= (int) ($field['max'] ?? 999999999),
            'choice' => in_array($value, $field['options'], true),
            default => !isset($field['pattern']) || preg_match('~' . $field['pattern'] . '~', $value) === 1,
        };
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function present(array $row): array
    {
        $fields = $row['fields_json'] ?? '[]';

        return [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'description' => (string) ($row['description'] ?? ''),
            'file' => (string) $row['file'],
            'text' => (string) $row['contents'],
            'fields' => is_string($fields) ? json_decode($fields, true, 16, JSON_THROW_ON_ERROR) : $fields,
            'results' => ($row['results'] ?? '') === '' ? [] : explode(',', (string) $row['results']),
            'saved_by' => $row['saved_by'] ?? null,
        ];
    }
}
