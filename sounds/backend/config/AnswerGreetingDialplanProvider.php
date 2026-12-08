<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Config;

use CaptainPbx\Modules\Sounds\Service\AnswerGreetingMatcher;
use CaptainPbx\Modules\Sounds\Service\AnswerGreetingService;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;

final class AnswerGreetingDialplanProvider implements DialplanProvider
{
    public function __construct(
        private readonly AnswerGreetingService $service,
    ) {
    }

    public function fragments(): array
    {
        $out = [];
        foreach ($this->service->compileSets() as $set) {
            $slug = (string) $set['tenant_slug'];
            $pick = EndpointName::answerGreetPick($slug);
            $greet = EndpointName::answerGreet($slug);
            $out[] = new DialplanFragment($pick, $this->compilePick($pick, $set['desks']), 'sounds');
            $out[] = new DialplanFragment($greet, $this->compileGreet($greet, (string) $set['tenant_id']), 'sounds');
        }
        foreach ($this->service->compileAgentPicks() as $set) {
            $ctx = EndpointName::answerGreetAgent((string) $set['tenant_slug']);
            $out[] = new DialplanFragment($ctx, $this->compileAgent($ctx, $set['prompts']), 'sounds');
        }

        return $out;
    }

    /**
     * @param array<string, array{out: string, in: string, pause_out: int, pause_in: int}> $desks
     */
    private function compilePick(string $ctx, array $desks): string
    {
        $body = '[' . $ctx . "]\n";
        foreach ($desks as $number => $row) {
            if (!preg_match('/^[0-9]{2,8}$/', (string) $number)) {
                continue;
            }
            $body .= 'exten => ' . $number . ',1,Set(__CAPTAIN_GREET_OUT=' . $this->safePath($row['out']) . ")\n";
            $body .= ' same => n,Set(__CAPTAIN_GREET_IN=' . $this->safePath($row['in']) . ")\n";
            $body .= ' same => n,Set(__CAPTAIN_GREET_PAUSE_OUT=' . AnswerGreetingMatcher::pauseSeconds($row['pause_out']) . ")\n";
            $body .= ' same => n,Set(__CAPTAIN_GREET_PAUSE_IN=' . AnswerGreetingMatcher::pauseSeconds($row['pause_in']) . ")\n";
            $body .= " same => n,Return()\n";
        }

        return $body;
    }

    private function compileGreet(string $ctx, string $tenantId): string
    {
        $body = '[' . $ctx . "]\n";
        $body .= "exten => s,1,NoOp(CaptainPBX answer greeting \${ARG1})\n";
        $body .= ' same => n,GotoIf($["${CAPTAIN_PRIORITY}" = "emergency"]?out)' . "\n";
        $body .= ' same => n,GotoIf($["${MASTER_CHANNEL(CAPTAIN_GREETED)}" = "1"]?out)' . "\n";
        $body .= ' same => n,Set(CAPTAIN_GREET_FILE=${IF($["${ARG1}" = "in"]?${CAPTAIN_GREET_IN}:${CAPTAIN_GREET_OUT})})' . "\n";
        $body .= ' same => n,GotoIf($["${CAPTAIN_GREET_FILE}" = ""]?out)' . "\n";
        $body .= " same => n,Set(MASTER_CHANNEL(CAPTAIN_GREETED)=1)\n";
        $body .= ' same => n,Set(CAPTAIN_GREET_PAUSE=${IF($["${ARG1}" = "in"]?${CAPTAIN_GREET_PAUSE_IN}:${CAPTAIN_GREET_PAUSE_OUT})})' . "\n";
        $body .= ' same => n,ExecIf($["${CAPTAIN_GREET_PAUSE}" != "0" & "${CAPTAIN_GREET_PAUSE}" != ""]?Wait(${CAPTAIN_GREET_PAUSE}))' . "\n";
        $body .= " same => n,Playback(\${CAPTAIN_GREET_FILE})\n";
        $body .= ' same => n,GotoIf($["${PLAYBACKSTATUS}" != "FAILED"]?out)' . "\n";
        $body .= ' same => n,UserEvent(CaptainGreeting,Tenant: ' . $this->safe($tenantId) . ',State: FAILED,Kind: ${ARG1},Linkedid: ${CHANNEL(linkedid)})' . "\n";
        $body .= " same => n(out),Return()\n";

        return $body;
    }

    /** @param array<string, string> $prompts */
    private function compileAgent(string $ctx, array $prompts): string
    {
        $body = '[' . $ctx . "]\n";
        foreach ($prompts as $id => $path) {
            $safeId = $this->safe((string) $id);
            $safePath = $this->safePath($path);
            $body .= 'exten => ' . $safeId . ',1,Set(__CAPTAIN_GREET_OUT=' . $safePath . ")\n";
            $body .= ' same => n,Set(__CAPTAIN_GREET_IN=' . $safePath . ")\n";
            $body .= " same => n,Set(__CAPTAIN_GREET_PAUSE_OUT=0.5)\n";
            $body .= " same => n,Set(__CAPTAIN_GREET_PAUSE_IN=0.5)\n";
            $body .= " same => n,Return()\n";
        }

        return $body;
    }

    private function safe(string $value): string
    {
        return str_replace(["\r", "\n", ')', ','], '', $value);
    }

    private function safePath(string $path): string
    {
        return str_replace(["\r", "\n", ')', ',', ' '], '', $path);
    }
}
