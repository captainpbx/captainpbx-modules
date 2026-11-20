<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainRemind\Service;

use CaptainPbx\CaptainCore\Notification\NotificationCenter;
use CaptainPbx\CaptainCore\Notification\NotificationSeverity;

/**
 * Raises reminder follow-ups in the alert center (header bell, Captain Watch) for the organization,
 * and emails the alert address from Settings when one is set.
 */
final class StaffAlerts
{
    private const TITLES = [
        'cancelled' => 'Reminder cancelled',
        'change_requested' => 'Change requested',
        'needs_help' => 'Asked for help',
        'unreachable' => 'Could not be reached',
        'opted_out' => 'Stopped reminder calls',
        'check_number' => 'Check phone number',
    ];

    public function __construct(
        private readonly NotificationCenter $notifications,
    ) {
    }

    /**
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $reminder
     * @param array<string, mixed> $type
     */
    public function send(array $settings, array $reminder, array $type, string $attention, string $localDue, string $tenantId = ''): void
    {
        if (!isset(self::TITLES[$attention])) {
            return;
        }
        $tenantId = $tenantId !== '' ? $tenantId : (string) ($reminder['tenant_id'] ?? '');
        $phones = json_decode((string) ($reminder['phones'] ?? '[]'), true);
        $phone = is_array($phones) ? implode(', ', $phones) : '';
        $severity = match ($attention) {
            'needs_help' => NotificationSeverity::Critical,
            'opted_out' => NotificationSeverity::Info,
            default => NotificationSeverity::Warning,
        };
        $to = trim((string) ($settings['alert_email'] ?? ''));
        $body = implode("\n", [
            sprintf('%s: %s (%s)', self::TITLES[$attention], (string) $reminder['contact_name'], $phone),
            'Reminder: ' . (string) ($type['name'] ?? '') . ', due ' . $localDue,
            'Open Captain Remind > Today to follow up and mark it handled.',
        ]);
        try {
            $this->notifications->publish(
                title: self::TITLES[$attention] . ': ' . (string) $reminder['contact_name'],
                body: $body,
                severity: $severity,
                category: 'captainremind',
                subjectTenantId: $tenantId !== '' ? $tenantId : null,
                sourceModule: 'captainremind',
                dedupeKey: 'captainremind:' . $attention . ':' . (string) $reminder['id'],
                email: $to !== '',
                emailTo: $to !== '' ? $to : null,
                meta: ['href' => '/captain-remind', 'reminder_id' => (string) $reminder['id'], 'attention' => $attention],
            );
        } catch (\Throwable) {
            // Alerts are best effort; the worklist still shows the item.
        }
    }

    /** One open alert per organization while spoken messages cannot be made. */
    public function voiceNotReady(string $tenantId): void
    {
        try {
            $this->notifications->publish(
                title: 'Reminder calls are waiting for their message audio',
                body: 'Captain Remind could not build the audio for a due call, so it is on hold. For types that use a voice, check that Captain AI has a working Deepgram key and is enabled for this organization. For types built from recordings, open Test & go live to see which recording is missing. Calls start again on their own.',
                severity: NotificationSeverity::Warning,
                category: 'captainremind',
                subjectTenantId: $tenantId,
                sourceModule: 'captainremind',
                dedupeKey: 'captainremind:voice:' . $tenantId,
                meta: ['href' => '/captain-remind'],
            );
        } catch (\Throwable) {
        }
    }

    public function voiceRecovered(string $tenantId): void
    {
        try {
            $this->notifications->dismissByDedupeKey('captainremind:voice:' . $tenantId);
        } catch (\Throwable) {
        }
    }

    /** Clear a follow-up alert once staff mark the reminder handled. */
    public function resolved(string $reminderId): void
    {
        foreach (array_keys(self::TITLES) as $attention) {
            try {
                $this->notifications->dismissByDedupeKey('captainremind:' . $attention . ':' . $reminderId);
            } catch (\Throwable) {
            }
        }
    }
}
