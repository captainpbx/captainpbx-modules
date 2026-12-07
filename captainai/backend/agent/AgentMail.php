<?php

declare(strict_types=1);

namespace CaptainPbx\Modules\CaptainAi\Agent;

use CaptainPbx\CaptainCore\Database\Connection;
use CaptainPbx\CaptainCore\Database\Tenant\TenantContext;
use CaptainPbx\CaptainCore\Logging\AppLogger;
use CaptainPbx\CaptainCore\Mail\Mailer;

/** Emails call summaries to the address set on the agent. Runs in the background job. */
final class AgentMail
{
    private const TABLE = 'captainai_agent_sessions';

    private const MAX_TRIES = 5;

    public function __construct(
        private readonly Connection $db,
        private readonly AgentService $agents,
        private readonly Mailer $mailer,
        private readonly AppLogger $log,
    ) {
    }

    public function send(int $limit = 20): int
    {
        $sent = 0;
        $rows = $this->db->select('SELECT * FROM ' . self::TABLE . " WHERE mail_status = 'waiting' AND status = 'ended' ORDER BY ended_at LIMIT " . $limit);
        foreach ($rows as $r) {
            $claimed = $this->db->execute('UPDATE ' . self::TABLE . " SET mail_status = 'sending', mail_tries = mail_tries + 1 WHERE id = ? AND mail_status = 'waiting'", [$r['id']])->rowCount();
            if ($claimed !== 1) {
                continue;
            }
            $to = (string) ($this->agents->row(TenantContext::forTenant((string) $r['tenant_id']), (string) $r['agent_id'])['notify_email'] ?? '');
            $status = 'none';
            if ($to !== '') {
                try {
                    $this->mailer->send($to, self::subject($r), self::text($r));
                    $status = 'sent';
                    ++$sent;
                } catch (\Throwable $e) {
                    $status = (int) $r['mail_tries'] + 1 >= self::MAX_TRIES ? 'failed' : 'waiting';
                    $this->log->error('captainai', 'agent_mail', $e->getMessage(), ['tenant_id' => (string) $r['tenant_id']]);
                }
            }
            $this->db->execute('UPDATE ' . self::TABLE . ' SET mail_status = ? WHERE id = ?', [$status, $r['id']]);
        }

        return $sent;
    }

    /** @param array<string, mixed> $r */
    private static function subject(array $r): string
    {
        $who = (string) $r['caller_name'] ?: ((string) $r['caller'] ?: 'Unknown caller');
        $s = (($r['urgency'] ?? '') === 'high' ? 'Urgent: ' : '') . 'Call summary: ' . $who . ((string) $r['topic'] !== '' ? ' - ' . $r['topic'] : '');

        return mb_substr(str_replace(["\r", "\n"], ' ', $s), 0, 150);
    }

    /** @param array<string, mixed> $r */
    private static function text(array $r): string
    {
        return implode("\n", [
            'Agent: ' . $r['agent_name'],
            'Caller: ' . trim($r['caller_name'] . ' ' . $r['caller']),
            'Time (UTC): ' . $r['prepared_at'],
            'How it ended: ' . AgentNotes::ending($r),
            '',
            (string) $r['summary'],
            '',
        ]);
    }
}
