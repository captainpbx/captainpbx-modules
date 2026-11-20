<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\BusinessHours\Config;

use CaptainPbx\Modules\BusinessHours\Service\BusinessHoursService;
use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Destination\DestinationRef;
use CaptainPbx\CaptainCore\Destination\DestinationRegistry;
use CaptainPbx\CaptainCore\Dialplan\DialplanFragment;
use CaptainPbx\CaptainCore\Dialplan\DialplanProvider;

final class BusinessHoursDialplanProvider implements DialplanProvider
{
    public function __construct(
        private readonly BusinessHoursService $service,
        private readonly DestinationRegistry $destinations,
    ) {
    }

    public function fragments(): array
    {
        $out = [];
        foreach ($this->service->compileSets() as $set) {
            foreach ($set['profiles'] as $profile) {
                if (empty($profile['enabled'])) {
                    continue;
                }
                $id = (string) $profile['id'];
                $ctxName = EndpointName::businessHours($set['tenant_slug'], $id);
                $body = '[' . $ctxName . "]\n";
                $body .= 'exten => s,1,NoOp(CaptainPBX businesshours ' . $this->safe((string) $profile['name']) . ")\n";
                // Live override from AstDB (*28/*29 toggle; *30 optional); MariaDB override rehydrated on Apply.
                $body .= ' same => n,Set(CAPTAIN_BH=${' . EndpointName::businessHoursDb($set['tenant_slug'], $id) . "})\n";
                $body .= ' same => n,GotoIf($["${CAPTAIN_BH}" = "open"]?open)' . "\n";
                $body .= ' same => n,GotoIf($["${CAPTAIN_BH}" = "closed"]?closed)' . "\n";
                // Always compile the calendar. Force open/closed lives in AstDB (*28 / *29 / admin
                // Override) and is rehydrated on Apply - baking Goto(open) dropped GotoIfTime
                // after a star-code toggle + Apply.
                $tz = trim((string) ($profile['timezone'] ?? ''));
                if ($tz === '') {
                    $tz = $this->service->systemTimezone();
                }
                $intervals = is_array($profile['intervals'] ?? null) ? $profile['intervals'] : [];
                if ($intervals === [] || empty($profile['schedule_enabled'])) {
                    $body .= " same => n,Goto(closed)\n";
                } else {
                    foreach ($intervals as $interval) {
                        if (!is_array($interval)) {
                            continue;
                        }
                        $spec = $this->gotoIfTimeSpec($interval);
                        $body .= ' same => n,GotoIfTime(' . $spec . ',' . $this->safe($tz) . "?open)\n";
                    }
                    $body .= " same => n,Goto(closed)\n";
                }
                $open = new DestinationRef(
                    (string) $profile['open_destination_type'],
                    $profile['open_destination_id'] ? (string) $profile['open_destination_id'] : null,
                    $profile['open_destination_arg'] ? (string) $profile['open_destination_arg'] : null,
                );
                $closed = new DestinationRef(
                    (string) $profile['closed_destination_type'],
                    $profile['closed_destination_id'] ? (string) $profile['closed_destination_id'] : null,
                    $profile['closed_destination_arg'] ? (string) $profile['closed_destination_arg'] : null,
                );
                $body .= " same => n(open),NoOp(businesshours open)\n";
                foreach ($this->destinations->compileOrHangup($set['context'], $open) as $app) {
                    $body .= ' same => n,' . $app . "\n";
                }
                $body .= " same => n(closed),NoOp(businesshours closed)\n";
                foreach ($this->destinations->compileOrHangup($set['context'], $closed) as $app) {
                    $body .= ' same => n,' . $app . "\n";
                }
                $out[] = new DialplanFragment($ctxName, $body, 'businesshours');
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $interval */
    private function gotoIfTimeSpec(array $interval): string
    {
        $times = $this->rangeOrStar(
            (string) ($interval['time_start'] ?? ''),
            (string) ($interval['time_finish'] ?? ''),
        );
        $weekdays = $this->rangeOrStar(
            (string) ($interval['weekday_start'] ?? ''),
            (string) ($interval['weekday_finish'] ?? ''),
        );
        $mdays = $this->rangeOrStar(
            (string) ($interval['mday_start'] ?? ''),
            (string) ($interval['mday_finish'] ?? ''),
        );
        $months = $this->rangeOrStar(
            (string) ($interval['month_start'] ?? ''),
            (string) ($interval['month_finish'] ?? ''),
        );

        return $times . ',' . $weekdays . ',' . $mdays . ',' . $months;
    }

    private function rangeOrStar(string $start, string $finish): string
    {
        if ($start === '' && $finish === '') {
            return '*';
        }
        if ($start === $finish) {
            return $start;
        }

        return $start . '-' . $finish;
    }

    private function safe(string $value): string
    {
        return str_replace(["\r", "\n", ')', ','], '', $value);
    }
}
