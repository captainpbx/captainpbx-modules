<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Sounds\Config;

use CaptainPbx\Modules\Sounds\Service\AnnouncementsService;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Dialplan\CallStepUserEvent;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;

final class AnnouncementDialplanProvider implements DialplanProvider
{
    public function __construct(
        private readonly AnnouncementsService $service,
        private readonly DestinationRegistry $destinations,
        private readonly PromptLookup $prompts,
    ) {
    }

    public function fragments(): array
    {
        $out = [];
        foreach ($this->service->compileSets() as $set) {
            foreach ($set['rows'] as $row) {
                if (empty($row['enabled'])) {
                    continue;
                }
                $id = (string) $row['id'];
                $ctxName = EndpointName::announcement($set['tenant_slug'], $id);
                $path = $this->prompts->playbackPath($set['context'], (string) $row['prompt_id']);
                $body = '[' . $ctxName . "]\n";
                $body .= 'exten => s,1,NoOp(CaptainPBX announcement ' . $this->safe((string) $row['name']) . ")\n";
                $body .= ' same => n,' . CallStepUserEvent::app('announcement', $set['tenant_slug'], (string) $row['name']) . "\n";
                if (empty($row['no_answer'])) {
                    $body .= " same => n,Answer()\n";
                }
                if ($path === null) {
                    $body .= " same => n,Playback(silence/1)\n";
                } elseif (!empty($row['allow_skip'])) {
                    $body .= ' same => n,Background(' . $this->safePath($path) . ")\n";
                } else {
                    $body .= ' same => n,Playback(' . $this->safePath($path) . ")\n";
                }
                if (!empty($row['return_to_ivr'])) {
                    $body .= " same => n,GotoIf(\$[\"\${CAPTAIN_IVR_RETURN}\" != \"\"]?\${CAPTAIN_IVR_RETURN})\n";
                }
                $ref = new DestinationRef(
                    (string) $row['destination_type'],
                    $row['destination_id'] ? (string) $row['destination_id'] : null,
                    $row['destination_arg'] ? (string) $row['destination_arg'] : null,
                );
                foreach ($this->destinations->compileOrHangup($set['context'], $ref) as $app) {
                    $body .= ' same => n,' . $app . "\n";
                }
                $out[] = new DialplanFragment($ctxName, $body, 'announcements');
            }
        }

        return $out;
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
