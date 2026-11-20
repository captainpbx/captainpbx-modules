import { useEffect, useMemo, useRef, useState } from 'react';
import { HelpTip } from '@captaincore/ui';
import { blfLamp, blfLampTitle, type PresenceSnap } from './usePortalPresence';
import {
  STATE_ORDER,
  abandonTone,
  answeredPct,
  collectStaff,
  deskCallerLabel,
  formatWait,
  isBusyQueue,
  longestWaitTone,
  memberIn,
  presenceOf,
  queueHeat,
  queuePaused,
  queueReady,
  queueTalking,
  readyTone,
  slaTone,
  stateLabel,
  takesCalls,
  waitTone,
  type AgentFilter,
  type AgentState,
  type DeskQueue,
  type Member,
  type StaffRow,
  type Tone,
} from './portalDesk';
import { moveWaitingIndex, parseQueueTimestamp, waitSecondsSince, type WaitingCallerRow } from './waitingCallers';

type SortKey = 'status' | 'name' | 'ext';
type ViewMode = 'table' | 'grid';

type Props = {
  queues: DeskQueue[];
  presenceByExt: Record<string, PresenceSnap>;
  busy: string;
  canCoach?: boolean;
  onAct: (action: string, queueId: string, member: Member) => Promise<void>;
  onCoach?: (mode: 'listen' | 'whisper' | 'barge', queueId: string, member: Member) => Promise<void>;
  onReorderWaiting?: (queueId: string, uniqueids: string[]) => Promise<void>;
  onAssignWaiting?: (queueId: string, uniqueid: string, extensionId: string) => Promise<void>;
  reasonLabel: (code?: string | null) => string;
  clock: string;
  t: (key: string, vars?: Record<string, string | number>) => string;
};

function toneClass(tone: Tone): string {
  return `is-${tone}`;
}

function AgentActions({
  row,
  busy,
  canCoach,
  onAct,
  onCoach,
  t,
}: {
  row: StaffRow;
  busy: string;
  canCoach?: boolean;
  onAct: (action: string, queueId: string, member: Member) => Promise<void>;
  onCoach?: (mode: 'listen' | 'whisper' | 'barge', queueId: string, member: Member) => Promise<void>;
  t: (key: string, vars?: Record<string, string | number>) => string;
}) {
  const { member, queue, state } = row;
  const locked = busy !== '';
  if (!takesCalls(member)) {
    return <span className="portal-qd-dash">—</span>;
  }
  const onCall = state === 'talking';
  return (
    <div className="portal-qd-acts">
      {canCoach && onCoach && memberIn(member) ? (
        <>
          <button
            type="button"
            className="portal-qd-act is-cyan"
            disabled={locked || !onCall}
            title={onCall ? t('queues.coach.listen.help') : t('queues.coach.need_call')}
            onClick={() => void onCoach('listen', queue.id, member)}
          >
            {t('queues.coach.listen')}
          </button>
          <button
            type="button"
            className="portal-qd-act is-cyan"
            disabled={locked || !onCall}
            title={onCall ? t('queues.coach.whisper.help') : t('queues.coach.need_call')}
            onClick={() => void onCoach('whisper', queue.id, member)}
          >
            {t('queues.coach.whisper')}
          </button>
          <button
            type="button"
            className="portal-qd-act is-hot"
            disabled={locked || !onCall}
            title={onCall ? t('queues.coach.barge.help') : t('queues.coach.need_call')}
            onClick={() => void onCoach('barge', queue.id, member)}
          >
            {t('queues.coach.barge')}
          </button>
        </>
      ) : null}
      {member.mode === 'dynamic' ? (
        <button
          type="button"
          className={`portal-qd-act ${member.logged_in ? 'is-muted' : 'is-good'}`}
          disabled={locked}
          onClick={() => void onAct(member.logged_in ? 'logout' : 'login', queue.id, member)}
        >
          {member.logged_in ? t('queues.logout') : t('queues.login')}
        </button>
      ) : null}
      {memberIn(member) ? (
        <button
          type="button"
          className={`portal-qd-act ${member.paused ? 'is-good' : 'is-paused'}`}
          disabled={locked}
          onClick={() => void onAct(member.paused ? 'unpause' : 'pause', queue.id, member)}
        >
          {member.paused ? t('queues.ready') : t('queues.pause')}
        </button>
      ) : null}
    </div>
  );
}

function StatusBadge({
  state,
  reason,
  t,
}: {
  state: AgentState;
  reason?: string;
  t: (key: string, vars?: Record<string, string | number>) => string;
}) {
  return (
    <span className={`portal-qd-status is-${state}`} title={t(`queues.status.${state}.help`)}>
      <span className={`portal-qd-dot is-${state}`} aria-hidden="true" />
      {stateLabel(t, state)}
      {reason ? <em className="portal-qd-status-reason"> · {reason}</em> : null}
    </span>
  );
}

function PresenceCell({
  snap,
  t,
}: {
  snap?: PresenceSnap;
  t: (key: string, vars?: Record<string, string | number>) => string;
}) {
  const p = presenceOf(snap);
  const lamp = blfLamp(snap) || p.state;
  const label =
    blfLampTitle(snap, {
      ringing: t('phone.blf_ringing'),
      inCall: t('phone.in_call'),
      hold: t('phone.held'),
      fallback: p.custom || t(p.labelKey),
    }) ||
    p.custom ||
    t(p.labelKey);
  return (
    <span className="portal-qd-presence" title={t('queues.col.presence.help')}>
      <span className={`portal-presence-dot is-${lamp}`} aria-hidden="true" />
      {label}
    </span>
  );
}

export function PortalSupervisorDesk({
  queues,
  presenceByExt,
  busy,
  canCoach = false,
  onAct,
  onCoach,
  onReorderWaiting,
  onAssignWaiting,
  reasonLabel,
  clock,
  t,
}: Props) {
  const [selectedId, setSelectedId] = useState('');
  const [filter, setFilter] = useState<AgentFilter>('all');
  const [query, setQuery] = useState('');
  const [sortBy, setSortBy] = useState<SortKey>('status');
  const [viewMode, setViewMode] = useState<ViewMode>('table');
  const [queueQuery, setQueueQuery] = useState('');
  const [dragUid, setDragUid] = useState<string | null>(null);
  const [dropUid, setDropUid] = useState<string | null>(null);
  const [optimisticOrder, setOptimisticOrder] = useState<string[] | null>(null);
  const dragCommittedRef = useRef(false);
  const [assignFor, setAssignFor] = useState<WaitingCallerRow | null>(null);
  const [now, setNow] = useState(() => Date.now());

  // Tick every second so per-caller wait clocks keep advancing between live polls.
  useEffect(() => {
    const id = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(id);
  }, []);

  const selected = queues.find((queue) => queue.id === selectedId) ?? null;
  const qNeedle = queueQuery.trim().toLowerCase();
  const rail = useMemo(
    () =>
      queues
        .filter((queue) => qNeedle === '' || `${queue.name} ${queue.number}`.toLowerCase().includes(qNeedle))
        .sort((a, b) => b.waiting - a.waiting || a.name.localeCompare(b.name)),
    [queues, qNeedle],
  );

  const totals = useMemo(() => {
    let waiting = 0;
    let answered = 0;
    let abandoned = 0;
    let longest = 0;
    const staff = collectStaff(queues, presenceByExt, '');
    let busy = 0;
    for (const queue of queues) {
      waiting += queue.waiting;
      answered += queue.answered_today;
      abandoned += queue.abandoned_today;
      longest = Math.max(longest, queue.longest_wait ?? 0);
      const ready = queueReady(queue, presenceByExt);
      if (isBusyQueue(queue, ready, queue.longest_wait ?? 0)) {
        ++busy;
      }
    }
    return {
      waiting,
      answered,
      abandoned,
      longest,
      sla: answeredPct(answered, abandoned),
      ready: staff.filter((row) => row.state === 'ready').length,
      talking: staff.filter((row) => row.state === 'talking').length,
      paused: staff.filter((row) => row.state === 'paused').length,
      agents: staff.filter((row) => takesCalls(row.member)).length,
      busy,
    };
  }, [queues, presenceByExt]);

  const shown = useMemo(() => {
    const needle = query.trim().toLowerCase();
    const rows = collectStaff(queues, presenceByExt, selectedId).filter((row) => {
      if (filter !== 'all' && row.state !== filter) {
        return false;
      }
      if (needle === '') {
        return true;
      }
      const hay = `${row.member.number} ${row.member.display_name} ${row.queue.name} ${row.queue.number}`;
      return hay.toLowerCase().includes(needle);
    });
    rows.sort((a, b) => {
      if (sortBy === 'name') {
        return a.member.display_name.localeCompare(b.member.display_name) || a.member.number.localeCompare(b.member.number);
      }
      if (sortBy === 'ext') {
        return a.member.number.localeCompare(b.member.number);
      }
      return STATE_ORDER[a.state] - STATE_ORDER[b.state] || a.member.number.localeCompare(b.member.number);
    });
    return rows;
  }, [queues, presenceByExt, selectedId, filter, query, sortBy]);

  const callers = useMemo((): WaitingCallerRow[] => {
    const source = selected ? [selected] : queues;
    const rows: WaitingCallerRow[] = [];
    for (const queue of source) {
      for (const caller of queue.callers ?? []) {
        const uid = String(caller.uniqueid || '').trim();
        if (uid === '') {
          continue;
        }
        rows.push({
          uniqueid: uid,
          caller: String(caller.caller || ''),
          caller_name: String(caller.caller_name || ''),
          queueId: queue.id,
          queueName: queue.name,
          position: caller.position,
          priority: caller.priority,
          joined_at: caller.joined_at,
          key: `${queue.id}:${uid}`,
        });
      }
    }
    // Offer order: higher QUEUE_PRIO first, then earlier join. Do not trust AMI Position alone
    // (reorder / ringall can leave duplicate or stale positions).
    rows.sort((a, b) => {
      const pr = (b.priority ?? 0) - (a.priority ?? 0);
      if (pr !== 0) {
        return pr;
      }
      const ta = parseQueueTimestamp(a.joined_at);
      const tb = parseQueueTimestamp(b.joined_at);
      if (Number.isFinite(ta) && Number.isFinite(tb) && ta !== tb) {
        return ta - tb;
      }
      return a.uniqueid.localeCompare(b.uniqueid);
    });
    return rows.map((row, index) => ({ ...row, position: index + 1 }));
  }, [queues, selected]);

  const displayCallers = useMemo((): WaitingCallerRow[] => {
    if (!optimisticOrder || optimisticOrder.length === 0) {
      return callers;
    }
    const byId = new Map(callers.map((row) => [row.uniqueid, row]));
    if (optimisticOrder.length !== callers.length || optimisticOrder.some((id) => !byId.has(id))) {
      return callers;
    }
    return optimisticOrder.map((id, index) => {
      const row = byId.get(id)!;
      return { ...row, position: index + 1 };
    });
  }, [callers, optimisticOrder]);

  const callerIdsKey = callers.map((row) => row.uniqueid).join('\0');
  useEffect(() => {
    setOptimisticOrder(null);
  }, [callerIdsKey]);

  /** Reorder needs one queue: selected rail card, or every waiting row on the same queue. */
  const reorderQueueId = useMemo(() => {
    if (selected) {
      return selected.id;
    }
    if (callers.length < 2) {
      return null;
    }
    const first = callers[0]?.queueId;
    if (!first || !callers.every((row) => row.queueId === first)) {
      return null;
    }
    return first;
  }, [selected, callers]);

  const canDragWaiting = Boolean(reorderQueueId && onReorderWaiting && callers.length > 1);
  const readyForAssign = useMemo(() => {
    if (!assignFor) {
      return [] as StaffRow[];
    }
    return collectStaff(
      queues.filter((queue) => queue.id === assignFor.queueId),
      presenceByExt,
      assignFor.queueId,
    ).filter((row) => row.state === 'ready');
  }, [assignFor, queues, presenceByExt]);

  async function dropWaiting(fromUid: string, targetUid: string): Promise<void> {
    if (!reorderQueueId || !onReorderWaiting) {
      setDragUid(null);
      setDropUid(null);
      return;
    }
    // Live preview may already have moved the row under the cursor; commit the
    // visible order rather than re-deriving from/to (drop target can be self).
    const next = displayCallers.map((row) => row.uniqueid);
    const baseline = callers.map((row) => row.uniqueid);
    setDragUid(null);
    setDropUid(null);
    if (next.length < 2 || next.join('\0') === baseline.join('\0')) {
      return;
    }
    // If drop landed before any preview, apply a one-shot move.
    let order = next;
    if (fromUid && targetUid && fromUid !== targetUid && next.indexOf(fromUid) >= 0) {
      const from = next.indexOf(fromUid);
      const to = next.indexOf(targetUid);
      if (from >= 0 && to >= 0 && from !== to) {
        order = moveWaitingIndex(next, from, to);
      }
    }
    dragCommittedRef.current = true;
    setOptimisticOrder(order);
    try {
      await onReorderWaiting(reorderQueueId, order);
    } catch {
      setOptimisticOrder(null);
    }
  }

  /** Live preview while dragging so the list reflows under the cursor. */
  function previewWaitingMove(fromUid: string, targetUid: string): void {
    if (!canDragWaiting || fromUid === '' || fromUid === targetUid) {
      return;
    }
    const ids = displayCallers.map((row) => row.uniqueid);
    const from = ids.indexOf(fromUid);
    const to = ids.indexOf(targetUid);
    if (from < 0 || to < 0 || from === to) {
      return;
    }
    const next = moveWaitingIndex(ids, from, to);
    setOptimisticOrder((prev) => {
      if (prev && prev.length === next.length && prev.every((id, i) => id === next[i])) {
        return prev;
      }
      return next;
    });
    setDropUid(targetUid);
  }

  const kpis: { label: string; value: string | number; tone?: Tone }[] = [
    { label: t('queues.stat.waiting'), value: totals.waiting, tone: waitTone(totals.waiting, totals.busy > 0 ? 'hot' : totals.waiting > 0 ? 'warn' : 'calm') },
    { label: t('queues.stat.answered_pct'), value: `${totals.sla}%`, tone: slaTone(totals.sla) },
    { label: t('queues.stat.answered'), value: totals.answered.toLocaleString(), tone: 'good' },
    { label: t('queues.stat.abandoned'), value: totals.abandoned, tone: totals.abandoned > 0 ? abandonTone(totals.abandoned) : 'muted' },
    { label: t('queues.stat.ready'), value: totals.ready, tone: readyTone(totals.ready, totals.waiting) },
    { label: t('queues.stat.talking'), value: totals.talking, tone: 'cyan' },
    { label: t('queues.stat.paused'), value: totals.paused, tone: 'warn' },
    { label: t('queues.stat.agents_total'), value: totals.agents },
    { label: t('queues.stat.critical'), value: totals.busy, tone: totals.busy > 0 ? 'hot' : 'good' },
    {
      label: t('queues.stat.longest'),
      value: totals.waiting > 0 ? formatWait(totals.longest) : '—',
      tone: longestWaitTone(totals.longest, totals.waiting),
    },
  ];

  return (
    <div className="portal-qdesk">
      <div className="portal-qd-kpi">
        {kpis.map((kpi, index) => (
          <div key={kpi.label} className="portal-qd-kpi-item">
            {index === 1 || index === 4 || index === 8 ? <span className="portal-qd-kpi-rule" aria-hidden="true" /> : null}
            <span>{kpi.label}</span>
            <strong className={kpi.tone ? toneClass(kpi.tone) : undefined}>{kpi.value}</strong>
          </div>
        ))}
        <div className="portal-qd-clock">{t('queues.live_clock', { time: clock })}</div>
      </div>

      <aside className="portal-qd-rail" aria-label={t('queues.rail')}>
        <div className="portal-qd-rail-head">{t('queues.rail.count', { n: String(queues.length) })}</div>
        {queues.length > 6 ? (
          <input
            className="portal-qd-input"
            type="search"
            value={queueQuery}
            onChange={(ev) => setQueueQuery(ev.target.value)}
            placeholder={t('queues.find_queue')}
            aria-label={t('queues.find_queue')}
          />
        ) : null}
        <button
          type="button"
          className={`portal-qd-all${selectedId === '' ? ' is-active' : ''}`}
          onClick={() => setSelectedId('')}
        >
          {t('queues.all')}
        </button>
        {rail.map((queue) => {
          const sla = answeredPct(queue.answered_today, queue.abandoned_today);
          const ready = queueReady(queue, presenceByExt);
          const talking = queueTalking(queue, presenceByExt);
          const paused = queuePaused(queue, presenceByExt);
          const wait = queue.longest_wait ?? 0;
          const heat = queueHeat({
            waiting: queue.waiting,
            longestWait: wait,
            ready,
            servicelevel: queue.servicelevel,
          });
          const heatClass = heat === 'calm' ? '' : ` is-heat-${heat}`;
          return (
            <button
              key={queue.id}
              type="button"
              className={`portal-qd-qcard${queue.id === selectedId ? ' is-active' : ''}${heatClass}`}
              onClick={() => setSelectedId(queue.id === selectedId ? '' : queue.id)}
            >
              {heat === 'hot' ? <span className="portal-qd-blink" aria-hidden="true" /> : null}
              <strong>{queue.name}</strong>
              <small>{queue.number}</small>
              <span className="portal-qd-qgrid">
                <span>
                  <em>{t('queues.stat.waiting')}</em>
                  <b className={toneClass(waitTone(queue.waiting, heat))}>{queue.waiting}</b>
                </span>
                <span>
                  <em>{t('queues.stat.longest')}</em>
                  <b className={toneClass(longestWaitTone(wait, queue.waiting, queue.servicelevel))}>
                    {queue.waiting > 0 ? formatWait(wait) : '—'}
                  </b>
                </span>
                <span>
                  <em>{t('queues.stat.answered_pct')}</em>
                  <b className={toneClass(slaTone(sla))}>{sla}%</b>
                </span>
                <span>
                  <em>{t('queues.stat.avail')}</em>
                  <b className={toneClass(readyTone(ready, queue.waiting))}>{ready}</b>
                </span>
                <span>
                  <em>{t('queues.stat.talking')}</em>
                  <b className="is-cyan">{talking}</b>
                </span>
                <span>
                  <em>{t('queues.stat.paused')}</em>
                  <b className={paused > 0 ? 'is-warn' : 'is-muted'}>{paused}</b>
                </span>
              </span>
            </button>
          );
        })}
      </aside>

      <div className="portal-qd-stage">
        <div className="portal-qd-tools">
          <label className="portal-qd-search">
            <span aria-hidden="true">⌕</span>
            <input
              type="search"
              value={query}
              onChange={(ev) => setQuery(ev.target.value)}
              placeholder={t('queues.search.ph')}
              aria-label={t('queues.search')}
            />
          </label>
          <select
            value={filter}
            aria-label={t('queues.filter')}
            onChange={(ev) => setFilter(ev.target.value as AgentFilter)}
          >
            <option value="all">{t('queues.filter.all_status')}</option>
            <option value="ready">{t('queues.ready')}</option>
            <option value="ringing">{t('queues.stat.ringing')}</option>
            <option value="talking">{t('queues.stat.talking')}</option>
            <option value="paused">{t('queues.paused')}</option>
            <option value="dnd">{t('queues.stat.dnd')}</option>
            <option value="unavailable">{t('queues.stat.unavailable')}</option>
            <option value="out">{t('queues.out')}</option>
            <option value="watch">{t('queues.watch')}</option>
          </select>
          <select
            value={sortBy}
            aria-label={t('queues.sort')}
            onChange={(ev) => setSortBy(ev.target.value as SortKey)}
          >
            <option value="status">{t('queues.sort.status')}</option>
            <option value="name">{t('queues.sort.name')}</option>
            <option value="ext">{t('queues.sort.ext')}</option>
          </select>
          <div className="portal-qd-tools-end">
            <small>{t('queues.agents', { shown: String(shown.length), total: String(totals.agents) })}</small>
            <button
              type="button"
              className={viewMode === 'table' ? 'is-active' : ''}
              aria-pressed={viewMode === 'table'}
              aria-label={t('queues.view.table')}
              onClick={() => setViewMode('table')}
            >
              ☰
            </button>
            <button
              type="button"
              className={viewMode === 'grid' ? 'is-active' : ''}
              aria-pressed={viewMode === 'grid'}
              aria-label={t('queues.view.grid')}
              onClick={() => setViewMode('grid')}
            >
              ⊞
            </button>
          </div>
        </div>

        {selected ? (
          <div className="portal-qd-pills">
            <QueuePill
              label={t('queues.stat.waiting')}
              value={selected.waiting}
              tone={waitTone(selected.waiting, queueHeat({
                waiting: selected.waiting,
                longestWait: selected.longest_wait ?? 0,
                ready: queueReady(selected, presenceByExt),
                servicelevel: selected.servicelevel,
              }))}
            />
            <QueuePill
              label={t('queues.stat.longest')}
              value={selected.waiting > 0 ? formatWait(selected.longest_wait ?? 0) : '—'}
              tone={longestWaitTone(selected.longest_wait ?? 0, selected.waiting, selected.servicelevel)}
            />
            <QueuePill
              label={t('queues.stat.answered_pct')}
              value={`${answeredPct(selected.answered_today, selected.abandoned_today)}%`}
              tone={slaTone(answeredPct(selected.answered_today, selected.abandoned_today))}
            />
            <QueuePill label={t('queues.stat.answered_short')} value={selected.answered_today} tone="good" />
            <QueuePill
              label={t('queues.stat.abandoned_short')}
              value={selected.abandoned_today}
              tone={selected.abandoned_today > 0 ? abandonTone(selected.abandoned_today) : 'muted'}
            />
            <QueuePill
              label={t('queues.stat.ready')}
              value={queueReady(selected, presenceByExt)}
              tone={readyTone(queueReady(selected, presenceByExt), selected.waiting)}
            />
            <QueuePill
              label={t('queues.stat.talking')}
              value={queueTalking(selected, presenceByExt)}
              tone="cyan"
            />
          </div>
        ) : null}

        {callers.length > 0 ? (
          <div className="portal-qd-waiting" aria-label={t('queues.waiting.panel')}>
            <div className="portal-qd-waiting-head">
              <strong>{t('queues.waiting.panel')}</strong>
              {canDragWaiting ? <small>{t('queues.waiting.drag_hint')}</small> : null}
              {!canDragWaiting && callers.length > 1 ? (
                <small>{t('queues.waiting.select_queue')}</small>
              ) : null}
            </div>
            <ol className="portal-qd-callers is-waiting-list">
              {displayCallers.map((caller) => (
                <li
                  key={caller.key}
                  className={[
                    dragUid === caller.uniqueid ? 'is-dragging' : '',
                    dropUid === caller.uniqueid && dragUid && dragUid !== caller.uniqueid ? 'is-drop-target' : '',
                  ]
                    .filter(Boolean)
                    .join(' ')}
                  draggable={canDragWaiting}
                  onDragStart={(ev) => {
                    if (!canDragWaiting) {
                      return;
                    }
                    // Firefox requires setData or drop never fires.
                    ev.dataTransfer.setData('text/plain', caller.uniqueid);
                    ev.dataTransfer.effectAllowed = 'move';
                    dragCommittedRef.current = false;
                    setDragUid(caller.uniqueid);
                    setDropUid(null);
                  }}
                  onDragEnter={(ev) => {
                    if (!canDragWaiting || !dragUid || dragUid === caller.uniqueid) {
                      return;
                    }
                    ev.preventDefault();
                    previewWaitingMove(dragUid, caller.uniqueid);
                  }}
                  onDragOver={(ev) => {
                    if (!canDragWaiting) {
                      return;
                    }
                    ev.preventDefault();
                    ev.dataTransfer.dropEffect = 'move';
                    if (dragUid && dragUid !== caller.uniqueid) {
                      previewWaitingMove(dragUid, caller.uniqueid);
                    }
                  }}
                  onDrop={(ev) => {
                    ev.preventDefault();
                    const fromUid = ev.dataTransfer.getData('text/plain') || dragUid || '';
                    void dropWaiting(fromUid, caller.uniqueid);
                  }}
                  onDragEnd={() => {
                    if (!dragCommittedRef.current) {
                      setOptimisticOrder(null);
                    }
                    dragCommittedRef.current = false;
                    setDragUid(null);
                    setDropUid(null);
                  }}
                >
                  <span className="portal-qd-wait-main">
                    <span className="portal-qd-wait-title">
                      {canDragWaiting ? <span className="portal-qd-drag" aria-hidden="true">⋮⋮</span> : null}
                      <strong>
                        {caller.caller_name && caller.caller && caller.caller_name !== caller.caller
                          ? `${caller.caller_name} (${caller.caller})`
                          : caller.caller || caller.caller_name || t('queues.unknown')}
                      </strong>
                    </span>
                    <small>
                      {caller.queueName}
                      {' · '}
                      {t('queues.position', { n: String(caller.position ?? '—') })}
                      {' · '}
                      {formatWait(waitSecondsSince(caller.joined_at, now))}
                    </small>
                  </span>
                  {onAssignWaiting && (selected || reorderQueueId === caller.queueId) ? (
                    <button
                      type="button"
                      className="portal-qd-act is-cyan"
                      disabled={busy !== ''}
                      onClick={() => setAssignFor(caller)}
                    >
                      {t('queues.waiting.assign')}
                    </button>
                  ) : null}
                </li>
              ))}
            </ol>
          </div>
        ) : null}

        {assignFor ? (
          <div className="portal-qdesk-modal" role="dialog" aria-modal="true" aria-label={t('queues.waiting.assign_title')}>
            <div className="portal-qdesk-modal-card">
              <h2>{t('queues.waiting.assign_title')}</h2>
              <p>
                {t('queues.waiting.assign_lede', {
                  caller: assignFor.caller || t('queues.unknown'),
                })}
              </p>
              {readyForAssign.length === 0 ? (
                <p className="portal-qd-muted">{t('queues.waiting.no_ready')}</p>
              ) : (
                <ul className="portal-qd-assign-list">
                  {readyForAssign.map((row) => (
                    <li key={row.key}>
                      <button
                        type="button"
                        disabled={busy !== ''}
                        onClick={() => {
                          const target = assignFor;
                          setAssignFor(null);
                          if (onAssignWaiting) {
                            void onAssignWaiting(target.queueId, target.uniqueid, row.member.extension_id);
                          }
                        }}
                      >
                        <strong>{row.member.display_name || row.member.number}</strong>
                        <small>{row.member.number}</small>
                      </button>
                    </li>
                  ))}
                </ul>
              )}
              <button type="button" className="portal-qd-act is-muted" onClick={() => setAssignFor(null)}>
                {t('queues.reason.cancel')}
              </button>
            </div>
          </div>
        ) : null}

        <div className="portal-qd-body">
            {viewMode === 'table' ? (
              <table className="portal-qd-table">
                <thead>
                  <tr>
                    <th>{t('queues.col.agent')}</th>
                    <th>
                      <span className="portal-qd-colhead">
                        {t('queues.col.presence')}
                        <HelpTip float label={t('queues.col.presence')} help={t('queues.col.presence.help')} />
                      </span>
                    </th>
                    <th>{t('queues.col.ext')}</th>
                    <th>{t('queues.col.queue')}</th>
                    <th>
                      <span className="portal-qd-colhead">
                        {t('queues.col.status')}
                        <HelpTip float label={t('queues.col.status')} help={t('queues.col.status.help')} />
                      </span>
                    </th>
                    <th>{t('queues.col.caller')}</th>
                    <th>{t('queues.col.actions')}</th>
                  </tr>
                </thead>
                <tbody>
                  {shown.map((row) => (
                    <tr key={row.key} className={`is-${row.state}`}>
                      <td>
                        <strong>{row.member.display_name || row.member.number}</strong>
                      </td>
                      <td>
                        <PresenceCell
                          snap={presenceByExt[row.member.extension_id.toUpperCase()]}
                          t={t}
                        />
                      </td>
                      <td className="is-mono">{row.member.number}</td>
                      <td>{row.queue.name}</td>
                      <td>
                        <StatusBadge
                          state={row.state}
                          reason={
                            row.state === 'paused' ? reasonLabel(row.member.paused_reason) || undefined : undefined
                          }
                          t={t}
                        />
                      </td>
                      <td className="is-mono">
                        {deskCallerLabel(row.queue, row.member, row.state, t('queues.unknown'))}
                      </td>
                      <td>
                        <AgentActions row={row} busy={busy} canCoach={canCoach} onAct={onAct} onCoach={onCoach} t={t} />
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            ) : (
              <ul className="portal-qd-grid">
                {shown.map((row) => (
                  <li key={row.key} className={`is-${row.state}`}>
                    <strong>{row.member.display_name || row.member.number}</strong>
                    <small>
                      {row.member.number}
                      {' · '}
                      {row.queue.name}
                    </small>
                    <PresenceCell
                      snap={presenceByExt[row.member.extension_id.toUpperCase()]}
                      t={t}
                    />
                    <StatusBadge
                      state={row.state}
                      reason={
                        row.state === 'paused' ? reasonLabel(row.member.paused_reason) || undefined : undefined
                      }
                      t={t}
                    />
                    {(() => {
                      const label = deskCallerLabel(row.queue, row.member, row.state, t('queues.unknown'));
                      return label !== '—' ? <em className="is-mono">{label}</em> : null;
                    })()}
                    <div>
                      <AgentActions row={row} busy={busy} canCoach={canCoach} onAct={onAct} onCoach={onCoach} t={t} />
                    </div>
                  </li>
                ))}
              </ul>
            )}
        </div>
      </div>
    </div>
  );
}

function QueuePill({ label, value, tone }: { label: string; value: string | number; tone?: Tone }) {
  return (
    <div>
      <span>{label}</span>
      <strong className={tone ? toneClass(tone) : undefined}>{value}</strong>
    </div>
  );
}
