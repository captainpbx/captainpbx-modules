<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Config;

use CaptainPbx\CaptainCore\Config\ConfigFragment;
use CaptainPbx\CaptainCore\Config\ConfigOverlay;
use CaptainPbx\CaptainCore\Security\SecretBox;

/**
 * Writes own dialplan next to ours, and the scripts for the service that runs them.
 * Both files are always written, so deleting an item also removes it from the live system.
 */
final class ForgeItemsOverlay implements ConfigOverlay
{
    public const DIALPLAN_FILE = 'extensions_custom.conf';
    public const SCRIPTS_FILE = 'scripts/scripts.json';

    public function __construct(
        private readonly ForgeItems $items,
        private readonly SecretBox $box,
    ) {
    }

    public function overlay(array $generated): array
    {
        return [
            self::dialplan(array_column($this->items->all('dialplan'), 'contents', 'name')),
            new ConfigFragment(self::SCRIPTS_FILE, json_encode(
                ['scripts' => array_map($this->script(...), $this->items->all('agi'))],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT,
            ) . "\n", 'captainforge'),
        ];
    }

    /** @param array<string, string> $texts name => dialplan */
    public static function dialplan(array $texts): ConfigFragment
    {
        $body = "; Your own dialplan, written by CaptainPBX. Change it under Captain Forge, Dialplan.\n";
        foreach ($texts as $name => $text) {
            $body .= "\n; " . preg_replace('/[^\p{L}\p{N} ._-]/u', '', (string) $name) . "\n" . rtrim($text) . "\n";
        }

        return new ConfigFragment(self::DIALPLAN_FILE, $body, 'captainforge');
    }

    /**
     * What the script service gets. "Try it" sends the same.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    public function script(array $item): array
    {
        $secret = (string) $item['secret'];

        return [
            'id' => (string) $item['id'],
            'way' => (string) $item['way'],
            'language' => $item['language'],
            'contents' => (string) $item['contents'],
            'settings' => (object) $item['settings'],
            'secret' => str_starts_with($secret, SecretBox::PREFIX) ? $this->box->decrypt($secret) : '',
            'limit' => (int) $item['time_limit'],
        ];
    }
}
