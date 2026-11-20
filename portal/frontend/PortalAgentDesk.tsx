import { useMemo, useState } from 'react';
import {
  activeCallerForMember,
  answeredPct,
  isBlankOrUnknownPeer,
  memberIn,
  memberState,
  presenceOf,
  slaTone,
  stateLabel,
  takesCalls,
  waitTone,
  type DeskQueue,
  type Member,
} from './portalDesk';
import { usePortalPhone } from './PortalPhone';
import type { PresenceSnap } from './usePortalPresence';

type Props = {
  queues: DeskQueue[];
  extensionId: string | null;
  presenceByExt: Record<string, PresenceSnap>;
  busy: string;
  onAct: (action: string, queueId: string, member: Member) => Promise<void>;
  onActAll: (action: string, member: Member, count: number) => void;
  reasonLabel: (code?: string | null) => string;
  t: (key: string, vars?: Record<string, string | number>) => string;
};

function QueueActions({
  canLogin,
  canPause,
  canReady,
  canLogout,
  locked,
  scope,
  onLogin,
  onPause,
  onReady,
  onLogout,
  t,
}: {
  canLogin: boolean;
  canPause: boolean;
  canReady: boolean;
  canLogout: boolean;
  locked: boolean;
  scope: 'queue' | 'all';
  onLogin: () => void;
  onPause: () => void;
  onReady: () => void;
  onLogout: () => void;
  t: (key: string, vars?: Record<string, string | number>) => string;
}) {
  const label = (action: string): string =>
    scope === 'all' ? t(`queues.${action}_all`) : t(`queues.${action}`);

  return (
    <div className="portal-queues-actions" role="group" aria-label={t(scope === 'all' ? 'queues.all' : 'queues.this')}>
      <button type="button" className="portal-qd-act is-good" disabled={locked || !canLogin} onClick={onLogin}>
        {label('login')}
      </button>
      {canPause || !canReady ? (
        <button type="button" className="portal-qd-act is-paused" disabled={locked || !canPause} onClick={onPause}>
          {label('pause')}
        </button>
      ) : null}
      {canReady ? (
        <button type="button" className="portal-qd-act is-good" disabled={locked} onClick={onReady}>
          {label('ready')}
        </button>
      ) : null}
      <button type="button" className="portal-qd-act is-muted" disabled={locked || !canLogout} onClick={onLogout}>
        {label('logout')}
      </button>
    </div>
  );
}

function queueActionFlags(member: Member): {
  canLogin: boolean;
  canPause: boolean;
  canReady: boolean;
  canLogout: boolean;
} {
  const inQueue = memberIn(member);

  return {
    canLogin: member.mode === 'dynamic' && !member.logged_in,
    canPause: inQueue && !member.paused,
    canReady: inQueue && member.paused,
    canLogout: member.mode === 'dynamic' && member.logged_in,
  };
}

function initials(name: string, number: string): string {
  const parts = name.trim().split(/\s+/).filter(Boolean);
  if (parts.length >= 2) {
    return `${parts[0][0] ?? ''}${parts[1][0] ?? ''}`.toUpperCase();
  }
  return (name.trim() || number).slice(0, 2).toUpperCase();
}

export function PortalAgentDesk({
  queues,
  extensionId,
  presenceByExt,
  busy,
  onAct,
  onActAll,
  reasonLabel,
  t,
}: Props) {
  const phone = usePortalPhone();
  const [focusId, setFocusId] = useState(queues[0]?.id ?? '');
  const focus = queues.find((queue) => queue.id === focusId) ?? queues[0] ?? null;
  const mine = useMemo(() => {
    return queues.map((queue) => {
      const member = queue.members.find((row) => row.extension_id === extensionId) ?? queue.members[0];
      return { queue, member };
    }).filter((row): row is { queue: DeskQueue; member: Member } => Boolean(row.member));
  }, [queues, extensionId]);
  const focusMine = mine.find((row) => row.queue.id === focus?.id) ?? mine[0] ?? null;
  const me = focusMine?.member ?? null;
  const presenceSnap = me ? presenceOf(presenceByExt[me.extension_id.toUpperCase()]) : presenceOf(null);
  const presenceLabel = presenceSnap.custom || t(presenceSnap.labelKey);
  const state = me
    ? memberState(me, presenceByExt, focusMine?.queue)
    : 'out';
  const talking = state === 'talking' || Boolean(phone.call);
  const locked = busy !== '';
  const phonePeer = phone.call?.peer || phone.incoming?.from || '';
  const queueCaller =
    focusMine != null ? activeCallerForMember(focusMine.queue, focusMine.member) : '';
  const remote =
    !isBlankOrUnknownPeer(phonePeer, me?.number ?? '')
      ? phonePeer
      : queueCaller || phonePeer;
  const callRows = mine.filter(({ member }) => takesCalls(member));
  const canPause = callRows.some(({ member }) => memberIn(member) && !member.paused);
  const canReady = callRows.some(({ member }) => memberIn(member) && member.paused);
  const canLogout = callRows.some(({ member }) => member.mode === 'dynamic' && member.logged_in);
  const canLogin = callRows.some(({ member }) => member.mode === 'dynamic' && !member.logged_in);
  const allCount = callRows.length;

  return (
    <div className="portal-agent">
      <aside className="portal-agent-rail">
        <section className="portal-agent-me">
          <div className="portal-agent-id">
            <span className={`portal-agent-avatar is-${state}`}>{initials(me?.display_name ?? '', me?.number ?? '')}</span>
            <div>
              <strong>{me?.display_name || me?.number || t('queues.you')}</strong>
              <small>{me ? `${t('queues.col.ext')} ${me.number}` : t('queues.noext')}</small>
              <span className="portal-qd-presence" title={t('queues.col.presence.help')}>
                <span className={`portal-presence-dot is-${presenceSnap.state}`} aria-hidden="true" />
                {presenceLabel}
              </span>
            </div>
          </div>
          <span className={`portal-qd-status is-${state}`} title={t(`queues.status.${state}.help`)}>
            <span className={`portal-qd-dot is-${state}`} aria-hidden="true" />
            {stateLabel(t, state)}
            {state === 'paused' && reasonLabel(me?.paused_reason) ? ` · ${reasonLabel(me?.paused_reason)}` : ''}
          </span>
          {talking ? (
            <div className="portal-agent-livecall">
              <span>{t('agent.call.current')}</span>
              <strong>{remote || t('queues.unknown')}</strong>
            </div>
          ) : null}
          {me ? (
            <div className="portal-agent-global">
              <small>{t('queues.all')}</small>
              <QueueActions
                canLogin={canLogin}
                canPause={canPause}
                canReady={canReady}
                canLogout={canLogout}
                locked={locked}
                scope="all"
                onLogin={() => onActAll('login', me, allCount)}
                onPause={() => onActAll('pause', me, allCount)}
                onReady={() => onActAll('unpause', me, allCount)}
                onLogout={() => onActAll('logout', me, allCount)}
                t={t}
              />
            </div>
          ) : null}
        </section>

        <section>
          <h2>{t('agent.queues')}</h2>
          <ul className="portal-agent-qs">
            {mine.map(({ queue, member }) => {
              const flags = queueActionFlags(member);
              return (
                <li key={queue.id} className={queue.id === focus?.id ? 'is-active' : undefined}>
                  <button type="button" className="portal-agent-qpick" onClick={() => setFocusId(queue.id)}>
                    <strong>{queue.name}</strong>
                    <small>
                      {queue.number}
                      {' · '}
                      {t('queues.waiting', { count: String(queue.waiting) })}
                      {member.paused && reasonLabel(member.paused_reason)
                        ? ` · ${reasonLabel(member.paused_reason)}`
                        : ''}
                    </small>
                  </button>
                  <QueueActions
                    {...flags}
                    locked={locked}
                    scope="queue"
                    onLogin={() => void onAct('login', queue.id, member)}
                    onPause={() => void onAct('pause', queue.id, member)}
                    onReady={() => void onAct('unpause', queue.id, member)}
                    onLogout={() => void onAct('logout', queue.id, member)}
                    t={t}
                  />
                </li>
              );
            })}
          </ul>
        </section>

        {focus && (focus.callers ?? []).length > 0 ? (
          <section>
            <h2>{t('queues.waiting.panel')}</h2>
            <ol className="portal-qd-callers">
              {focus.callers.map((caller) => (
                <li key={caller.uniqueid ?? caller.caller}>
                  <span>{caller.caller || caller.caller_name || t('queues.unknown')}</span>
                  <small>{t('queues.position', { n: String(caller.position ?? '—') })}</small>
                </li>
              ))}
            </ol>
          </section>
        ) : null}
      </aside>

      <div className="portal-agent-stage">
        <header className="portal-agent-head">
          {talking ? (
            <div>
              <strong>{remote || t('queues.unknown')}</strong>
              <small>{t('agent.call.live')}</small>
            </div>
          ) : (
            <p className={`portal-agent-idle is-${state}`}>
              {state === 'ready' ? t('agent.idle.ready') : state === 'paused' ? t('agent.idle.paused') : t('agent.idle.out')}
            </p>
          )}
        </header>

        {phone.call ? (
          <div className="portal-agent-ctrls" role="toolbar" aria-label={t('agent.controls')}>
            <button
              type="button"
              className={`portal-agent-ctrl${phone.call.muted ? ' is-on' : ''}`}
              onClick={() => phone.setMuted(!phone.call?.muted)}
            >
              {phone.call.muted ? t('agent.unmute') : t('agent.mute')}
            </button>
            <button
              type="button"
              className={`portal-agent-ctrl${phone.call.held ? ' is-on' : ''}`}
              onClick={() => void phone.setHeld(!phone.call?.held)}
            >
              {phone.call.held ? t('agent.resume') : t('agent.hold')}
            </button>
            <button type="button" className="portal-agent-ctrl is-end" onClick={() => void phone.hangup()}>
              {t('agent.end')}
            </button>
          </div>
        ) : null}

        <div className="portal-agent-tab">
          {focus ? (
            <div className="portal-agent-qinfo">
              <strong>{focus.name}</strong>
              {focusMine ? (
                <QueueActions
                  {...queueActionFlags(focusMine.member)}
                  locked={locked}
                  scope="queue"
                  onLogin={() => void onAct('login', focusMine.queue.id, focusMine.member)}
                  onPause={() => void onAct('pause', focusMine.queue.id, focusMine.member)}
                  onReady={() => void onAct('unpause', focusMine.queue.id, focusMine.member)}
                  onLogout={() => void onAct('logout', focusMine.queue.id, focusMine.member)}
                  t={t}
                />
              ) : null}
              <div className="portal-agent-qstats">
                <div>
                  <span>{t('queues.stat.waiting')}</span>
                  <b className={`is-${waitTone(focus.waiting)}`}>{focus.waiting}</b>
                </div>
                <div>
                  <span>{t('queues.stat.answered_pct')}</span>
                  <b className={`is-${slaTone(answeredPct(focus.answered_today, focus.abandoned_today))}`}>
                    {answeredPct(focus.answered_today, focus.abandoned_today)}%
                  </b>
                </div>
                <div>
                  <span>{t('queues.stat.talking')}</span>
                  <b className="is-cyan">{focus.talking}</b>
                </div>
                <div>
                  <span>{t('queues.stat.answered_short')}</span>
                  <b className="is-good">{focus.answered_today}</b>
                </div>
              </div>
              {(focus.callers ?? []).length === 0 ? <p>{t('queues.waiting.none')}</p> : null}
            </div>
          ) : null}
        </div>
      </div>
    </div>
  );
}
