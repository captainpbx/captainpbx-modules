<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainConnect\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\Modules\CaptainConnect\Service\ConnectSettings;
use CaptainPbx\Modules\CaptainConnect\Service\FlowService;
use CaptainPbx\Modules\CaptainConnect\Service\StreamService;

/**
 * Dialplan for Captain Connect destinations. Each one asks this server (over the loopback address,
 * with the organization's local key) what to do, and always ends in the configured "then" destination.
 */
final class ConnectDialplan
{
    public const LOCAL = 'https://127.0.0.1/api/v1/connect/internal';

    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly FlowService $flows,
        private readonly ConnectSettings $settings,
    ) {
    }

    public static function context(string $slug, string $kind, string $id = ''): string
    {
        return 'cx-' . $slug . '-' . $kind . ($id !== '' ? '-' . strtolower($id) : '');
    }

    /** @return array<string, string> context => body */
    public function build(TenantContext $ctx, string $slug): array
    {
        $rows = $this->factory->tenant('captainconnect_flows', $ctx)->filter([['enabled', '=', 1]], 'name');
        $out = [];
        $media = self::context($slug, 'media');
        $out[$media] = '[' . $media . "]\n"
            . "; Live audio copies (listen-only) are sent to the media bridge from here\n"
            . "exten => _[0-9a-f].,1,Answer()\n"
            . ' same => n,AudioSocket(${EXTEN},' . StreamService::BRIDGE . ")\n"
            . " same => n,Hangup()\n";
        if ($rows === []) {
            return $out;
        }
        $key = $this->settings->localKey($ctx);
        $tid = (string) $ctx->tenantId();
        foreach ($rows as $f) {
            $kind = (string) $f['kind'];
            $c = self::context($slug, $kind, (string) $f['id']);
            $next = $this->flows->nextLines($ctx, $f);
            $body = match ($kind) {
                'flow', 'lookup' => $this->ask($slug, $tid, $key, $f, $next),
                'talk' => $this->talk($tid, $key, $f, $next),
                'listen' => $this->listen($tid, $key, $f, $next),
                default => null,
            };
            if ($body !== null) {
                $out[$c] = '[' . $c . "]\n" . $body;
            }
        }

        return $out;
    }

    /** @param list<string> $next */
    private function ask(string $slug, string $tid, string $key, array $f, array $next): string
    {
        $id = (string) $f['id'];
        $timeout = (int) $f['timeout'] + 2;
        $url = self::LOCAL . '/ask?tenant=' . $tid . '&flow=' . $id
            . '&call_id=${URIENCODE(${CHANNEL(linkedid)})}&from=${URIENCODE(${CALLERID(num)})}&to=${URIENCODE(${CXF_TO})}'
            . '&digits=${URIENCODE(${CXF_DIGITS})}&step=${CXF_STEP}';
        $l = [];
        $l[] = 'exten => s,1,NoOp(Captain Connect ' . self::safe((string) $f['name']) . ')';
        $l[] = ' same => n,Set(CXF_STEP=0)';
        $l[] = ' same => n,Set(CXF_DIGITS=)';
        $l[] = ' same => n,Set(CXF_TO=${CALLERID(dnid)})';
        foreach (self::curlOptions($key, $timeout) as $o) {
            $l[] = ' same => n,' . $o;
        }
        $l[] = ' same => n(ask),Set(CXF_STEP=$[${CXF_STEP} + 1])';
        $l[] = ' same => n,GotoIf($[${CXF_STEP} > ' . FlowService::MAX_STEPS . ']?next)';
        $l[] = ' same => n,Set(CXF_R=${CURL(' . $url . ')})';
        // Test the length: the reply is JSON, and its quotes would break a string comparison.
        $l[] = ' same => n,GotoIf($[${LEN(${CXF_R})} = 0]?next)';
        $l[] = ' same => n,Set(CXF_NAME=${JSON_DECODE(CXF_R,name)})';
        $l[] = ' same => n,ExecIf($["${CXF_NAME}" != ""]?Set(CALLERID(name)=${CXF_NAME}))';
        $l[] = ' same => n,Set(CXF_A=${JSON_DECODE(CXF_R,action)})';
        foreach (['transfer' => 'xfer', 'hangup' => 'hang', 'play' => 'play', 'gather' => 'gather', 'say_number' => 'say', 'talk' => 'talk'] as $a => $label) {
            $l[] = ' same => n,GotoIf($["${CXF_A}" = "' . $a . '"]?' . $label . ')';
        }
        $l[] = ' same => n(next),NoOp(Captain Connect continues)';
        foreach ($next as $line) {
            $l[] = ' same => n,' . $line;
        }
        $l[] = ' same => n,Hangup()';
        $l[] = ' same => n(xfer),Goto(' . EndpointName::transfer($slug) . ',${FILTER(0123456789*#+,${JSON_DECODE(CXF_R,to)})},1)';
        $l[] = ' same => n(hang),Hangup()';
        $l[] = ' same => n(play),Answer()';
        $l[] = ' same => n,Playback(${JSON_DECODE(CXF_R,file)})';
        $l[] = ' same => n,Goto(ask)';
        $l[] = ' same => n(gather),Answer()';
        $l[] = ' same => n,Read(CXF_DIGITS,${JSON_DECODE(CXF_R,file)},${JSON_DECODE(CXF_R,max)},,1,${JSON_DECODE(CXF_R,timeout)})';
        $l[] = ' same => n,Goto(ask)';
        $l[] = ' same => n(say),Answer()';
        $l[] = ' same => n,SayNumber(${FILTER(0123456789,${JSON_DECODE(CXF_R,number)})})';
        $l[] = ' same => n,Goto(ask)';
        $l[] = ' same => n(talk),Goto(cx-' . $slug . '-talk-${TOLOWER(${FILTER(0123456789ABCDEFGHJKMNPQRSTVWXYZ,${JSON_DECODE(CXF_R,talk)})})},s,1)';

        return implode("\n", $l) . "\n";
    }

    /** @param list<string> $next */
    private function talk(string $tid, string $key, array $f, array $next): string
    {
        $l = [];
        $l[] = 'exten => s,1,NoOp(Captain Connect talk ' . self::safe((string) $f['name']) . ')';
        $l[] = ' same => n,Answer()';
        foreach (self::curlOptions($key, 5) as $o) {
            $l[] = ' same => n,' . $o;
        }
        // The answer is a session id made by this server (hex and dashes) or nothing.
        // Without TryExec, a bridge that does not answer would end the call instead of moving on.
        $l[] = ' same => n,Set(CXS=${CURL(' . self::streamUrl($tid, (string) $f['id']) . ')})';
        $l[] = ' same => n,GotoIf($[${LEN(${CXS})} != 36]?next)';
        $l[] = ' same => n,TryExec(AudioSocket(${CXS},' . StreamService::BRIDGE . '))';
        $l[] = ' same => n(next),NoOp(Captain Connect continues)';
        foreach ($next as $line) {
            $l[] = ' same => n,' . $line;
        }
        $l[] = ' same => n,Hangup()';

        return implode("\n", $l) . "\n";
    }

    /** @param list<string> $next */
    private function listen(string $tid, string $key, array $f, array $next): string
    {
        $l = [];
        $l[] = 'exten => s,1,NoOp(Captain Connect listen ' . self::safe((string) $f['name']) . ')';
        foreach (self::curlOptions($key, 5) as $o) {
            $l[] = ' same => n,' . $o;
        }
        $l[] = ' same => n,Set(CXS=${CURL(' . self::streamUrl($tid, (string) $f['id']) . '&channel=${URIENCODE(${CHANNEL})})})';
        foreach ($next as $line) {
            $l[] = ' same => n,' . $line;
        }
        $l[] = ' same => n,Hangup()';

        return implode("\n", $l) . "\n";
    }

    private static function streamUrl(string $tid, string $flowId): string
    {
        return self::LOCAL . '/stream?tenant=' . $tid . '&flow=' . $flowId
            . '&call_id=${URIENCODE(${CHANNEL(linkedid)})}&from=${URIENCODE(${CALLERID(num)})}&to=${URIENCODE(${CALLERID(dnid)})}';
    }

    /**
     * Request options for asking this server. Headers add up on a channel, so the key header is
     * set only once per call (a call can pass through several Connect steps).
     *
     * @return list<string>
     */
    private static function curlOptions(string $key, int $timeout): array
    {
        return [
            'Set(CURLOPT(ssl_verifypeer)=0)',
            'Set(CURLOPT(ssl_verifyhost)=0)',
            'Set(CURLOPT(conntimeout)=2)',
            'Set(CURLOPT(httptimeout)=' . max(2, $timeout) . ')',
            'ExecIf($["${CX_LOCAL}" = ""]?Set(CURLOPT(httpheader)=X-Captain-Local: ' . $key . '))',
            'Set(CX_LOCAL=1)',
        ];
    }

    private static function safe(string $s): string
    {
        return preg_replace('/[^A-Za-z0-9 _.-]/', '', $s) ?? '';
    }
}
