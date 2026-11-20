<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Moh\Config;

use CaptainPbx\Modules\Moh\Service\MohService;
use CaptainPbx\CaptainCore\Config\ConfigFragment;
use CaptainPbx\CaptainCore\Config\ConfigProvider;

/**
 * Generates musiconhold_captain.conf (included via Asterisk tryinclude - never writes /etc/asterisk).
 */
final class MohConfigProvider implements ConfigProvider
{
    public function __construct(
        private readonly MohService $service,
    ) {
    }

    public function fragments(): array
    {
        $body = "; CaptainPBX generated music on hold — do not edit\n\n";
        $any = false;
        foreach ($this->service->compileSets() as $set) {
            foreach ($set['classes'] as $class) {
                if (empty($class['enabled'])) {
                    continue;
                }
                $any = true;
                $name = (string) $class['asterisk_class'];
                $dir = (string) $class['directory'];
                $sort = (string) ($class['sort'] ?? 'alpha');
                $body .= '[' . $name . "]\n";
                $body .= "mode=files\n";
                $body .= 'directory=' . $dir . "\n";
                $body .= 'sort=' . ($sort === 'random' ? 'random' : 'alpha') . "\n";
                if (!empty($class['is_default'])) {
                    $body .= "; captain_default=1 for tenant {$set['tenant_slug']}\n";
                }
                $body .= "\n";
            }
        }
        if (!$any) {
            $body .= "; (no MOH classes)\n";
        }

        return [new ConfigFragment('musiconhold_captain.conf', $body, 'moh')];
    }
}
