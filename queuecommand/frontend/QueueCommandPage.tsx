import { useCallback, useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, EmptyState, Page, usePageLoading, useToast } from '@captaincore/ui';
import './queuecommand.css';

type Member = {
  extension_id: string;
  number: string;
  display_name: string;
  mode: string;
  penalty: number;
  paused: boolean;
  paused_reason: string | null;
  logged_in: boolean;
};
type QueueBoard = {
  id: string;
  name: string;
  number: string;
  waiting: number;
  talking: number;
  offered_today: number;
  answered_today: number;
  abandoned_today: number;
  callers: { caller?: string; position?: number; uniqueid?: string }[];
  members: Member[];
  updated_at?: string | null;
};

function errText(data: Record<string, unknown>, fallback: string): string {
  return typeof data.error === 'string' && data.error !== '' ? data.error : fallback;
}

function Board({ view }: { view: 'ops' | 'wall' | 'me' }) {
  const t = useT('queuecommand');
  const toast = useToast();
  const [loading, finishLoading] = usePageLoading();
  const [queues, setQueues] = useState<QueueBoard[]>([]);
  const [error, setError] = useState('');
  const [extensionId, setExtensionId] = useState<string | null>(null);
  const [reasons, setReasons] = useState<{ code: string; label: string }[]>([
    { code: 'break', label: t('label.break') },
    { code: 'lunch', label: t('label.lunch') },
    { code: 'meeting', label: t('label.meeting') },
    { code: 'after_call', label: t('label.after_call') },
    { code: 'other', label: t('label.other') },
  ]);
  const [pending, setPending] = useState<{ queueId: string; member: Member } | null>(null);

  const path = view === 'wall' ? '/api/v1/queue-command/wallboard' : view === 'me' ? '/api/v1/queue-command/me' : '/api/v1/queue-command/board';

  const load = useCallback(async () => {
    const res = await api('GET', path);
    if (!res.ok) throw new Error(errText(res.data, 'load_failed'));
    setQueues(Array.isArray(res.data.queues) ? (res.data.queues as QueueBoard[]) : []);
    const catalog = Array.isArray(res.data.pause_reasons) ? (res.data.pause_reasons as { code: string; label: string }[]) : [];
    if (catalog.length > 0) {
      setReasons(catalog);
    }
    setExtensionId(typeof res.data.extension_id === 'string' ? res.data.extension_id : null);
  }, [path]);

  useEffect(() => {
    load()
      .catch((e: unknown) => setError(e instanceof Error ? e.message : 'load_failed'))
      .finally(() => finishLoading());
  }, [finishLoading, load]);

  async function act(action: string, queueId: string, member: Member, reason = 'other') {
    if (action === 'pause' && pending === null) {
      setPending({ queueId, member });
      return;
    }
    setPending(null);
    const res = await api('POST', '/api/v1/queue-command/actions', {
      action,
      queue_id: queueId,
      extension_id: member.extension_id,
      reason,
      penalty: member.penalty,
    });
    if (!res.ok) {
      toast.error(errText(res.data, 'action_failed'));
      return;
    }
    await load();
  }

  const title = view === 'wall' ? t('wall.title') : view === 'me' ? t('me.title') : t('ops.title');
  const lede = view === 'wall' ? t('wall.lede') : view === 'me' ? t('me.lede') : t('ops.lede');

  return (
    <Page
      className={view === 'wall' ? 'qcc-board qcc-wall' : 'qcc-board'}
      title={title}
      lede={lede}
      loading={loading}
      actions={<Button onClick={() => void load()}>{t('refresh')}</Button>}
    >
      {pending ? (
        <Alert>
          <strong>{t('pause.reason')}</strong>
          <div className="qcc-reasons">
            {reasons.map((row) => (
              <Button key={row.code} type="button" onClick={() => void act('pause', pending.queueId, pending.member, row.code)}>
                {row.label}
              </Button>
            ))}
            <Button type="button" variant="ghost" onClick={() => setPending(null)}>
              {t('cancel')}
            </Button>
          </div>
        </Alert>
      ) : null}
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {view === 'me' && extensionId === null ? <Alert tone="info">{t('me.noext')}</Alert> : null}
      {queues.length === 0 ? <EmptyState title={t('empty')}>{t('empty.body')}</EmptyState> : null}
      {queues.map((queue) => (
        <section className="qcc-tile" key={queue.id}>
          <h2>{queue.name} <span>{queue.number}</span></h2>
          <div className="qcc-strip">
            <div className="qcc-tile"><span>{t('waiting')}</span><strong>{queue.waiting}</strong></div>
            <div className="qcc-tile"><span>{t('talking')}</span><strong>{queue.talking}</strong></div>
            <div className="qcc-tile"><span>{t('answered')}</span><strong>{queue.answered_today}</strong></div>
            <div className="qcc-tile"><span>{t('abandoned')}</span><strong>{queue.abandoned_today}</strong></div>
          </div>
          {view !== 'wall' && (queue.callers ?? []).length > 0 ? (
            <div className="qcc-callers">
              {queue.callers.map((caller) => (
                <div className="qcc-row" key={caller.uniqueid ?? caller.caller}>
                  <span>{caller.caller || t('unknown')}</span>
                  <span>{t('position')} {caller.position ?? '—'}</span>
                </div>
              ))}
            </div>
          ) : null}
          {view !== 'wall' ? (
            <div className="qcc-agents">
              {queue.members.map((member) => (
                <div className="qcc-row" key={member.extension_id}>
                  <span>{member.number} {member.display_name} · {member.mode}{member.paused ? ` · ${member.paused_reason || t('paused')}` : ''}</span>
                  <span>
                    {member.mode === 'dynamic' ? (
                      <Button type="button" onClick={() => void act(member.logged_in ? 'logout' : 'login', queue.id, member)}>
                        {member.logged_in ? t('logout') : t('login')}
                      </Button>
                    ) : null}
                    <Button type="button" onClick={() => void act(member.paused ? 'unpause' : 'pause', queue.id, member)}>
                      {member.paused ? t('unpause') : t('pause')}
                    </Button>
                  </span>
                </div>
              ))}
            </div>
          ) : null}
        </section>
      ))}
    </Page>
  );
}

export function QueueCommandPage() {
  return <Board view="ops" />;
}

export function QueueWallboardPage() {
  return <Board view="wall" />;
}

export function QueueAgentPage() {
  return <Board view="me" />;
}
