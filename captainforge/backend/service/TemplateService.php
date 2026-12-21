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

/** Ready-made templates (files in this module) and the ones admins save (database). */
final class TemplateService
{
    public const PART_CONFIG = 'config';
    private const TYPES = ['text', 'number', 'target'];
    private const MAX_FIELDS = 12;

    private readonly Records $own;

    public function __construct(
        RecordsFactory $factory,
        private readonly ForgeAccess $access,
        private readonly ConfigurationManager $config,
        private readonly EndpointCatalog $endpoints,
        private readonly AppLogger $log,
    ) {
        $this->own = $factory->global('captainforge_templates');
    }

    /** @return array{ready: list<array<string, mixed>>, own: list<array<string, mixed>>, targets: list<array<string, string>>} */
    public function list(): array
    {
        $this->access->read();
        $own = array_map(self::present(...), $this->own->where(['part' => self::PART_CONFIG]));
        usort($own, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return [
            'ready' => self::ready(),
            'own' => $own,
            'targets' => $this->endpoints->all($this->config->generateBase()),
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function ready(): array
    {
        $raw = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/config.json');

        return json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    }

    /**
     * Put the answers into a template. Nothing is saved.
     *
     * @param array<string, mixed> $values
     * @return array{file: string, text: string}
     */
    public function fill(string $id, array $values): array
    {
        $this->access->read();
        $template = null;
        foreach (self::ready() as $candidate) {
            if ($candidate['id'] === $id) {
                $template = $candidate;
            }
        }
        $template ??= self::present($this->own->find($id) ?? throw new NotFoundException('Unknown template'));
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
            } elseif (!self::fits($field, $value)) {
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

        return ['file' => (string) $template['file'], 'text' => $text];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload): array
    {
        $identity = $this->access->write();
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
        if (!CustomFiles::has($file)) {
            $errors['file'] = ['Choose one of the listed files.'];
        }
        if ($text === '' || strlen($text) > CustomFileRenderer::MAX_BYTES) {
            $errors['text'] = ['The template needs text, up to 32,000 characters.'];
        }
        $fields = $this->cleanFields($payload['fields'] ?? [], $text);
        if ($fields === null) {
            $errors['fields'] = ['Every blank needs a question and must be used in the text.'];
        }
        foreach ($this->own->where(['part' => self::PART_CONFIG]) as $row) {
            if (mb_strtolower((string) $row['name']) === mb_strtolower($name)) {
                $errors['name'] = ['You already have a template with this name.'];
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $id = $this->own->insert([
            'part' => self::PART_CONFIG,
            'file' => $file,
            'name' => $name,
            'description' => $description === '' ? null : $description,
            'contents' => $text,
            'fields_json' => json_encode($fields, JSON_THROW_ON_ERROR),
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
            if (preg_match('/^[a-z][a-z0-9_]{0,30}$/', $name) !== 1 || isset($out[$name]) || $label === '' || mb_strlen($label) > 80
                || !in_array($type, self::TYPES, true) || !str_contains($text, '{{' . $name . '}}')) {
                return null;
            }
            $out[$name] = ['name' => $name, 'label' => $label, 'type' => $type];
        }
        preg_match_all('/\{\{([a-z][a-z0-9_]*)\}\}/', $text, $m);

        return array_diff($m[1], array_keys($out)) === [] ? array_values($out) : null;
    }

    /** @param array<string, mixed> $field */
    private static function fits(array $field, string $value): bool
    {
        if ($value === '' || strlen($value) > 200 || preg_match('/[\x00-\x1f;\[\]{}]/', $value) === 1 || $value[0] === '#') {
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
            'saved_by' => $row['saved_by'] ?? null,
        ];
    }
}
