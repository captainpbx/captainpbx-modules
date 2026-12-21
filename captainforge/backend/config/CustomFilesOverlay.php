<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainForge\Config;

use CaptainPbx\CaptainCore\Config\ConfigFragment;
use CaptainPbx\CaptainCore\Config\ConfigOverlay;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Module\ModuleManager;

/**
 * Writes {file}_custom.conf next to our generated files on every Sync & Apply.
 * Every file is always written, so clearing one also clears it in Asterisk.
 */
final class CustomFilesOverlay implements ConfigOverlay
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly ModuleManager $modules,
        private readonly CustomFileRenderer $renderer,
    ) {
    }

    public function overlay(array $generated): array
    {
        $texts = [];
        if ($this->modules->isEnabled('captainforge')) {
            foreach ($this->factory->global('captainforge_files')->all() as $row) {
                $texts[(string) $row['file']] = (string) $row['contents'];
            }
        }

        return $this->build($generated, $texts);
    }

    /**
     * @param list<ConfigFragment> $generated
     * @param array<string, string> $texts file => own text
     * @return list<ConfigFragment>
     */
    public function build(array $generated, array $texts): array
    {
        $out = [];
        foreach (CustomFiles::ALL as $file => $rules) {
            $done = $this->renderer->render($file, $texts[$file] ?? '', self::ours($file, $generated));
            if ($rules['general']) {
                $out[] = new ConfigFragment($file . '_custom_general.conf', $done->general, 'captainforge');
            }
            $out[] = new ConfigFragment($file . '_custom.conf', $done->rest, 'captainforge');
        }

        return $out;
    }

    /** @param list<ConfigFragment> $generated */
    public static function ours(string $file, array $generated): string
    {
        $parts = [];
        foreach ($generated as $fragment) {
            if (CustomFiles::belongs($file, $fragment->filename)) {
                $parts[] = $fragment->contents;
            }
        }

        return implode("\n", $parts);
    }
}
