<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\Voicemail\Events;

use CaptainPbx\Modules\Voicemail\Service\VoicemailIngestService;
use CaptainPbx\CaptainCore\Events\DomainEvent;
use CaptainPbx\CaptainCore\Events\DomainEventConsumer;
use CaptainPbx\CaptainCore\Logging\AppLogger;

/**
 * AMI MessageWaiting → single-mailbox spool ingest (primary live path).
 */
final class VoicemailDepositConsumer implements DomainEventConsumer
{
    public function __construct(
        private readonly VoicemailIngestService $ingest,
        private readonly AppLogger $log,
    ) {
    }

    public function consume(DomainEvent $event): void
    {
        if ($event->type !== 'voicemail.message_waiting') {
            return;
        }
        $number = trim((string) ($event->payload['number'] ?? ''));
        if ($number === '') {
            return;
        }
        try {
            $result = $this->ingest->scanMailbox($event->tenantId, $number);
            if ($result['ingested'] > 0) {
                $this->log->info(
                    'Voicemail',
                    'ami.message_waiting',
                    sprintf('Mailbox %s ingested=%d', $number, $result['ingested']),
                );
            }
        } catch (\Throwable $e) {
            $this->log->error(
                'Voicemail',
                'ami.message_waiting',
                'Ingest failed for ' . $number . ': ' . $e->getMessage(),
            );
        }
    }
}
