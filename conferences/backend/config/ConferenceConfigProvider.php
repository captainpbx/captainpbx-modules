<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Conferences\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Config\ConfigFragment;
use CaptainPbx\CaptainCore\Config\ConfigProvider;
use CaptainPbx\CaptainCore\Telephony\MohClassLookup;
use CaptainPbx\Modules\Conferences\Service\ConferenceService;

/** Generates confbridge_captain.conf (tryinclude - never writes /etc/asterisk). */
final class ConferenceConfigProvider implements ConfigProvider
{
    public function __construct(
        private readonly ConferenceService $service,
        private readonly MohClassLookup $moh,
    ) {
    }

    public function fragments(): array
    {
        $body = "; CaptainPBX generated conference profiles — do not edit\n\n";
        $any = false;
        foreach ($this->service->compileSets() as $set) {
            $slug = (string) $set['tenant_slug'];
            $ctx = $set['context'];
            foreach ($set['rooms'] as $row) {
                if (empty($row['enabled'])) {
                    continue;
                }
                $num = preg_replace('/\D/', '', (string) ($row['number'] ?? '')) ?? '';
                if ($num === '') {
                    continue;
                }
                $any = true;
                $moh = 'default';
                if (!empty($row['moh_class_id']) && is_string($row['moh_class_id'])) {
                    $moh = $this->moh->asteriskClassName($ctx, $row['moh_class_id']) ?? 'default';
                }
                $moh = preg_replace('/[^A-Za-z0-9_\-]/', '', $moh) ?: 'default';
                $max = max(0, min(50, (int) ($row['max_users'] ?? 0)));
                $bridge = EndpointName::conferenceProfile($slug, $num, 'bridge');
                $user = EndpointName::conferenceProfile($slug, $num, 'user');
                $admin = EndpointName::conferenceProfile($slug, $num, 'admin');
                $umenu = EndpointName::conferenceProfile($slug, $num, 'umenu');
                $amenu = EndpointName::conferenceProfile($slug, $num, 'amenu');
                $body .= '[' . $bridge . "]\n";
                $body .= "type=bridge\n";
                $body .= 'max_members=' . ($max > 0 ? $max : 50) . "\n";
                $body .= 'mixing_interval=20' . "\n";
                $body .= 'internal_sample_rate=auto' . "\n";
                $body .= 'record_conference=' . (!empty($row['record_mix']) ? 'yes' : 'no') . "\n";
                $body .= 'video_mode=none' . "\n\n";
                $body .= '[' . $user . "]\n";
                $body .= "type=user\n";
                $body .= 'music_on_hold_when_empty=yes' . "\n";
                $body .= 'music_on_hold_class=' . $moh . "\n";
                $body .= 'quiet=' . (!empty($row['quiet']) ? 'yes' : 'no') . "\n";
                $body .= 'announce_user_count=' . (!empty($row['announce_user_count']) ? 'yes' : 'no') . "\n";
                $body .= 'announce_join_leave=' . (!empty($row['announce_join_leave']) ? 'yes' : 'no') . "\n";
                $body .= 'dsp_drop_silence=' . (!empty($row['drop_silence']) ? 'yes' : 'no') . "\n";
                $body .= 'startmuted=' . (!empty($row['mute_on_join']) ? 'yes' : 'no') . "\n";
                $body .= 'wait_marked=' . (!empty($row['leader_wait']) ? 'yes' : 'no') . "\n";
                $body .= 'end_marked=' . (!empty($row['end_when_leader_leaves']) ? 'yes' : 'no') . "\n";
                $body .= 'marked=no' . "\n";
                $body .= 'admin=no' . "\n\n";
                $body .= '[' . $admin . "]\n";
                $body .= "type=user\n";
                $body .= 'music_on_hold_when_empty=yes' . "\n";
                $body .= 'music_on_hold_class=' . $moh . "\n";
                $body .= 'quiet=' . (!empty($row['quiet']) ? 'yes' : 'no') . "\n";
                $body .= 'announce_user_count=' . (!empty($row['announce_user_count']) ? 'yes' : 'no') . "\n";
                $body .= 'announce_join_leave=' . (!empty($row['announce_join_leave']) ? 'yes' : 'no') . "\n";
                $body .= 'dsp_drop_silence=' . (!empty($row['drop_silence']) ? 'yes' : 'no') . "\n";
                $body .= 'startmuted=no' . "\n";
                $body .= 'wait_marked=no' . "\n";
                $body .= 'end_marked=' . (!empty($row['end_when_leader_leaves']) ? 'yes' : 'no') . "\n";
                $body .= 'marked=yes' . "\n";
                $body .= 'admin=yes' . "\n\n";
                $body .= '[' . $umenu . "]\n";
                $body .= "type=menu\n";
                $body .= "*1=toggle_mute\n";
                $body .= "*2=leave_conference\n\n";
                $body .= '[' . $amenu . "]\n";
                $body .= "type=menu\n";
                $body .= "*1=toggle_mute\n";
                $body .= "*2=admin_toggle_conference_lock\n";
                $body .= "*3=admin_kick_last\n";
                $body .= "*0=admin_toggle_mute_participants\n\n";
            }
        }
        if (!$any) {
            $body .= "; (no conference rooms)\n";
        }

        return [new ConfigFragment('confbridge_captain.conf', $body, 'conferences')];
    }
}
