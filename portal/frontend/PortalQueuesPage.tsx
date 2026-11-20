import { useCallback, useEffect, useMemo, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, BootSplash, Button } from '@captaincore/ui';
import { PortalAgentDesk } from './PortalAgentDesk';
import { PortalSupervisorDesk } from './PortalSupervisorDesk';
import { applyLive, longestWaitSeconds, type DeskQueue, type Member } from './portalDesk';
import { portalLoadTune } from './portalLoadTune';
import { openWallboardWindow } from './portalUser';
import type { PresenceSnap, QueueLiveSnap } from './usePortalPresence';

type PauseReason = { code: string; label: string; sort?: number };

const FALLBACK_REASONS: PauseReason[] = [
  { code: 'break', label: 'Break' },
  { code: 'lunch', label: 'Lunch' },
  { code: 'meeting', label: 'Meeting' },
  { code: 'after_call', label: 'After call' },
  { code: 'other', label: 'Other' },
];

type Props = {
  liveQueues?: Record<string, QueueLiveSnap>;
  presenceByExt?: Record<string, PresenceSnap>;
  connected?: boolean;
};

function errText(data: Record<string, unknown>): string {
  return formatApiError(data, 'load_failed');
}

export function PortalQueuesPage({ liveQueues = {}, presenceByExt = {}, connected = false }: Props) {
  const t = useT('portal');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [extensionId, setExtensionId] = useState<string | null>(null);
  const [view, setView] = useState<'none' | 'agent' | 'supervisor'>('none');
  const [queues, setQueues] = useState<DeskQueue[]>([]);
  const [busy, setBusy] = useState('');
  const [reasons, setReasons] = useState<PauseReason[]>(FALLBACK_REASONS);
  const [pending, setPending] = useState<{ queueId: string; member: Member; all?: boolean } | null>(null);
  const [confirmAll, setConfirmAll] = useState<{ action: string; member: Member; count: number } | null>(null);
  const [now, setNow] = useState(() => Date.now());
  const [canCoach, setCanCoach] = useState(false);
  const [coachNote, setCoachNote] = useState('');
  const [clock, setClock] = useState(() =>
    new Date().toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit', second: '2-digit' }),
  );

  const load = useCallback(async () => {
    let res = await api('GET', '/api/v1/queue-command/me');
    if (!res.ok && (res.status === 404 || res.status === 405 || res.status === 500)) {
      res = await api('GET', '/api/v1/queue-command/desk');
    }
    if (!res.ok) {
      setError(typeof res.data.message === 'string' && res.data.message !== '' ? res.data.message : errText(res.data));
      return;
    }
    setError('');
    const next = Array.isArray(res.data.queues) ? (res.data.queues as DeskQueue[]) : [];
    setQueues(next);
    const catalog = Array.isArray(res.data.pause_reasons) ? (res.data.pause_reasons as PauseReason[]) : [];
    setReasons(catalog.length > 0 ? catalog : FALLBACK_REASONS);
    setExtensionId(typeof res.data.extension_id === 'string' ? res.data.extension_id : null);
    setCanCoach(res.data.can_coach === true);
    const nextView = res.data.view;
    setView(nextView === 'supervisor' || nextView === 'agent' ? nextView : 'none');
  }, []);

  useEffect(() => {
    load()
      .catch(() => setError('load_failed'))
      .finally(() => setLoading(false));
    const tick = (): void => {
      if (!document.hidden) {
        void load();
      }
    };
    const id = window.setInterval(tick, portalLoadTune().deskPollMs);
    const vis = (): void => {
      tick();
    };
    document.addEventListener('visibilitychange', vis);
    return () => {
      window.clearInterval(id);
      document.removeEventListener('visibilitychange', vis);
    };
  }, [load]);

  useEffect(() => {
    const tick = window.setInterval(() => {
      const stamp = new Date();
      setNow(stamp.getTime());
      setClock(stamp.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit', second: '2-digit' }));
    }, 1000);
    return () => window.clearInterval(tick);
  }, []);

  const liveDesk = useMemo(
    () =>
      queues.map((queue) => {
        const next = applyLive(queue, liveQueues[queue.id]);
        return {
          ...next,
          longest_wait: longestWaitSeconds(next.callers, next.longest_wait ?? 0, next.waiting, now),
        };
      }),
    [queues, liveQueues, now],
  );

  function reasonLabel(code?: string | null): string {
    if (!code) {
      return '';
    }
    return reasons.find((row) => row.code === code)?.label || code;
  }

  async function postAction(
    action: string,
    member: Member,
    queueId = '',
    reason = 'other',
    all = false,
  ): Promise<void> {
    setBusy(`${all ? '*' : queueId}:${member.extension_id}:${action}`);
    const res = await api('POST', '/api/v1/queue-command/actions', {
      action,
      extension_id: member.extension_id,
      reason,
      ...(all ? { all: true } : { queue_id: queueId }),
    });
    setBusy('');
    if (!res.ok) {
      setError(errText(res.data));
      return;
    }
    await load();
  }

  async function coach(mode: 'listen' | 'whisper' | 'barge', queueId: string, member: Member): Promise<void> {
    setCoachNote('');
    setBusy(`${queueId}:${member.extension_id}:${mode}`);
    const res = await api('POST', '/api/v1/queue-command/coach', {
      mode,
      queue_id: queueId,
      extension_id: member.extension_id,
    });
    setBusy('');
    if (!res.ok) {
      const fields = res.data.fields;
      const codes = fields && typeof fields === 'object' && !Array.isArray(fields)
        ? (fields as Record<string, unknown>).extension_id
        : null;
      if (Array.isArray(codes) && codes.includes('not_on_call')) {
        setError(t('queues.coach.need_call'));
      } else if (Array.isArray(codes) && codes.includes('supervisor_phone')) {
        setError(t('queues.coach.no_phone'));
      } else if (Array.isArray(codes) && codes.includes('self')) {
        setError(t('queues.coach.self'));
      } else {
        setError(errText(res.data) || t('queues.coach.failed'));
      }
      return;
    }
    setError('');
    setCoachNote(t('queues.coach.started'));
  }

  async function reorderWaiting(queueId: string, uniqueids: string[]): Promise<void> {
    setBusy(`${queueId}:reorder`);
    const res = await api('POST', '/api/v1/queue-command/actions', {
      action: 'caller.reorder',
      queue_id: queueId,
      uniqueids,
    });
    setBusy('');
    if (!res.ok) {
      setError(errText(res.data));
      await load();
      return;
    }
    setError('');
    await load();
  }

  async function assignWaiting(queueId: string, uniqueid: string, extensionId: string): Promise<void> {
    setBusy(`${queueId}:assign:${uniqueid}`);
    const res = await api('POST', '/api/v1/queue-command/actions', {
      action: 'caller.assign',
      queue_id: queueId,
      uniqueid,
      extension_id: extensionId,
    });
    setBusy('');
    if (!res.ok) {
      setError(errText(res.data));
      await load();
      return;
    }
    setError('');
    await load();
  }

  async function act(action: string, queueId: string, member: Member, reason = 'other'): Promise<void> {
    if (action === 'pause') {
      setPending({ queueId, member });
      return;
    }
    await postAction(action, member, queueId, reason);
  }

  function actAll(action: string, member: Member, count: number): void {
    setConfirmAll({ action, member, count });
  }

  function confirmAllYes(): void {
    if (confirmAll === null) {
      return;
    }
    const next = confirmAll;
    setConfirmAll(null);
    if (next.action === 'pause') {
      setPending({ queueId: '*', member: next.member, all: true });
      return;
    }
    void postAction(next.action, next.member, '', 'other', true);
  }

  async function confirmPause(reason: string): Promise<void> {
    if (pending === null) {
      return;
    }
    const next = pending;
    setPending(null);
    await postAction('pause', next.member, next.queueId, reason, Boolean(next.all));
  }

  if (loading) {
    return <BootSplash embed />;
  }

  const title = view === 'supervisor' ? t('queues.sup.title') : t('queues.title');
  const lede = view === 'supervisor' ? t('queues.sup.lede') : t('queues.lede');

  return (
    <section className={`portal-queues${view === 'supervisor' ? ' is-desk' : view === 'agent' ? ' is-agent' : ''}`}>
      <header className="portal-panel-head">
        <div>
          <h1>{title}</h1>
          {view === 'supervisor' || view === 'agent' ? null : <p>{lede}</p>}
        </div>
        <div className="portal-queues-toolbar">
          {connected ? <span className="portal-live-pill">{t('queues.live')}</span> : null}
          {view === 'supervisor' ? (
            <Button type="button" onClick={() => openWallboardWindow()}>
              {t('queues.wall')}
            </Button>
          ) : null}
          <Button type="button" variant="ghost" disabled={busy !== ''} onClick={() => void load()}>
            {t('queues.refresh')}
          </Button>
        </div>
      </header>
      {confirmAll ? (
        <div className="portal-qdesk-reason" role="dialog" aria-labelledby="portal-all-confirm-title">
          <div>
            <h2 id="portal-all-confirm-title">{t(`queues.all.confirm.${confirmAll.action}.title`)}</h2>
            <p>{t(`queues.all.confirm.${confirmAll.action}`, { n: String(confirmAll.count) })}</p>
            <div className="portal-qdesk-reason-list">
              <Button type="button" disabled={busy !== ''} onClick={() => confirmAllYes()}>
                {t('queues.all.confirm.yes')}
              </Button>
              <Button type="button" variant="ghost" disabled={busy !== ''} onClick={() => setConfirmAll(null)}>
                {t('queues.reason.cancel')}
              </Button>
            </div>
          </div>
        </div>
      ) : null}
      {pending ? (
        <div className="portal-qdesk-reason" role="dialog" aria-labelledby="portal-pause-reason-title">
          <div>
            <h2 id="portal-pause-reason-title">{t('queues.reason.title')}</h2>
            <p>
              {pending.all
                ? t('queues.reason.lede_all')
                : t('queues.reason.lede', {
                    agent: `${pending.member.number} ${pending.member.display_name}`.trim(),
                  })}
            </p>
            <div className="portal-qdesk-reason-list">
              {reasons.map((row) => (
                <Button
                  key={row.code}
                  type="button"
                  disabled={busy !== ''}
                  onClick={() => void confirmPause(row.code)}
                >
                  {row.label}
                </Button>
              ))}
            </div>
            <Button type="button" variant="ghost" disabled={busy !== ''} onClick={() => setPending(null)}>
              {t('queues.reason.cancel')}
            </Button>
          </div>
        </div>
      ) : null}
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {coachNote && !error ? <Alert tone="success">{coachNote}</Alert> : null}
      {error === '' && extensionId === null ? <Alert tone="info">{t('queues.noext')}</Alert> : null}
      {queues.length === 0 && extensionId !== null ? <p className="portal-queues-empty">{t('queues.empty')}</p> : null}

      {view === 'supervisor' && liveDesk.length > 0 ? (
        <PortalSupervisorDesk
          queues={liveDesk}
          presenceByExt={presenceByExt}
          busy={busy}
          canCoach={canCoach}
          onAct={act}
          onCoach={coach}
          onReorderWaiting={reorderWaiting}
          onAssignWaiting={assignWaiting}
          reasonLabel={reasonLabel}
          clock={clock}
          t={t}
        />
      ) : view === 'agent' && liveDesk.length > 0 ? (
        <PortalAgentDesk
          queues={liveDesk}
          extensionId={extensionId}
          presenceByExt={presenceByExt}
          busy={busy}
          onAct={act}
          onActAll={actAll}
          reasonLabel={reasonLabel}
          t={t}
        />
      ) : null}
    </section>
  );
}
