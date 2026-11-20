<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Queues\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Config\ConfigFragment;
use CaptainPbx\CaptainCore\Config\ConfigProvider;
use CaptainPbx\CaptainCore\Telephony\MohClassLookup;
use CaptainPbx\CaptainCore\Telephony\PromptLookup;
use CaptainPbx\Modules\Queues\Service\QueueService;

/**
 * Generates queues_captain.conf and queuerules_captain.conf.
 * Overlay queues.conf tryincludes this file. PHP never writes /etc/asterisk.
 */
final class QueuesConfigProvider implements ConfigProvider
{
    public function __construct(
        private readonly QueueService $service,
        private readonly MohClassLookup $moh,
        private readonly PromptLookup $prompts,
    ) {
    }

    public function fragments(): array
    {
        $queues = "; CaptainPBX generated queues — do not edit\n\n";
        $rules = "; CaptainPBX generated queue rules — do not edit\n\n";
        $any = false;
        foreach ($this->service->compileSets() as $set) {
            $slug = (string) $set['tenant_slug'];
            $ctx = $set['context'];
            foreach ($set['rows'] as $row) {
                if (empty($row['enabled'])) {
                    continue;
                }
                $number = (string) $row['number'];
                if (preg_match('/^[0-9]{2,8}$/', $number) !== 1) {
                    continue;
                }
                $any = true;
                $name = EndpointName::queueName($slug, $number);
                $queues .= '[' . $name . "]\n";
                $queues .= 'strategy=' . $this->token((string) $row['strategy']) . "\n";
                $queues .= 'weight=' . (int) $row['weight'] . "\n";
                $queues .= 'ringinuse=' . (!empty($row['ringinuse']) ? 'yes' : 'no') . "\n";
                $queues .= 'retry=' . (int) $row['retry'] . "\n";
                $queues .= 'timeout=' . (int) $row['timeout'] . "\n";
                $queues .= 'timeoutrestart=' . (!empty($row['timeoutrestart']) ? 'yes' : 'no') . "\n";
                $queues .= 'wrapuptime=' . (int) $row['wrapuptime'] . "\n";
                $queues .= 'memberdelay=' . (int) $row['memberdelay'] . "\n";
                $queues .= 'maxlen=' . (int) $row['maxlen'] . "\n";
                $queues .= 'joinempty=' . $this->token((string) $row['joinempty']) . "\n";
                $queues .= 'leavewhenempty=' . $this->token((string) $row['leavewhenempty']) . "\n";
                $queues .= 'servicelevel=' . (int) $row['servicelevel'] . "\n";
                $queues .= 'reportholdtime=' . (!empty($row['reportholdtime']) ? 'yes' : 'no') . "\n";
                $queues .= 'setinterfacevar=yes' . "\n";
                $queues .= 'setqueuevar=yes' . "\n";
                $queues .= 'setqueueentryvar=yes' . "\n";
                $queues .= 'eventwhencalled=yes' . "\n";
                $queues .= 'eventmemberstatus=yes' . "\n";
                $queues .= 'autopause=' . $this->token((string) $row['autopause']) . "\n";
                $queues .= 'autopausebusy=' . (!empty($row['autopausebusy']) ? 'yes' : 'no') . "\n";
                $queues .= 'autopauseunavail=' . (!empty($row['autopauseunavail']) ? 'yes' : 'no') . "\n";
                $queues .= 'autopausedelay=' . (int) $row['autopausedelay'] . "\n";
                $queues .= 'penaltymemberslimit=' . (int) $row['penaltymemberslimit'] . "\n";
                $queues .= 'announce-frequency=' . (int) $row['announce_frequency'] . "\n";
                $queues .= 'min-announce-frequency=' . (int) ($row['min_announce_frequency'] ?? 15) . "\n";
                $queues .= 'announce-round-seconds=' . (int) ($row['announce_round_seconds'] ?? 0) . "\n";
                $queues .= 'announce-holdtime=' . $this->token((string) $row['announce_holdtime']) . "\n";
                $queues .= 'announce-position=' . $this->token((string) ($row['announce_position'] ?? 'no')) . "\n";
                $queues .= 'announce-position-limit=' . (int) ($row['announce_position_limit'] ?? 5) . "\n";
                $queues .= 'announce-to-first-user=' . (!empty($row['announce_to_first_user']) ? 'yes' : 'no') . "\n";
                $queues .= 'periodic-announce-frequency=' . (int) $row['periodic_announce_frequency'] . "\n";
                $queues .= 'relative-periodic-announce=' . (!empty($row['relative_periodic_announce']) ? 'yes' : 'no') . "\n";
                $queues .= 'random-periodic-announce=' . (!empty($row['random_periodic_announce']) ? 'yes' : 'no') . "\n";
                if (!empty($row['moh_class_id']) && is_string($row['moh_class_id'])) {
                    $class = $this->moh->asteriskClassName($ctx, $row['moh_class_id']);
                    if ($class !== null) {
                        $queues .= 'musicclass=' . $this->token($class) . "\n";
                    }
                }
                if (!empty($row['announce_prompt_id']) && is_string($row['announce_prompt_id'])) {
                    $path = $this->prompts->playbackPath($ctx, $row['announce_prompt_id']);
                    if ($path !== null) {
                        $queues .= 'announce=' . $this->path($path) . "\n";
                    }
                }
                if (!empty($row['periodic_announce_prompt_id']) && is_string($row['periodic_announce_prompt_id'])) {
                    $path = $this->prompts->playbackPath($ctx, $row['periodic_announce_prompt_id']);
                    if ($path !== null) {
                        $queues .= 'periodic-announce=' . $this->path($path) . "\n";
                    }
                }
                if (!empty($row['agent_announce_prompt_id']) && is_string($row['agent_announce_prompt_id'])) {
                    $path = $this->prompts->playbackPath($ctx, $row['agent_announce_prompt_id']);
                    if ($path !== null) {
                        $queues .= 'membergosub=' . EndpointName::queues($slug) . '-w' . $number . ',s,1' . "\n";
                    }
                }
                if (!empty($row['exit_key'])) {
                    $queues .= 'context=' . EndpointName::queues($slug) . '-x' . $number . "\n";
                }
                foreach ($row['members'] ?? [] as $member) {
                    if (!is_array($member)) {
                        continue;
                    }
                    if (!QueueService::deskTakesCalls((string) ($member['desk'] ?? 'agent'))) {
                        continue;
                    }
                    // Dynamic agents are AMI-only. Writing a logged-in dynamic as
                    // member => makes Asterisk treat them as static, so *45
                    // QueueRemove cannot log them out.
                    if ((string) ($member['mode'] ?? '') !== 'static') {
                        continue;
                    }
                    $numberExt = (string) ($member['number'] ?? '');
                    if (preg_match('/^[0-9]{2,8}$/', $numberExt) !== 1) {
                        continue;
                    }
                    $state = EndpointName::queueMemberState($slug, $numberExt);
                    $label = str_replace([',', "\n", ';'], ' ', (string) ($member['display_name'] ?? $numberExt));
                    $line = 'Local/' . $numberExt . '@' . EndpointName::queueAgent($slug) . '/n'
                        . ',' . (int) $member['penalty']
                        . ',' . $label
                        . ',' . $state;
                    $memberRing = (string) ($member['member_ringinuse'] ?? 'inherit');
                    if ($memberRing === 'yes' || $memberRing === 'no') {
                        $line .= ',' . $memberRing;
                    }
                    $queues .= 'member => ' . $line . "\n";
                }
                $queues .= "\n";
                if ((int) $row['penalty_wait'] > 0) {
                    $rules .= '[' . $name . "]\n";
                    $rules .= 'penaltychange => ' . (int) $row['penalty_wait'] . ',,' . (int) $row['penalty_min'] . "\n\n";
                    $queues = str_replace('[' . $name . "]\n", '[' . $name . "]\ndefaultrule=" . $name . "\n", $queues);
                }
            }
        }
        if (!$any) {
            $queues .= "; (no queues)\n";
            $rules .= "; (no queue rules)\n";
        }

        return [
            new ConfigFragment('queues_captain.conf', $queues, 'queues'),
            new ConfigFragment('queuerules_captain.conf', $rules, 'queues'),
        ];
    }

    private function token(string $value): string
    {
        return preg_replace('/[^a-z0-9._-]/', '', strtolower($value)) ?? '';
    }

    private function path(string $path): string
    {
        return str_replace(["\n", "\r", ';'], '', $path);
    }
}
