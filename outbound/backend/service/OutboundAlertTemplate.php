<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Outbound\Service;

/**
 * Excess-use email templates use {{variable}} placeholders filled from call/channel context.
 */
final class OutboundAlertTemplate
{
    public const DEFAULT_SUBJECT = '[{{system_name}}] Outbound excess use — {{route_name}}';

    public const DEFAULT_BODY = <<<'TXT'
Outbound excess use was detected.

Tenant: {{tenant_name}} ({{tenant_slug}})
Route: {{route_name}}
Dialed: {{dialed}}
Caller: {{caller_id}} (extension {{extension}})
Reason: {{reason_label}}
Last dial status: {{dial_status}}
Trunks tried: {{trunks_tried}}
When: {{occurred_at}}

This alert fires when a call matches this route but cannot complete because every trunk
in the failover list returned CHANUNAVAIL or CONGESTION (peer down, trunk full, or
carrier congestion).
TXT;

    /**
     * @return list<array{key: string, label: string, example: string, help: string}>
     */
    public static function catalog(): array
    {
        return [
            ['key' => 'system_name', 'label' => 'System name', 'example' => 'CaptainPBX', 'help' => 'Product / appliance display name'],
            ['key' => 'tenant_name', 'label' => 'Tenant name', 'example' => 'Acme', 'help' => 'Current tenant display name'],
            ['key' => 'tenant_slug', 'label' => 'Tenant slug', 'example' => 'acme', 'help' => 'Tenant slug used in dialplan contexts'],
            ['key' => 'route_name', 'label' => 'Route name', 'example' => 'Outside line (dial 9)', 'help' => 'Outbound route that matched'],
            ['key' => 'route_id', 'label' => 'Route id', 'example' => '01J…', 'help' => 'Internal route id'],
            ['key' => 'dialed', 'label' => 'Dialed number', 'example' => '95551212', 'help' => 'Digits the extension dialed (EXTEN)'],
            ['key' => 'dialed_sent', 'label' => 'Number sent to trunk', 'example' => '5551212', 'help' => 'Number after prepend / strip'],
            ['key' => 'extension', 'label' => 'Extension', 'example' => '1001', 'help' => 'Calling extension number'],
            ['key' => 'caller_id', 'label' => 'Caller ID number', 'example' => '1001', 'help' => 'CALLERID(num) at alert time'],
            ['key' => 'caller_name', 'label' => 'Caller ID name', 'example' => 'Alice', 'help' => 'CALLERID(name) at alert time'],
            ['key' => 'dial_status', 'label' => 'Dial status', 'example' => 'CONGESTION', 'help' => 'Final Asterisk DIALSTATUS'],
            ['key' => 'reason', 'label' => 'Reason code', 'example' => 'trunk_exhausted', 'help' => 'Machine-readable reason'],
            ['key' => 'reason_label', 'label' => 'Reason label', 'example' => 'All trunks congested or unavailable', 'help' => 'Human-readable reason'],
            ['key' => 'trunks_tried', 'label' => 'Trunks tried', 'example' => 'Primary → Backup', 'help' => 'Failover trunk names in order'],
            ['key' => 'trunk_count', 'label' => 'Trunk count', 'example' => '2', 'help' => 'How many trunks were attempted'],
            ['key' => 'channel', 'label' => 'Channel', 'example' => 'PJSIP/1001-0000001a', 'help' => 'Asterisk channel name'],
            ['key' => 'uniqueid', 'label' => 'Unique ID', 'example' => '1725…', 'help' => 'Asterisk UNIQUEID'],
            ['key' => 'linkedid', 'label' => 'Linked ID', 'example' => '1725…', 'help' => 'Asterisk LINKEDID'],
            ['key' => 'occurred_at', 'label' => 'Occurred at', 'example' => '2026-09-07 17:40:00', 'help' => 'Local timestamp of the alert'],
            ['key' => 'occurred_at_iso', 'label' => 'Occurred at (ISO)', 'example' => '2026-09-07T12:10:00Z', 'help' => 'UTC ISO-8601 timestamp'],
        ];
    }

    /** @return array<string, string> */
    public static function sampleVars(): array
    {
        $out = [];
        foreach (self::catalog() as $row) {
            $out[$row['key']] = $row['example'];
        }

        return $out;
    }

    /**
     * @param array<string, scalar|null> $vars
     */
    public function render(string $template, array $vars): string
    {
        return (string) preg_replace_callback(
            '/\{\{\s*([a-z0-9_]+)\s*\}\}/i',
            static function (array $m) use ($vars): string {
                $key = strtolower($m[1]);
                if (!array_key_exists($key, $vars) || $vars[$key] === null) {
                    return '';
                }

                return (string) $vars[$key];
            },
            $template,
        );
    }

    public static function defaultSubject(): string
    {
        return self::DEFAULT_SUBJECT;
    }

    public static function defaultBody(): string
    {
        return self::DEFAULT_BODY;
    }
}
