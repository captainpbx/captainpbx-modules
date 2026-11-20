<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainCode\Config;

use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Telephony\ExtensionLookup;
use CaptainPbx\Modules\CaptainCode\Service\CodeAudio;
use CaptainPbx\Modules\CaptainCode\Service\CodeService;
use CaptainPbx\Modules\CaptainCode\Service\CodeSettings;

/**
 * Builds one tenant's Captain Code dialplan. Everything a code needs runs inside Asterisk, so a code
 * still goes out when the web app, database or event service is down:
 *
 *   cc-{slug}          dialed numbers (included first in the tenant's internal dialing)
 *   cc-{slug}-fire     starts everything for one code at once, then returns
 *   cc-{slug}-run/-say overhead: Page() to the page groups / the announcement loop that feeds it
 *   cc-{slug}-act      one page-group leg (runs the page group's own dialplan)
 *   cc-{slug}-co       one call-out (ring group, extension or phone number) with retries
 *   cc-{slug}-ask      keypad menu on whoever answers a call-out (Dial U())
 *   cc-{slug}-api      entry points for the web: activate, repeat, retry, all clear (code id in a variable)
 *
 * The activation is written to AstDB (CC/{slug}/{uid}) before anything is started, and every step is
 * reported with UserEvent(CaptainApp,App: captaincode,…).
 */
final class CodeDialplan
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly CodeService $codes,
        private readonly CodeAudio $audio,
        private readonly CodeSettings $settings,
        private readonly ExtensionLookup $extensions,
    ) {
    }

    public static function context(string $slug, string $part = ''): string
    {
        return 'cc-' . $slug . ($part !== '' ? '-' . $part : '');
    }

    /**
     * Codes in the order their index ("n") is given in the dialplan.
     *
     * @return list<array<string, mixed>>
     */
    public function orderedCodes(TenantContext $ctx): array
    {
        return $this->factory->tenant('captaincode_codes', $ctx, true)->filter([], 'id');
    }

    /**
     * Page targets and call-out targets for a code, each with its reference (p0, p1 … / c0, c1 …) as
     * used in the dialplan and in incident actions.
     *
     * @return array{pages: list<array<string, mixed>>, callouts: list<array<string, mixed>>}
     */
    public function plan(TenantContext $ctx, array $code): array
    {
        $pages = [];
        $callouts = [];
        foreach ($this->codes->targets($ctx, (string) $code['id']) as $t) {
            $r = $this->codes->resolveTarget($ctx, $t);
            if ($r === null) {
                continue;
            }
            if ((string) $t['kind'] === 'page') {
                $pages[] = $t + ['ref' => 'p' . count($pages), 'resolved' => $r];
            } else {
                $callouts[] = $t + ['ref' => 'c' . count($callouts), 'resolved' => $r];
            }
        }

        return ['pages' => $pages, 'callouts' => $callouts];
    }

    public function build(TenantContext $ctx, string $slug): string
    {
        $tid = (string) $ctx->tenantId();
        $codes = $this->orderedCodes($ctx);
        $settings = $this->settings->get($ctx);
        $testExt = (string) ($settings['test_extension'] ?? '');
        $locations = $this->factory->tenant('captaincode_locations', $ctx)->filter([['enabled', '=', 1]], 'number');

        $entry = '[' . self::context($slug) . "]\n";
        $fire = '[' . self::context($slug, 'fire') . "]\n";
        $run = '[' . self::context($slug, 'run') . "]\n";
        $say = '[' . self::context($slug, 'say') . "]\n";
        $act = '[' . self::context($slug, 'act') . "]\n";
        $co = '[' . self::context($slug, 'co') . "]\n";
        $msg = '[' . self::context($slug, 'msg') . "]\n";
        $allow = '[' . self::context($slug, 'allow') . "]\n";
        $api = '[' . self::context($slug, 'api') . "]\n";
        $apiWeb = "exten => web,1,NoOp(Captain Code web activation)\n same => n,Set(CHANNEL(accountcode)=" . $tid . ")\n";
        $apiRepeat = "exten => repeat,1,NoOp(Captain Code repeat announcement)\n";
        $apiRetry = "exten => retry,1,NoOp(Captain Code retry)\n";
        $apiClear = "exten => allclear,1,NoOp(Captain Code all clear)\n";

        foreach ($codes as $n => $code) {
            $cid = (string) $code['id'];
            $live = (bool) $code['live'];
            $prio = (string) $code['priority'];
            $plan = $this->plan($ctx, $code);
            $short = $this->safe((string) $code['short_name'], 24);
            $num = (string) $code['dial_number'];
            if (preg_match('/^[0-9]{2,8}$/', $num) !== 1) {
                continue;
            }
            $ev = fn (string $stage, string $extra = ''): string => $this->event($tid, $stage, 'Code: ' . $cid . ($extra !== '' ? ',' . $extra : ''));

            // ---- dialed number ----
            $e = 'exten => ' . $num . ',1,NoOp(Captain Code ' . $short . ")\n";
            if ($prio !== 'information') {
                $e .= " same => n,Set(__CAPTAIN_PRIORITY=emergency)\n";
            }
            $e .= ' same => n,Gosub(tenant-' . $slug . "-guard,s,1)\n";
            $e .= " same => n,Set(CC_UID=\${FILTER(0123456789,\${UNIQUEID})})\n";
            $e .= " same => n,Set(CC_LOC=)\n same => n,Set(CC_TEST=0)\n";
            $e .= " same => n,Answer()\n";
            if (!(bool) $code['enabled'] || (!$live && $testExt === '')) {
                $reason = !(bool) $code['enabled'] ? 'disabled' : 'testing';
                $e .= ' same => n,' . $ev('refused', 'Uid: ${CC_UID},Ext: ${CAPTAIN_EXTEN},Reason: ' . $reason) . "\n";
                $e .= ' same => n,Playback(' . $this->audio->phrase($ctx, 'disabled', $code) . ")\n";
                $e .= " same => n,Hangup()\n";
                $entry .= $e;
                continue;
            }
            if (!$live) {
                $e .= " same => n,Set(CC_TEST=1)\n";
            }
            if ((string) $code['allow_mode'] === 'list') {
                $e .= ' same => n,Gosub(' . self::context($slug, 'allow') . ',' . $n . ",1)\n";
                $e .= ' same => n,GotoIf($["${CC_OK}" = "1"]?allowed' . ")\n";
                $e .= ' same => n,' . $ev('refused', 'Uid: ${CC_UID},Ext: ${CAPTAIN_EXTEN},Reason: not_allowed') . "\n";
                $e .= ' same => n,Playback(' . $this->audio->phrase($ctx, 'refused', $code) . ")\n";
                $e .= " same => n,Hangup()\n";
                $e .= " same => n(allowed),NoOp()\n";
                $allow .= $this->allowList($ctx, $n, $code);
            }
            if ((bool) $code['ask_confirm']) {
                $ck = (string) $code['confirm_key'];
                $xk = (string) $code['cancel_key'];
                $e .= " same => n,Set(CC_TRY=0)\n";
                $e .= ' same => n(confirm),Read(CC_KEY,' . $this->audio->phrase($ctx, 'confirm', $code) . ",1,,1,8)\n";
                $e .= ' same => n,GotoIf($["${CC_KEY}" = "' . $ck . '"]?confirmed)' . "\n";
                $e .= ' same => n,GotoIf($["${CC_KEY}" = "' . $xk . '"]?cancelled)' . "\n";
                $e .= " same => n,Set(CC_TRY=\$[\${CC_TRY} + 1])\n";
                $e .= ' same => n,GotoIf($[${CC_TRY} < 2]?confirm)' . "\n";
                $e .= ' same => n(cancelled),' . $ev('cancelled', 'Uid: ${CC_UID},Ext: ${CAPTAIN_EXTEN},Key: ${CC_KEY}') . "\n";
                $e .= ' same => n,Playback(' . $this->audio->phrase($ctx, 'cancelled', $code) . ")\n";
                $e .= " same => n,Hangup()\n";
                $e .= " same => n(confirmed),NoOp()\n";
            }
            if ((string) $code['ask_location'] !== 'off') {
                $attempts = max(1, (int) $code['location_attempts']);
                $e .= " same => n,Set(CC_TRY=0)\n";
                $e .= ' same => n(loc),Read(CC_LOC,' . $this->audio->phrase($ctx, 'location', $code) . ",8,,1,10)\n";
                $e .= " same => n,Set(CC_LOC=\${FILTER(0123456789,\${CC_LOC})})\n";
                $e .= ' same => n,GotoIf(${DIALPLAN_EXISTS(' . self::context($slug, 'loc') . ',${CC_LOC},1)}?locok)' . "\n";
                $e .= " same => n,Set(CC_TRY=\$[\${CC_TRY} + 1])\n";
                if ((string) $code['ask_location'] === 'optional') {
                    $e .= ' same => n,GotoIf($["${CC_LOC}" = ""]?locok)' . "\n";
                }
                $e .= ' same => n,' . $ev('location_invalid', 'Uid: ${CC_UID},Ext: ${CAPTAIN_EXTEN},Loc: ${CC_LOC},Try: ${CC_TRY}') . "\n";
                $e .= ' same => n,GotoIf($[${CC_TRY} >= ' . $attempts . ']?locok)' . "\n";
                $e .= ' same => n,Playback(' . $this->audio->phrase($ctx, 'invalid_location', $code) . ")\n";
                $e .= " same => n,Goto(loc)\n";
                $e .= " same => n(locok),NoOp()\n";
            }
            $e .= ' same => n,Set(DB(CC/' . $slug . '/${CC_UID})=' . $cid . '|${CAPTAIN_EXTEN}|${CC_LOC}|${EPOCH}|phone|${CC_TEST}|)' . "\n";
            $e .= ' same => n,Gosub(' . self::context($slug, 'fire') . ',' . $n . ',1(${CC_UID},${CC_LOC},${CC_TEST},${CAPTAIN_EXTEN},phone,))' . "\n";
            $e .= ' same => n,GotoIf($["${CC_JOINED}" = "1"]?joined)' . "\n";
            $e .= ' same => n,Playback(' . $this->audio->phrase($ctx, 'activated', $code) . ")\n";
            $e .= " same => n,Hangup()\n";
            $e .= ' same => n(joined),Playback(' . $this->audio->phrase($ctx, 'already_active', $code) . ")\n";
            $e .= " same => n,Hangup()\n";
            $entry .= $e;

            // ---- fire: start overhead and every call-out at once ----
            $f = 'exten => ' . $n . ",1,NoOp(Captain Code fire " . $short . ")\n";
            $f .= " same => n,Set(CC_U=\${ARG1})\n same => n,Set(CC_L=\${ARG2})\n same => n,Set(CC_T=\${ARG3})\n same => n,Set(CC_JOINED=0)\n";
            $f .= ' same => n,Set(CC_ACT=${DB(CCA/' . $slug . '/' . $cid . ')})' . "\n";
            $f .= ' same => n,Set(CC_JOIN=)' . "\n";
            $f .= ' same => n,GotoIf($["${CC_ACT}" = ""]?fresh)' . "\n";
            $f .= ' same => n,GotoIf($[${EPOCH} - ${CUT(CC_ACT,-,1)} > 21600]?fresh)' . "\n";
            $f .= ' same => n,Set(CC_JOIN=${CUT(CC_ACT,-,2)})' . "\n";
            $f .= " same => n(fresh),NoOp()\n";
            $f .= ' same => n,' . $ev('activated', 'Uid: ${CC_U},Ext: ${ARG4},Loc: ${CC_L},Method: ${ARG5},User: ${ARG6},Test: ${CC_T},Join: ${CC_JOIN}') . "\n";
            $policy = (string) $code['duplicate_policy'];
            if ($policy !== 'new') {
                $f .= ' same => n,GotoIf($["${CC_JOIN}" = ""]?start)' . "\n";
                $f .= " same => n,Set(CC_JOINED=1)\n";
                $f .= " same => n,Set(CC_U=\${CC_JOIN})\n";
                if ($policy === 'join_notify') {
                    $f .= " same => n,Return()\n";
                }
            }
            $f .= ' same => n(start),GotoIf($["${CC_JOINED}" = "1"]?go)' . "\n";
            $f .= ' same => n,Set(DB(CCA/' . $slug . '/' . $cid . ')=${EPOCH}-${CC_U})' . "\n";
            $f .= " same => n(go),GotoIf(\$[\"\${CC_T}\" = \"1\"]?test)\n";
            $rest = '${CC_U}*${CC_L}';
            if ($plan['pages'] !== []) {
                $f .= ' same => n,Originate(Local/o' . $n . '*' . $rest . '@' . self::context($slug, 'run') . ',exten,' . self::context($slug, 'say') . ',o' . $n . '*' . $rest . ',1,30,a)' . "\n";
            }
            foreach ($plan['callouts'] as $k => $t) {
                $wait = ((int) $t['retries'] + 1) * ((int) $t['ring_time'] + (int) $t['retry_gap']) + 60;
                $f .= ' same => n,Originate(Local/c' . $n . 'k' . $k . '*' . $rest . '@' . self::context($slug, 'co') . ',exten,' . self::context($slug, 'sink') . ',s,1,' . $wait . ',a)' . "\n";
            }
            $f .= " same => n,Return()\n";
            if ($testExt !== '') {
                $f .= ' same => n(test),Originate(Local/c' . $n . 't*' . $rest . '@' . self::context($slug, 'co') . ',exten,' . self::context($slug, 'sink') . ',s,1,180,a)' . "\n";
            } else {
                $f .= " same => n(test),NoOp(No test phone set)\n";
            }
            $f .= " same => n,Return()\n";
            $fire .= $f;

            // ---- overhead ----
            if ($plan['pages'] !== []) {
                $legs = [];
                foreach ($plan['pages'] as $k => $t) {
                    $legs[] = 'Local/p' . $n . 'k' . $k . '*${CC_U}*${CC_L}@' . self::context($slug, 'act');
                    $act .= $this->pageLeg($tid, $slug, $n, $k, $cid, $t);
                    $run .= 'exten => _q' . $n . 'k' . $k . "*.,1,NoOp(Captain Code single page)\n";
                    $run .= $this->runHeader($tid);
                    $run .= ' same => n,Page(Local/p' . $n . 'k' . $k . '*${CC_U}*${CC_L}@' . self::context($slug, 'act') . ",qi,60)\n same => n,Hangup()\n";
                    $say .= 'exten => _q' . $n . 'k' . $k . "*.,1,Goto(" . self::context($slug, 'say') . ',o' . $n . '*${CUT(EXTEN,*,2)}*${CUT(EXTEN,*,3)},1)' . "\n";
                }
                $run .= 'exten => _o' . $n . "*.,1,NoOp(Captain Code overhead " . $short . ")\n";
                $run .= $this->runHeader($tid);
                $run .= ' same => n,Page(' . implode('&', $legs) . ",qi,60)\n same => n,Hangup()\n";
                $run .= 'exten => _a' . $n . "*.,1,NoOp(Captain Code all clear " . $short . ")\n";
                $run .= $this->runHeader($tid);
                $run .= ' same => n,Page(' . implode('&', $legs) . ",qi,60)\n same => n,Hangup()\n";
            }
            $say .= $this->sayLoop($ctx, $tid, $slug, $n, $cid, $code, 'o');
            $say .= $this->sayLoop($ctx, $tid, $slug, $n, $cid, $code, 'a');
            $msg .= $this->message($ctx, $slug, $n, $code, 'message', 'm');
            $msg .= $this->message($ctx, $slug, $n, $code, 'allclear', 'a');

            // ---- call-outs ----
            foreach ($plan['callouts'] as $k => $t) {
                $co .= $this->callout($ctx, $tid, $slug, $n, 'k' . $k, $cid, $code, $t);
            }
            if ($testExt !== '') {
                $co .= $this->callout($ctx, $tid, $slug, $n, 't', $cid, $code, [
                    'kind' => 'extension', 'ref' => 'test', 'ring_time' => 30, 'retries' => 0, 'retry_gap' => 10,
                    'resolved' => ['name' => 'Test phone ' . $testExt, 'number' => $testExt, 'context' => 'tenant-' . $slug . '-extensions'],
                ]);
            }

            // ---- web entry points (code id passed as a variable) ----
            $apiWeb .= ' same => n,GotoIf($["${CC_CODE}" = "' . $cid . '"]?w' . $n . ")\n";
            $apiRepeat .= ' same => n,GotoIf($["${CC_CODE}" = "' . $cid . '"]?r' . $n . ")\n";
            $apiRetry .= ' same => n,GotoIf($["${CC_CODE}" = "' . $cid . '"]?t' . $n . ")\n";
            $apiClear .= ' same => n,GotoIf($["${CC_CODE}" = "' . $cid . '"]?a' . $n . ")\n";
        }

        $apiWeb .= " same => n,Hangup()\n";
        $apiRepeat .= " same => n,Hangup()\n";
        $apiRetry .= " same => n,Hangup()\n";
        $apiClear .= " same => n,Hangup()\n";
        foreach ($codes as $n => $code) {
            $cid = (string) $code['id'];
            $plan = $this->plan($ctx, $code);
            if (!(bool) $code['enabled']) {
                continue;
            }
            $prio = (string) $code['priority'] !== 'information' ? " same => n,Set(__CAPTAIN_PRIORITY=emergency)\n" : '';
            $apiWeb .= ' same => n(w' . $n . "),NoOp()\n" . $prio;
            $apiWeb .= ' same => n,Set(DB(CC/' . $slug . '/${CC_UID})=' . $cid . '||${CC_LOC}|${EPOCH}|${CC_METHOD}|${CC_TEST}|${CC_USER})' . "\n";
            $apiWeb .= ' same => n,Gosub(' . self::context($slug, 'fire') . ',' . $n . ',1(${CC_UID},${CC_LOC},${CC_TEST},,${CC_METHOD},${CC_USER}))' . "\n";
            $apiWeb .= " same => n,Hangup()\n";
            $apiRepeat .= ' same => n(r' . $n . ')' . ($plan['pages'] !== []
                ? ',Originate(Local/o' . $n . '*${CC_UID}*${CC_LOC}@' . self::context($slug, 'run') . ',exten,' . self::context($slug, 'say') . ',o' . $n . '*${CC_UID}*${CC_LOC},1,30,a)'
                : ',NoOp(No page groups)') . "\n same => n,Hangup()\n";
            $apiRetry .= ' same => n(t' . $n . "),NoOp()\n";
            foreach ($plan['pages'] as $k => $t) {
                $apiRetry .= ' same => n,ExecIf($["${CC_REF}" = "p' . $k . '"]?Originate(Local/q' . $n . 'k' . $k . '*${CC_UID}*${CC_LOC}@' . self::context($slug, 'run') . ',exten,' . self::context($slug, 'say') . ',q' . $n . 'k' . $k . '*${CC_UID}*${CC_LOC},1,30,a))' . "\n";
            }
            foreach ($plan['callouts'] as $k => $t) {
                $wait = ((int) $t['retries'] + 1) * ((int) $t['ring_time'] + (int) $t['retry_gap']) + 60;
                $apiRetry .= ' same => n,ExecIf($["${CC_REF}" = "c' . $k . '"]?Originate(Local/c' . $n . 'k' . $k . '*${CC_UID}*${CC_LOC}@' . self::context($slug, 'co') . ',exten,' . self::context($slug, 'sink') . ',s,1,' . $wait . ',a))' . "\n";
            }
            $apiRetry .= " same => n,Hangup()\n";
            $apiClear .= ' same => n(a' . $n . ')' . ($plan['pages'] !== [] && (bool) $code['allclear_enabled']
                ? ',Originate(Local/a' . $n . '*${CC_UID}*${CC_LOC}@' . self::context($slug, 'run') . ',exten,' . self::context($slug, 'say') . ',a' . $n . '*${CC_UID}*${CC_LOC},1,30,a)'
                : ',NoOp(No all-clear announcement)') . "\n same => n,Hangup()\n";
        }
        $api .= $apiWeb . $apiRepeat . $apiRetry . $apiClear;

        $out = $entry . "\n" . $fire . "\n" . $run . "\n" . $say . "\n" . $act . "\n" . $co . "\n" . $msg . "\n" . $allow . "\n" . $api . "\n";
        $out .= $this->ask($ctx, $tid, $slug, $codes);
        $out .= $this->hangupHandler($tid, $slug);
        $out .= $this->locations($ctx, $slug, $locations);
        $out .= '[' . self::context($slug, 'sink') . "]\nexten => s,1,Hangup()\n\n";

        return $out;
    }

    private function runHeader(string $tid): string
    {
        return ' same => n,Set(CC_U=${CUT(EXTEN,*,2)})' . "\n"
            . ' same => n,Set(CC_L=${CUT(EXTEN,*,3)})' . "\n"
            . " same => n,Set(__CAPTAIN_PRIORITY=emergency)\n"
            . ' same => n,Set(CHANNEL(accountcode)=' . $tid . ")\n"
            . " same => n,Answer()\n";
    }

    /** One leg of the overhead page: reports start/end, then runs the page group's own dialplan. */
    private function pageLeg(string $tid, string $slug, int $n, int $k, string $cid, array $t): string
    {
        $r = $t['resolved'];
        $b = 'exten => _p' . $n . 'k' . $k . "*.,1,NoOp(Captain Code page leg)\n";
        $b .= ' same => n,Set(CC_U=${CUT(EXTEN,*,2)})' . "\n";
        $b .= " same => n,Set(__CAPTAIN_PRIORITY=emergency)\n";
        $b .= ' same => n,' . $this->event($tid, 'target', 'Code: ' . $cid . ',Uid: ${CC_U},Ref: p' . $k . ',State: started') . "\n";
        $b .= ' same => n,Set(CHANNEL(hangup_handler_push)=' . self::context($slug, 'hup') . ',s,1(${CC_U},p' . $k . '))' . "\n";
        $b .= ' same => n,Goto(' . $r['context'] . ',' . $r['number'] . ",1)\n";

        return $b;
    }

    /** One call-out: rings the target (with retries) and runs the keypad menu on whoever answers. */
    private function callout(TenantContext $ctx, string $tid, string $slug, int $n, string $leg, string $cid, array $code, array $t): string
    {
        $r = $t['resolved'];
        $ref = $leg === 't' ? 'test' : 'c' . substr($leg, 1);
        $dialCtx = $r['context'] === 'outbound' ? 'tenant-' . $slug . '-outbound' : $r['context'];
        $number = preg_replace('/[^0-9*#]/', '', (string) $r['number']) ?? '';
        $ring = max(10, (int) $t['ring_time']);
        $retries = max(0, (int) $t['retries']);
        $gap = max(5, (int) $t['retry_gap']);
        $name = $this->safe((string) $code['short_name'], 24);
        $b = 'exten => _c' . $n . $leg . "*.,1,NoOp(Captain Code call-out " . $ref . ")\n";
        $b .= ' same => n,Set(CC_U=${CUT(EXTEN,*,2)})' . "\n";
        $b .= ' same => n,Set(CC_L=${CUT(EXTEN,*,3)})' . "\n";
        $b .= " same => n,Set(__CAPTAIN_PRIORITY=emergency)\n";
        $b .= ' same => n,Set(CHANNEL(accountcode)=' . $tid . ")\n";
        $b .= ' same => n,Set(CALLERID(name)=' . $name . ' ${CC_L})' . "\n";
        $b .= ' same => n,Set(CALLERID(num)=' . (string) $code['dial_number'] . ")\n";
        $b .= ' same => n,' . $this->event($tid, 'target', 'Code: ' . $cid . ',Uid: ${CC_U},Ref: ' . $ref . ',State: started') . "\n";
        $b .= ' same => n,Set(CHANNEL(hangup_handler_push)=' . self::context($slug, 'hup') . ',s,1(${CC_U},' . $ref . '))' . "\n";
        $b .= " same => n,Set(CC_TRY=0)\n";
        $b .= ' same => n(try),GotoIf(${DB_EXISTS(CCS/' . $slug . '/${CC_U})}?stopped)' . "\n";
        $b .= " same => n,Set(CC_TRY=\$[\${CC_TRY} + 1])\n";
        $b .= ' same => n,Dial(Local/' . $number . '@' . $dialCtx . ',' . $ring . ',U(' . self::context($slug, 'ask') . '^' . $n . '^' . $ref . '^${CC_U}^${CC_L}))' . "\n";
        $b .= ' same => n,' . $this->event($tid, 'target', 'Code: ' . $cid . ',Uid: ${CC_U},Ref: ' . $ref . ',State: attempt,Status: ${DIALSTATUS},Try: ${CC_TRY}') . "\n";
        $b .= ' same => n,GotoIf($[${CC_TRY} > ' . $retries . ']?unanswered)' . "\n";
        $b .= ' same => n,Wait(' . $gap . ")\n";
        $b .= " same => n,Goto(try)\n";
        $b .= ' same => n(unanswered),' . $this->event($tid, 'target', 'Code: ' . $cid . ',Uid: ${CC_U},Ref: ' . $ref . ',State: unanswered') . "\n";
        $b .= " same => n,Hangup()\n";
        $b .= ' same => n(stopped),' . $this->event($tid, 'target', 'Code: ' . $cid . ',Uid: ${CC_U},Ref: ' . $ref . ',State: stopped') . "\n";
        $b .= " same => n,Hangup()\n";

        return $b;
    }

    /** Announcement loop that feeds the overhead page ("o") or the all-clear ("a"). */
    private function sayLoop(TenantContext $ctx, string $tid, string $slug, int $n, string $cid, array $code, string $kind): string
    {
        $repeat = $kind === 'a' ? 2 : max(1, min(10, (int) $code['repeat_count']));
        $interval = max(0, min(120, (int) $code['repeat_interval']));
        $b = 'exten => _' . $kind . $n . "*.,1,NoOp(Captain Code announcement)\n";
        $b .= ' same => n,Set(CC_U=${CUT(EXTEN,*,2)})' . "\n";
        $b .= ' same => n,Set(CC_L=${CUT(EXTEN,*,3)})' . "\n";
        $b .= " same => n,Set(CC_I=0)\n same => n,Wait(1)\n";
        if ($kind === 'o') {
            $b .= ' same => n(loop),GotoIf(${DB_EXISTS(CCS/' . $slug . '/${CC_U})}?end)' . "\n";
        } else {
            $b .= " same => n(loop),NoOp()\n";
        }
        if ((bool) $code['tone']) {
            $b .= " same => n,Playback(beep)\n";
        }
        $b .= ' same => n,Gosub(' . self::context($slug, 'msg') . ',' . ($kind === 'a' ? 'a' : 'm') . $n . ',1(${CC_L}))' . "\n";
        $b .= " same => n,Set(CC_I=\$[\${CC_I} + 1])\n";
        $b .= ' same => n,' . $this->event($tid, $kind === 'a' ? 'allclear_played' : 'announced', 'Code: ' . $cid . ',Uid: ${CC_U},Count: ${CC_I}') . "\n";
        $b .= ' same => n,GotoIf($[${CC_I} >= ' . $repeat . ']?end)' . "\n";
        if ($interval > 0) {
            $b .= ' same => n,Wait(' . $interval . ")\n";
        }
        $b .= " same => n,Goto(loop)\n";
        $b .= " same => n(end),Hangup()\n";

        return $b;
    }

    /** The spoken message for code n, with the location and department filled in per call. */
    private function message(TenantContext $ctx, string $slug, int $n, array $code, string $which, string $prefix): string
    {
        $b = 'exten => ' . $prefix . $n . ",1,NoOp()\n";
        foreach ($this->audio->playback($ctx, $code, $which) as $item) {
            if ($item['kind'] === 'file') {
                $b .= ' same => n,Playback(' . $item['file'] . ")\n";
            } elseif ($item['kind'] === 'location') {
                $b .= ' same => n,GosubIf(${DIALPLAN_EXISTS(' . self::context($slug, 'locsay') . ',${ARG1},1)}?' . self::context($slug, 'locsay') . ',${ARG1},1:' . self::context($slug, 'locsay') . ',digits,1(${ARG1}))' . "\n";
            } else {
                $b .= ' same => n,GosubIf(${DIALPLAN_EXISTS(' . self::context($slug, 'dept') . ',${ARG1},1)}?' . self::context($slug, 'dept') . ',${ARG1},1)' . "\n";
            }
        }
        $b .= " same => n,Return()\n";

        return $b;
    }

    /** Keypad menu on whoever answers a call-out (Dial U()). ARG1 code index, ARG2 ref, ARG3 uid, ARG4 location. */
    private function ask(TenantContext $ctx, string $tid, string $slug, array $codes): string
    {
        $b = '[' . self::context($slug, 'ask') . "]\n";
        $b .= "exten => s,1,NoOp(Captain Code responder menu)\n";
        $b .= " same => n,Set(CC_RID=\${FILTER(0123456789,\${UNIQUEID})})\n";
        $b .= " same => n,Set(CC_WHO=\${FILTER(0123456789+,\${CALLERID(num)})}/\${FILTER(0123456789+,\${CONNECTEDLINE(num)})})\n";
        $b .= ' same => n,' . $this->event($tid, 'answered', 'Uid: ${ARG3},Ref: ${ARG2},Who: ${CC_WHO}') . "\n";
        $b .= " same => n,Set(CC_R=0)\n";
        $b .= ' same => n(play),Gosub(' . self::context($slug, 'msg') . ',m${ARG1},1(${ARG4}))' . "\n";
        $respond = $this->audio->phrase($ctx, 'respond');
        $b .= ' same => n,Read(CC_KEY,' . $respond . ",1,,1,8)\n";
        $b .= ' same => n,GotoIf($["${CC_KEY}" = "1"]?responding)' . "\n";
        $b .= ' same => n,GotoIf($["${CC_KEY}" = "2"]?cannot)' . "\n";
        $b .= " same => n,Set(CC_R=\$[\${CC_R} + 1])\n";
        $b .= ' same => n,GotoIf($[${CC_R} < 3]?play)' . "\n";
        $b .= " same => n,Set(CC_KIND=none)\n same => n,Goto(done)\n";
        $b .= " same => n(responding),Set(CC_KIND=responding)\n same => n,Goto(done)\n";
        $b .= " same => n(cannot),Set(CC_KIND=cannot)\n";
        $b .= ' same => n(done),Set(DB(CCR/' . $slug . '/${CC_RID})=${ARG3}|${ARG2}|${CC_KIND}|${CC_WHO}|${EPOCH})' . "\n";
        $b .= ' same => n,' . $this->event($tid, 'response', 'Uid: ${ARG3},Ref: ${ARG2},Kind: ${CC_KIND},Who: ${CC_WHO},Rid: ${CC_RID}') . "\n";
        $b .= ' same => n,ExecIf($["${CC_KIND}" != "none"]?Playback(' . $this->audio->phrase($ctx, 'thanks') . '))' . "\n";
        $b .= " same => n,Set(GOSUB_RESULT=ABORT)\n";
        $b .= " same => n,Return()\n\n";

        return $b;
    }

    private function hangupHandler(string $tid, string $slug): string
    {
        return '[' . self::context($slug, 'hup') . "]\n"
            . 'exten => s,1,' . $this->event($tid, 'target', 'Uid: ${ARG1},Ref: ${ARG2},State: ended,Cause: ${HANGUPCAUSE}') . "\n"
            . " same => n,Return()\n\n";
    }

    /** @param list<array<string, mixed>> $locations */
    private function locations(TenantContext $ctx, string $slug, array $locations): string
    {
        $loc = '[' . self::context($slug, 'loc') . "]\n";
        $locsay = '[' . self::context($slug, 'locsay') . "]\n";
        $dept = '[' . self::context($slug, 'dept') . "]\n";
        foreach ($locations as $l) {
            $num = (string) $l['number'];
            if (preg_match('/^[0-9]{1,8}$/', $num) !== 1) {
                continue;
            }
            $loc .= 'exten => ' . $num . ",1,Return()\n";
            $file = null;
            if (($l['prompt_id'] ?? null) !== null) {
                $file = $this->audio->promptPath($ctx, (string) $l['prompt_id']);
            }
            $file ??= $this->audio->locationClip($ctx, (string) $l['name']);
            $locsay .= 'exten => ' . $num . ',1,' . ($file !== null ? 'Playback(' . $file . ')' : 'SayDigits(' . $num . ')') . "\n same => n,Return()\n";
            $d = trim((string) ($l['department'] ?? ''));
            if ($d !== '') {
                $clip = $this->audio->locationClip($ctx, $d);
                if ($clip !== null) {
                    $dept .= 'exten => ' . $num . ',1,Playback(' . $clip . ")\n same => n,Return()\n";
                }
            }
        }
        $loc .= "exten => s,1,Return()\n";
        $locsay .= "exten => digits,1,GotoIf(\$[\"\${ARG1}\" = \"\"]?done)\n same => n,SayDigits(\${ARG1})\n same => n(done),Return()\n";

        return $loc . "\n" . $locsay . "\n" . $dept . "\n";
    }

    /** Allow list for code n: extensions and team members. Sets CC_OK=1 when the caller is listed. */
    private function allowList(TenantContext $ctx, int $n, array $code): string
    {
        $numbers = [];
        $hints = array_filter($this->extensions->compileHints(), static fn (array $h): bool => (string) $h['tenant_id'] === (string) $ctx->tenantId());
        $byId = [];
        foreach ($hints as $h) {
            $byId[(string) $h['id']] = (string) $h['number'];
        }
        foreach ($this->codes->callers($ctx, (string) $code['id']) as $c) {
            if ((string) $c['kind'] === 'extension' && isset($byId[(string) $c['ref_id']])) {
                $numbers[] = $byId[(string) $c['ref_id']];
            }
            if ((string) $c['kind'] === 'team') {
                try {
                    foreach ($this->factory->tenant('extensions_extensions', $ctx)->where(['team_id' => (string) $c['ref_id']]) as $e) {
                        $numbers[] = (string) $e['number'];
                    }
                } catch (\Throwable) {
                }
            }
        }
        $b = 'exten => ' . $n . ",1,Set(CC_OK=0)\n";
        foreach (array_unique($numbers) as $num) {
            if (preg_match('/^[0-9]{2,8}$/', $num) === 1) {
                $b .= ' same => n,ExecIf($["${CAPTAIN_EXTEN}" = "' . $num . '"]?Set(CC_OK=1))' . "\n";
            }
        }
        $b .= " same => n,Return()\n";

        return $b;
    }

    private function event(string $tid, string $stage, string $extra): string
    {
        return 'UserEvent(CaptainApp,App: captaincode,Stage: ' . $stage . ',Tenant: ' . $tid . ',' . $extra . ')';
    }

    private function safe(string $v, int $max): string
    {
        return mb_substr(trim(preg_replace('/[^A-Za-z0-9 ._-]/', '', $v) ?? ''), 0, $max);
    }
}
