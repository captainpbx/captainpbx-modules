<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Auth\Service;

use CaptainPbx\CaptainCore\Security\AccountPreferences;
use CaptainPbx\Modules\Auth\Account\PreferenceRepository;
use CaptainPbx\CaptainCore\Database\Validation\ValidationException;
use CaptainPbx\CaptainCore\I18n\Catalog;
use CaptainPbx\CaptainCore\Security\AuthSession;
use CaptainPbx\CaptainCore\Security\UserIdentityDirectory;

/**
 * Identity-scoped preference bag: theme, sidebar, UI locale, SystemWatch layout/notes, IVR editor mode.
 * Portal home tiles use portal_home_layout; Phone tiles use portal_phone_layout.
 * Never reuse SystemWatch / admin dashboard keys for either.
 */
final class PreferenceService implements AccountPreferences
{
    public const THEMES = ['light', 'dark', 'system'];

    public const TEXT_SIZES = ['small', 'standard', 'large', 'extra'];

    private const NOTES_MAX = 8000;
    private const LAYOUT_MAX = 48;

    public function __construct(
        private readonly PreferenceRepository $preferences,
        private readonly AuthSession $session,
        private readonly UserIdentityDirectory $userIdentities,
        private readonly Catalog $i18n,
    ) {
    }

    /**
     * @return array{
     *   theme: string,
     *   language: string,
     *   sidebar_collapsed: bool,
     *   pulse_layout: list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>,
     *   pulse_layout_version: int,
     *   pulse_layout_system: list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>,
     *   pulse_layout_system_version: int,
     *   pulse_layout_tenant: list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>,
     *   pulse_layout_tenant_version: int,
     *   pulse_notes: string,
     *   ivr_editor_mode: string,
     *   portal_home_layout: list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>,
     *   portal_phone_layout: list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>
     * }
     */
    public function get(): array
    {
        $this->session->requireIdentity();

        return $this->normalize($this->preferences->forAccount($this->accountId()));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{
     *   theme: string,
     *   language: string,
     *   sidebar_collapsed: bool,
     *   pulse_layout: list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>,
     *   pulse_layout_version: int,
     *   pulse_layout_system: list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>,
     *   pulse_layout_system_version: int,
     *   pulse_layout_tenant: list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>,
     *   pulse_layout_tenant_version: int,
     *   pulse_notes: string,
     *   ivr_editor_mode: string,
     *   portal_home_layout: list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>,
     *   portal_phone_layout: list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>
     * }
     */
    public function save(array $payload): array
    {
        $this->session->requireIdentity();
        $next = $this->normalize($this->preferences->forAccount($this->accountId()));
        if (array_key_exists('theme', $payload)) {
            $theme = is_string($payload['theme']) ? $payload['theme'] : '';
            if (!in_array($theme, self::THEMES, true)) {
                throw new ValidationException(['theme' => ['invalid']]);
            }
            $next['theme'] = $theme;
        }
        if (array_key_exists('text_size', $payload)) {
            $size = is_string($payload['text_size']) ? $payload['text_size'] : '';
            if (!in_array($size, self::TEXT_SIZES, true)) {
                throw new ValidationException(['text_size' => ['invalid']]);
            }
            $next['text_size'] = $size;
        }
        if (array_key_exists('language', $payload)) {
            $language = is_string($payload['language']) ? trim($payload['language']) : '';
            if ($language === '' || $language === 'default') {
                $next['language'] = '';
            } elseif (!$this->i18n->isKnown($language)) {
                throw new ValidationException(['language' => ['invalid']]);
            } else {
                $next['language'] = $language;
            }
        }
        if (array_key_exists('sidebar_collapsed', $payload)) {
            $next['sidebar_collapsed'] = $this->asBool($payload['sidebar_collapsed']);
        }
        if (array_key_exists('pulse_layout', $payload)) {
            $next['pulse_layout'] = $this->normalizeLayout($payload['pulse_layout']);
        }
        if (array_key_exists('pulse_layout_version', $payload)) {
            $next['pulse_layout_version'] = max(0, min(99, (int) $payload['pulse_layout_version']));
        }
        if (array_key_exists('pulse_layout_system', $payload)) {
            $next['pulse_layout_system'] = $this->normalizeLayout($payload['pulse_layout_system']);
        }
        if (array_key_exists('pulse_layout_system_version', $payload)) {
            $next['pulse_layout_system_version'] = max(0, min(99, (int) $payload['pulse_layout_system_version']));
        }
        if (array_key_exists('pulse_layout_tenant', $payload)) {
            $next['pulse_layout_tenant'] = $this->normalizeLayout($payload['pulse_layout_tenant']);
        }
        if (array_key_exists('pulse_layout_tenant_version', $payload)) {
            $next['pulse_layout_tenant_version'] = max(0, min(99, (int) $payload['pulse_layout_tenant_version']));
        }
        if (array_key_exists('pulse_notes', $payload)) {
            $next['pulse_notes'] = $this->clampString($payload['pulse_notes'], self::NOTES_MAX);
        }
        if (array_key_exists('ivr_editor_mode', $payload)) {
            $mode = is_string($payload['ivr_editor_mode']) ? strtolower(trim($payload['ivr_editor_mode'])) : '';
            if (!in_array($mode, ['canvas', 'form'], true)) {
                throw new ValidationException(['ivr_editor_mode' => ['invalid']]);
            }
            $next['ivr_editor_mode'] = $mode;
        }
        if (array_key_exists('portal_home_layout', $payload)) {
            $next['portal_home_layout'] = $this->normalizePortalHomeLayout($payload['portal_home_layout']);
        }
        if (array_key_exists('portal_phone_layout', $payload)) {
            $next['portal_phone_layout'] = $this->normalizePortalPhoneLayout($payload['portal_phone_layout']);
        }
        $this->preferences->save($this->accountId(), $next);

        return $next;
    }

    /**
     * @param array<string, mixed> $stored
     * @return array{
     *   theme: string,
     *   language: string,
     *   sidebar_collapsed: bool,
     *   pulse_layout: list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>,
     *   pulse_layout_version: int,
     *   pulse_layout_system: list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>,
     *   pulse_layout_system_version: int,
     *   pulse_layout_tenant: list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>,
     *   pulse_layout_tenant_version: int,
     *   pulse_notes: string,
     *   ivr_editor_mode: string,
     *   portal_home_layout: list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>,
     *   portal_phone_layout: list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>
     * }
     */
    private function normalize(array $stored): array
    {
        $theme = $stored['theme'] ?? 'system';

        return [
            'theme' => is_string($theme) && in_array($theme, self::THEMES, true) ? $theme : 'system',
            'text_size' => is_string($stored['text_size'] ?? null) && in_array($stored['text_size'], self::TEXT_SIZES, true)
                ? $stored['text_size']
                : 'standard',
            'language' => $this->normalizeLanguage($stored['language'] ?? ''),
            'sidebar_collapsed' => $this->asBool($stored['sidebar_collapsed'] ?? false),
            'pulse_layout' => $this->normalizeLayout($stored['pulse_layout'] ?? []),
            'pulse_layout_version' => max(0, min(99, (int) ($stored['pulse_layout_version'] ?? 0))),
            'pulse_layout_system' => $this->normalizeLayout($stored['pulse_layout_system'] ?? []),
            'pulse_layout_system_version' => max(0, min(99, (int) ($stored['pulse_layout_system_version'] ?? 0))),
            'pulse_layout_tenant' => $this->normalizeLayout($stored['pulse_layout_tenant'] ?? []),
            'pulse_layout_tenant_version' => max(0, min(99, (int) ($stored['pulse_layout_tenant_version'] ?? 0))),
            'pulse_notes' => $this->clampString($stored['pulse_notes'] ?? '', self::NOTES_MAX),
            'ivr_editor_mode' => in_array(($stored['ivr_editor_mode'] ?? ''), ['canvas', 'form'], true)
                ? (string) $stored['ivr_editor_mode']
                : 'canvas',
            'portal_home_layout' => $this->normalizePortalHomeLayout($stored['portal_home_layout'] ?? []),
            'portal_phone_layout' => $this->normalizePortalPhoneLayout($stored['portal_phone_layout'] ?? []),
        ];
    }

    /**
     * User portal home tiles only. Distinct from SystemWatch admin dashboard layouts.
     *
     * @return list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>
     */
    private function normalizePortalHomeLayout(mixed $raw): array
    {
        return $this->normalizeNamedPortalLayout(
            $raw,
            ['status' => true, 'voicemail' => true, 'calls' => true, 'parked' => true],
            3,
            48,
            96,
        );
    }

    /**
     * User portal Phone tiles (dial pad, favorites, parked, voicemail, recents).
     *
     * @return list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>
     */
    private function normalizePortalPhoneLayout(mixed $raw): array
    {
        return $this->normalizeNamedPortalLayout(
            $raw,
            ['pad' => true, 'favorites' => true, 'recents' => true, 'voicemail' => true, 'parked' => true],
            3,
            48,
            96,
        );
    }

    /**
     * @param array<string, true> $allowed
     * @return list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>
     */
    private function normalizeNamedPortalLayout(mixed $raw, array $allowed, int $minH, int $maxH, int $maxY = 40): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($raw as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = is_string($row['id'] ?? null) ? $row['id'] : '';
            if (!isset($allowed[$id]) || isset($seen[$id])) {
                continue;
            }
            $w = max(3, min(12, (int) ($row['w'] ?? 4)));
            $h = max($minH, min($maxH, (int) ($row['h'] ?? 5)));
            $x = max(0, min(12 - $w, (int) ($row['x'] ?? 0)));
            $y = max(0, min($maxY, (int) ($row['y'] ?? 0)));
            $seen[$id] = true;
            $out[] = [
                'id' => $id,
                'order' => (int) ($row['order'] ?? $index),
                'x' => $x,
                'y' => $y,
                'w' => $w,
                'h' => $h,
                'hidden' => false,
            ];
        }

        return $out;
    }

    /**
     * @return list<array{id: string, order: int, x: int, y: int, w: int, h: int, hidden: bool}>
     */
    private function normalizeLayout(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($raw as $index => $row) {
            if (count($out) >= self::LAYOUT_MAX) {
                break;
            }
            if (!is_array($row)) {
                continue;
            }
            $id = is_string($row['id'] ?? null) ? $row['id'] : '';
            if ($id === '' || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $id) || isset($seen[$id])) {
                continue;
            }
            $w = max(3, min(12, (int) ($row['w'] ?? 6)));
            $h = max(2, min(6, (int) ($row['h'] ?? 3)));
            $x = max(0, min(12 - $w, (int) ($row['x'] ?? 0)));
            $y = max(0, min(40, (int) ($row['y'] ?? 0)));
            $seen[$id] = true;
            $out[] = [
                'id' => $id,
                'order' => (int) ($row['order'] ?? $index),
                'x' => $x,
                'y' => $y,
                'w' => $w,
                'h' => $h,
                'hidden' => $this->asBool($row['hidden'] ?? false),
            ];
        }

        return $out;
    }

    private function normalizeLanguage(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $language = trim($value);
        if ($language === '' || $language === 'default') {
            return '';
        }

        return $this->i18n->isKnown($language) ? $language : '';
    }

    private function asBool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    private function clampString(mixed $value, int $max): string
    {
        $text = is_string($value) ? $value : '';
        if (strlen($text) > $max) {
            return substr($text, 0, $max);
        }

        return $text;
    }

    private function accountId(): string
    {
        $identity = $this->session->requireIdentity();

        return $this->userIdentities->identityIdForUser($identity->id) ?? $identity->id;
    }
}
