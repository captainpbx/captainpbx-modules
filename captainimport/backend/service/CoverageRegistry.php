<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainImport\Service;

/**
 * What the importer does with each module found in an old-system backup.
 *
 * status:
 *  - imported:      brought across (the plan may still mark it "partly" when records are dropped);
 *  - not_supported: no equivalent here yet, so its data is left behind;
 *  - not_needed:    server, security or reporting settings this platform handles itself.
 * A module that is not listed counts as not_supported. Labels and reasons live in i18n
 * (coverage.module.<id>, coverage.reason.<reason>), so module ids here stay generic.
 */
final class CoverageRegistry
{
    /** Keys that only hold module options; dropping them never makes a module "partly" imported. */
    private const OPTION_KEYS = [
        'settings', 'kvstore', 'kvsettings', 'advancedsettings', 'primarysettings', 'noid', 'config',
        'modulexml', 'features', 'backup', 'astmodules', 'ampusers',
    ];

    /**
     * @var array<string, array{area: string, status: string, reason?: string, steps?: list<string>}>
     */
    private const MODULES = [
        // Users and their phones
        'userman' => ['area' => 'users', 'status' => 'imported', 'steps' => ['teams', 'people']],
        'core' => ['area' => 'routing', 'status' => 'imported', 'steps' => ['desks', 'trunks', 'outbound', 'inbound']],
        'voicemail' => ['area' => 'users', 'status' => 'imported', 'steps' => ['desks', 'voicemail_messages']],
        'callforward' => ['area' => 'users', 'status' => 'imported', 'steps' => ['desks']],
        'donotdisturb' => ['area' => 'users', 'status' => 'imported', 'steps' => ['desks']],
        'findmefollow' => ['area' => 'users', 'status' => 'imported', 'steps' => ['desks']],
        'contactmanager' => ['area' => 'users', 'status' => 'imported', 'steps' => ['contacts']],
        'callwaiting' => ['area' => 'users', 'status' => 'not_supported', 'reason' => 'per_user_setting'],
        'presencestate' => ['area' => 'users', 'status' => 'not_supported', 'reason' => 'presence'],
        'ucp' => ['area' => 'users', 'status' => 'not_needed', 'reason' => 'own_portal'],
        'endpoint' => ['area' => 'users', 'status' => 'not_supported', 'reason' => 'phone_provisioning'],
        // Call handling
        'ringgroups' => ['area' => 'calls', 'status' => 'imported', 'steps' => ['handling']],
        'queues' => ['area' => 'calls', 'status' => 'imported', 'steps' => ['handling']],
        'ivr' => ['area' => 'calls', 'status' => 'imported', 'steps' => ['handling']],
        'timeconditions' => ['area' => 'calls', 'status' => 'imported', 'steps' => ['handling']],
        'daynight' => ['area' => 'calls', 'status' => 'imported', 'steps' => ['handling']],
        'conferences' => ['area' => 'calls', 'status' => 'imported', 'steps' => ['handling']],
        'paging' => ['area' => 'calls', 'status' => 'imported', 'steps' => ['handling']],
        'parking' => ['area' => 'calls', 'status' => 'imported', 'steps' => ['handling']],
        'setcid' => ['area' => 'calls', 'status' => 'imported', 'steps' => ['handling']],
        'languages' => ['area' => 'calls', 'status' => 'imported', 'steps' => ['inbound']],
        'miscdests' => ['area' => 'calls', 'status' => 'imported', 'steps' => ['handling']],
        'dynroute' => ['area' => 'calls', 'status' => 'not_supported', 'reason' => 'dynamic_route'],
        'miscapps' => ['area' => 'calls', 'status' => 'not_supported', 'reason' => 'custom_code'],
        'disa' => ['area' => 'calls', 'status' => 'not_supported', 'reason' => 'dial_through'],
        'callback' => ['area' => 'calls', 'status' => 'not_supported'],
        'directory' => ['area' => 'calls', 'status' => 'not_supported', 'reason' => 'dial_by_name'],
        'vmblast' => ['area' => 'calls', 'status' => 'not_supported', 'reason' => 'voicemail_group'],
        'queueprio' => ['area' => 'calls', 'status' => 'not_supported'],
        'conferencespro' => ['area' => 'calls', 'status' => 'not_supported'],
        'pagingpro' => ['area' => 'calls', 'status' => 'not_supported', 'reason' => 'scheduled_paging'],
        'parkpro' => ['area' => 'calls', 'status' => 'not_supported'],
        'callrecording' => ['area' => 'calls', 'status' => 'not_supported', 'reason' => 'recording_rules'],
        'customcontexts' => ['area' => 'calls', 'status' => 'not_supported', 'reason' => 'custom_code'],
        'customappsreg' => ['area' => 'calls', 'status' => 'not_supported', 'reason' => 'custom_code'],
        'hotelwakeup' => ['area' => 'calls', 'status' => 'not_supported'],
        'pms' => ['area' => 'calls', 'status' => 'not_supported'],
        'fax' => ['area' => 'calls', 'status' => 'not_supported', 'reason' => 'fax'],
        'faxpro' => ['area' => 'calls', 'status' => 'not_supported', 'reason' => 'fax'],
        'missedcall' => ['area' => 'calls', 'status' => 'not_supported'],
        'vmnotify' => ['area' => 'calls', 'status' => 'not_supported'],
        'infoservices' => ['area' => 'calls', 'status' => 'not_needed', 'reason' => 'own_feature_codes'],
        // Routing
        'blacklist' => ['area' => 'routing', 'status' => 'imported', 'steps' => ['inbound']],
        'cidlookup' => ['area' => 'routing', 'status' => 'imported', 'steps' => ['inbound']],
        'pinsets' => ['area' => 'routing', 'status' => 'imported', 'steps' => ['outbound']],
        'extensionroutes' => ['area' => 'routing', 'status' => 'imported', 'steps' => ['outbound']],
        'allowlist' => ['area' => 'routing', 'status' => 'not_supported'],
        'cos' => ['area' => 'routing', 'status' => 'not_supported', 'reason' => 'class_of_service'],
        'outroutemsg' => ['area' => 'routing', 'status' => 'not_supported', 'reason' => 'route_messages'],
        'sipsettings' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'server_wide_sip'],
        'iaxsettings' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'server_wide_sip'],
        // Sounds
        'recordings' => ['area' => 'media', 'status' => 'imported', 'steps' => ['sounds']],
        'announcement' => ['area' => 'media', 'status' => 'imported', 'steps' => ['sounds']],
        'music' => ['area' => 'media', 'status' => 'imported', 'steps' => ['sounds']],
        'soundlang' => ['area' => 'media', 'status' => 'not_needed', 'reason' => 'own_sounds'],
        'tts' => ['area' => 'media', 'status' => 'not_supported'],
        // History and reports
        'cdr' => ['area' => 'history', 'status' => 'imported', 'steps' => ['history']],
        'cel' => ['area' => 'history', 'status' => 'not_supported', 'reason' => 'event_log'],
        'cdrpro' => ['area' => 'history', 'status' => 'not_needed', 'reason' => 'reports'],
        'callaccounting' => ['area' => 'history', 'status' => 'not_needed', 'reason' => 'reports'],
        'queuestats' => ['area' => 'history', 'status' => 'not_needed', 'reason' => 'reports'],
        'qxact_reports' => ['area' => 'history', 'status' => 'not_needed', 'reason' => 'reports'],
        'recording_report' => ['area' => 'history', 'status' => 'not_needed', 'reason' => 'reports'],
        // Server
        'framework' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'server'],
        'dashboard' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'server'],
        'firewall' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'own_security'],
        'sysadmin' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'server'],
        'certman' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'own_security'],
        'pbxmfa' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'own_security'],
        'backup' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'server'],
        'adv_recovery' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'server'],
        'filestore' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'server'],
        'logfiles' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'server'],
        'manager' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'server'],
        'arimanager' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'server'],
        'pm2' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'server'],
        'restapps' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'server'],
        'printextensions' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'server'],
        'oembranding' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'server'],
        'webrtc' => ['area' => 'system', 'status' => 'not_needed', 'reason' => 'own_portal'],
    ];

    /**
     * @return array{area: string, status: string, reason: string|null, steps: list<string>, known: bool}
     */
    public static function module(string $id): array
    {
        $row = self::MODULES[strtolower($id)] ?? null;
        if ($row === null) {
            return ['area' => 'other', 'status' => 'not_supported', 'reason' => null, 'steps' => [], 'known' => false];
        }

        return [
            'area' => $row['area'],
            'status' => $row['status'],
            'reason' => $row['reason'] ?? null,
            'steps' => $row['steps'] ?? [],
            'known' => true,
        ];
    }

    public static function isOptionKey(string $key): bool
    {
        return in_array(strtolower($key), self::OPTION_KEYS, true);
    }
}
