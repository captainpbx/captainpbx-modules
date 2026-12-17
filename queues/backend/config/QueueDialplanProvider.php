<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Dialplan\CallStepUserEvent;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\QueueOverflowUserEvent;
use CaptainPbx\CaptainCore\Dialplan\UnansweredReturn;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\CaptainCore\Media\RecordingDialplan;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;
use CaptainPbx\Modules\Queues\Service\QueueService;

final class QueueDialplanProvider implements DialplanProvider
{
    public function __construct(
        private readonly QueueService $service,
        private readonly DestinationRegistry $destinations,
        private readonly PromptLookup $prompts,
        private readonly RecordingDialplan $recording,
    ) {
    }

    public function fragments(): array
    {
        $out = [];
        foreach ($this->service->compileSets() as $set) {
            $slug = (string) $set['tenant_slug'];
            $ctx = $set['context'];
            $this->recording->ensureDirs($ctx->tenantId());
            $ctxName = EndpointName::queues($slug);
            $body = '[' . $ctxName . "]\n";
            $exits = '';
            $any = false;
            foreach ($set['rows'] as $row) {
                if (empty($row['enabled'])) {
                    continue;
                }
                $ext = (string) $row['number'];
                if (preg_match('/^[0-9]{2,8}$/', $ext) !== 1) {
                    continue;
                }
                $any = true;
                $qname = EndpointName::queueName($slug, $ext);
                $opts = '';
                if (!empty($row['ring_instead'])) {
                    $opts .= 'r';
                }
                $cid = $this->safeCid(isset($row['cid_prefix']) ? (string) $row['cid_prefix'] : '');
                $body .= 'exten => ' . $ext . ',1,NoOp(CaptainPBX queue ' . $this->safe((string) $row['name']) . ")\n";
                $body .= ' same => n,Gosub(' . EndpointName::guard($slug) . ",s,1)\n";
                $body .= ' same => n,' . CallStepUserEvent::app('queue', $slug, (string) $row['name'], $ext) . "\n";
                if ($cid !== '') {
                    // Prefix once only - reorder Redirect re-enters priority 1 and used to stack.
                    $len = strlen($cid);
                    $strip = 'qcid' . $ext . 's';
                    $apply = 'qcid' . $ext . 'a';
                    $ok = 'qcid' . $ext . 'ok';
                    $body .= ' same => n,GotoIf($["${CAPTAIN_QCID}" = "1"]?' . $ok . ')' . "\n";
                    $body .= ' same => n(' . $strip . '),GotoIf($["${CALLERID(name):0:' . $len . '}" != "' . $cid . '"]?' . $apply . ')' . "\n";
                    $body .= ' same => n,Set(CALLERID(name)=${CALLERID(name):' . $len . '})' . "\n";
                    $body .= ' same => n,Goto(' . $strip . ')' . "\n";
                    $body .= ' same => n(' . $apply . '),Set(CALLERID(name)=' . $cid . '${CALLERID(name)})' . "\n";
                    $body .= ' same => n,Set(CAPTAIN_QCID=1)' . "\n";
                    $body .= ' same => n(' . $ok . '),NoOp(CaptainPBX queue cid)' . "\n";
                }
                $recMode = (string) ($row['recording'] ?? 'never');
                $body .= $this->recording->emitForPolicy($ctx->tenantId(), $recMode);
                if ($this->recording->queueRecords($ctx->tenantId(), $recMode)) {
                    $opts .= 'xX';
                }
                if (!empty($row['answer'])) {
                    $body .= " same => n,Answer()\n";
                }
                // Supervisor reorder may set CAPTAIN_QPRIO before Redirect re-entry.
                $body .= ' same => n,ExecIf($["${CAPTAIN_QPRIO}" != ""]?Set(QUEUE_PRIO=${CAPTAIN_QPRIO}))' . "\n";
                $timeout = (int) $row['max_wait'] > 0 ? (string) (int) $row['max_wait'] : '';
                $body .= ' same => n,Queue(' . $qname . ',' . $opts . ',,,' . $timeout . ')' . "\n";
                $body .= ' same => n,GotoIf($["${QUEUESTATUS}" = "FULL"]?qfull)' . "\n";
                $body .= ' same => n,GotoIf($["${QUEUESTATUS}" = "JOINEMPTY" | "${QUEUESTATUS}" = "LEAVEEMPTY" | "${QUEUESTATUS}" = "JOINUNAVAIL" | "${QUEUESTATUS}" = "LEAVEUNAVAIL"]?qempty)' . "\n";
                $body .= ' same => n,GotoIf($["${QUEUESTATUS}" = "TIMEOUT"]?qtimeout)' . "\n";
                $body .= " same => n,Hangup()\n";
                $body .= $this->exitLabel($ctx, $row, 'qfull', 'full', $slug, $qname);
                $body .= $this->exitLabel($ctx, $row, 'qempty', 'empty', $slug, $qname);
                $body .= $this->exitLabel($ctx, $row, 'qtimeout', 'timeout', $slug, $qname);
                if (!empty($row['agent_announce_prompt_id']) && is_string($row['agent_announce_prompt_id'])) {
                    $path = $this->prompts->playbackPath($ctx, $row['agent_announce_prompt_id']);
                    if ($path !== null) {
                        $exits .= '[' . $ctxName . '-w' . $ext . "]\n";
                        $exits .= 'exten => s,1,Playback(' . str_replace(["\n", "\r", ';'], '', $path) . ')' . "\n";
                        $exits .= " same => n,Return()\n";
                    }
                }
                if (!empty($row['exit_key'])) {
                    $key = (string) $row['exit_key'];
                    $exits .= '[' . $ctxName . '-x' . $ext . "]\n";
                    $exits .= 'exten => ' . $key . ',1,NoOp(CaptainPBX queue exit key)' . "\n";
                    $exits .= ' same => n,' . QueueOverflowUserEvent::app('key', $slug, $qname) . "\n";
                    foreach ($this->apps($ctx, $row, 'key') as $app) {
                        $exits .= ' same => n,' . $app . "\n";
                    }
                    $exits .= " same => n,Hangup()\n";
                }
            }
            if (!$any) {
                $body .= "; no queues\n";
            }
            $out[] = new DialplanFragment($ctxName, $body . $exits, 'queues');
            $out[] = $this->assignFragment($slug);
        }

        return $out;
    }

    private function assignFragment(string $slug): DialplanFragment
    {
        $name = EndpointName::queueAssign($slug);
        $agent = EndpointName::queueAgent($slug);
        $body = '[' . $name . "]\n";
        $body .= 'exten => _X.,1,NoOp(CaptainPBX queue assign ${EXTEN})' . "\n";
        $body .= ' same => n,Dial(Local/${EXTEN}@' . $agent . '/n,60,tTWw)' . "\n";
        $body .= " same => n,Hangup()\n";

        return new DialplanFragment($name, $body, 'queues');
    }

    /** @param array<string, mixed> $row */
    private function exitLabel(mixed $ctx, array $row, string $label, string $which, string $slug, string $qname): string
    {
        $body = ' same => n(' . $label . '),NoOp(CaptainPBX queue ' . $which . ")\n";
        $body .= ' same => n,' . QueueOverflowUserEvent::app($which, $slug, $qname) . "\n";
        foreach (UnansweredReturn::before($this->apps($ctx, $row, $which)) as $app) {
            $body .= ' same => n,' . $app . "\n";
        }
        $body .= " same => n,Hangup()\n";

        return $body;
    }

    /**
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private function apps(mixed $ctx, array $row, string $which): array
    {
        $ref = new DestinationRef(
            (string) ($row['dest_' . $which . '_type'] ?? 'hangup'),
            isset($row['dest_' . $which . '_id']) && is_string($row['dest_' . $which . '_id']) ? $row['dest_' . $which . '_id'] : null,
            isset($row['dest_' . $which . '_arg']) && is_string($row['dest_' . $which . '_arg']) ? $row['dest_' . $which . '_arg'] : null,
        );

        return $this->destinations->compileOrHangup($ctx, $ref);
    }

    private function safe(string $value): string
    {
        return str_replace(["\n", "\r", '(', ')'], ' ', $value);
    }

    private function safeCid(string $value): string
    {
        return preg_replace('/[^A-Za-z0-9 ._+-]/', '', $value) ?? '';
    }
}
