<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Asterisk\Config;

use CaptainPbx\CaptainCore\Config\ConfigFragment;
use CaptainPbx\CaptainCore\Config\ConfigProvider;
use CaptainPbx\Modules\Asterisk\Service\ManagerUserService;

/**
 * Tenant AMI/ARI users → generated manager.conf / ari.conf fragments.
 * Platform CaptainPBX client stays in SYSTEM asterisk_settings, not here.
 */
final class TenantListenerProvider implements ConfigProvider
{
    public function __construct(
        private readonly ManagerUserService $users,
    ) {
    }

    public function fragments(): array
    {
        $ami = "; CaptainPBX generated tenant AMI users — do not edit\n";
        $ami .= "; No system/config/command. Filter channels by tenant PJSIP prefix.\n\n";
        $ari = "; CaptainPBX generated tenant ARI users — do not edit\n\n";
        foreach ($this->users->compileRows() as $row) {
            if ($row['kind'] === 'ami') {
                $read = (string) ($row['privileges']['read'] ?? 'call,cdr,reporting');
                $write = (string) ($row['privileges']['write'] ?? 'call,originate');
                $ami .= '[' . $row['username'] . "]\n";
                $ami .= 'secret=' . $row['secret'] . "\n";
                $ami .= "deny=0.0.0.0/0.0.0.0\n";
                $ami .= 'permit=' . $row['permit'] . "\n";
                $ami .= 'read=' . $read . "\n";
                $ami .= 'write=' . $write . "\n\n";
            }
            if ($row['kind'] === 'ari') {
                $readOnly = !empty($row['privileges']['read_only']) ? 'yes' : 'no';
                $ari .= '[' . $row['username'] . "]\n";
                $ari .= "type=user\n";
                $ari .= 'password=' . $row['secret'] . "\n";
                $ari .= 'read_only=' . $readOnly . "\n\n";
            }
        }

        return [
            new ConfigFragment('manager_captain.conf', $ami, 'asterisk'),
            new ConfigFragment('ari_captain.conf', $ari, 'asterisk'),
        ];
    }
}
