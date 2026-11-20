<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\BusinessHours\Config;

use CaptainPbx\CaptainCore\Asterisk\EndpointName;
use CaptainPbx\CaptainCore\Database\Repository\RecordsFactory;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeDecl;
use CaptainPbx\CaptainCore\FeatureCode\FeatureCodeProvider;
use CaptainPbx\CaptainCore\Tenancy\TenantLookup;
use CaptainPbx\Modules\BusinessHours\Module;

/**
 * *28 / *29 toggle a profile: bare code = lowest star-code, or *28 + profile code
 * (for example *281) for a specific profile. *30 optional follow-schedule.
 */
final class BusinessHoursFeatureCodeProvider implements FeatureCodeProvider
{
    public function __construct(
        private readonly RecordsFactory $factory,
        private readonly TenantLookup $tenants,
    ) {
    }

    public function declarations(): array
    {
        return [
            new FeatureCodeDecl(
                'businesshours.force_open',
                Module::ID,
                'Business hours early open (toggle)',
                '*28',
                true,
                true,
                'Dial from an idle phone to toggle early-open for one Business Hours profile. *28 plus the profile star code (for example *281) forces that profile open now — callers take the When open destination even outside the calendar. Dial the same code again to follow the schedule (Override Auto): matching open windows use When open, otherwise When closed. *28 with no extra digits toggles the profile with the lowest star code. Set the star code on each Business Hours profile. You hear a spoken confirmation. Takes effect on the next call.',
                true,
            ),
            new FeatureCodeDecl(
                'businesshours.force_closed',
                Module::ID,
                'Business hours early close (toggle)',
                '*29',
                true,
                true,
                'Dial from an idle phone to toggle early-close for one Business Hours profile. *29 plus the profile star code (for example *291) forces that profile closed now — callers take the When closed destination even during open hours. Dial the same code again to follow the schedule (Override Auto). *29 with no extra digits toggles the profile with the lowest star code. You hear a spoken confirmation. Takes effect on the next call.',
                true,
            ),
            new FeatureCodeDecl(
                'businesshours.auto',
                Module::ID,
                'Business hours follow schedule',
                '*30',
                false,
                true,
                'Optional follow-schedule code (off by default). Dial *30 plus the profile star code (for example *301), or *30 for the lowest star code, to clear a force-open or force-closed override so the weekly calendar is used again. *28 and *29 already return to Auto (follow schedule) when you dial them a second time — enable this only if you want a dedicated follow-schedule number.',
                true,
            ),
        ];
    }

    public function compile(TenantContext $context, string $featureId, string $effectivePattern): array
    {
        $slug = $this->tenants->slug($context->tenantId()) ?? 'unknown';
        $profiles = $this->enabledProfiles($context);
        if ($profiles === []) {
            return [
                'NoOp(CaptainPBX no default business hours)',
                'Answer()',
                'Playback(ss-noservice)',
                'Hangup()',
            ];
        }
        $action = match ($featureId) {
            'businesshours.force_open' => 'bh_open',
            'businesshours.force_closed' => 'bh_closed',
            'businesshours.auto' => 'bh_auto',
            default => '',
        };
        if ($action === '') {
            return [];
        }
        $onValue = match ($action) {
            'bh_open' => 'open',
            'bh_closed' => 'closed',
            default => '',
        };
        $onPrompt = match ($action) {
            'bh_open' => 'hours&activated',
            'bh_closed' => 'hours&de-activated',
            default => 'hours',
        };

        return $this->compileProfiles($slug, $effectivePattern, $profiles, $action, $onValue, $onPrompt);
    }

    /**
     * @param list<array<string, mixed>> $profiles
     * @return list<string>
     */
    private function compileProfiles(
        string $slug,
        string $pattern,
        array $profiles,
        string $action,
        string $onValue,
        string $onPrompt,
    ): array {
        $offset = strlen($pattern);
        $lines = [
            'NoOp(CaptainPBX businesshours ' . $action . ' toggle ' . $slug . ')',
            'Answer()',
            'Set(CAPTAIN_BH_DEST=${EXTEN:' . $offset . '})',
            'GotoIf($["${CAPTAIN_BH_DEST}" = ""]?p0)',
            'GotoIf($["${CAPTAIN_BH_DEST}" = "0"]?p0)',
        ];
        foreach ($profiles as $i => $profile) {
            $code = $this->codeOf($profile);
            if ($code === '') {
                continue;
            }
            $lines[] = 'GotoIf($["${CAPTAIN_BH_DEST}" = "' . $code . '"]?p' . $i . ')';
        }
        $lines[] = 'Playback(ss-noservice)';
        $lines[] = 'Hangup()';

        foreach ($profiles as $i => $profile) {
            $id = (string) $profile['id'];
            $db = EndpointName::businessHoursFamily() . '/' . EndpointName::businessHoursKey($slug, $id);
            $lines[] = 'n(p' . $i . '),NoOp(CaptainPBX businesshours profile ' . $id . ')';
            if ($action === 'bh_auto' || $onValue === '') {
                $lines[] = 'Set(CAPTAIN_BH_OLD=${DB_DELETE(' . $db . ')})';
                $lines[] = 'UserEvent(CaptainFeatureCode,Tenant: ' . $slug . ',Code: bh_auto,Profile: ' . $id . ')';
                $lines[] = 'Playback(hours)';
                $lines[] = 'Hangup()';
                continue;
            }
            $lines[] = 'Set(CAPTAIN_BH=${DB(' . $db . ')})';
            $lines[] = 'GotoIf($["${CAPTAIN_BH}" = "' . $onValue . '"]?off' . $i . ')';
            $lines[] = 'Set(DB(' . $db . ')=' . $onValue . ')';
            $lines[] = 'UserEvent(CaptainFeatureCode,Tenant: ' . $slug . ',Code: ' . $action . ',Profile: ' . $id . ')';
            $lines[] = 'Playback(' . $onPrompt . ')';
            $lines[] = 'Hangup()';
            $lines[] = 'n(off' . $i . '),Set(CAPTAIN_BH_OLD=${DB_DELETE(' . $db . ')})';
            $lines[] = 'UserEvent(CaptainFeatureCode,Tenant: ' . $slug . ',Code: bh_auto,Profile: ' . $id . ')';
            $lines[] = 'Playback(hours)';
            $lines[] = 'Hangup()';
        }

        return $lines;
    }

    /**
     * Enabled profiles, lowest star code first so *28 / *29 hit that profile.
     *
     * @return list<array<string, mixed>>
     */
    private function enabledProfiles(TenantContext $context): array
    {
        $rows = [];
        foreach ($this->factory->tenant('businesshours_profiles', $context)->filter([['enabled', '=', 1]], 'name') as $row) {
            $rows[] = $row;
        }
        usort($rows, function (array $a, array $b): int {
            $cmp = $this->codeSort($a) <=> $this->codeSort($b);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });

        return $rows;
    }

    /** @param array<string, mixed> $row */
    private function codeOf(array $row): string
    {
        $code = ltrim(trim((string) ($row['code'] ?? '')), '0');
        if ($code === '' || preg_match('/^[1-9][0-9]{0,3}$/', $code) !== 1) {
            return '';
        }

        return $code;
    }

    /** @param array<string, mixed> $row */
    private function codeSort(array $row): int
    {
        $code = $this->codeOf($row);

        return $code === '' ? 10000 : (int) $code;
    }
}
