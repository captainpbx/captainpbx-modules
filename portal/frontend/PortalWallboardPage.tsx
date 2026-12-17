import { useCallback, useEffect, useMemo, useRef, useState, type CSSProperties } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, BootSplash, EmptyState } from '@captaincore/ui';
import { isWallboardDisplay, openWallboardWindow } from './portalUser';
import { portalLoadTune } from './portalLoadTune';
import type { QueueLiveSnap } from './usePortalPresence';
import {
  abandonPct,
  answeredPct,
  applyLive,
  formatWait,
  longestWaitSeconds,
  longestWaitTone,
  queueHeat,
  readyTone,
  slaTone,
  tickLongestWait,
  waitPressurePct,
  waitTone,
  type DeskQueue,
  type Tone,
} from './portalDesk';

type BoardQueue = DeskQueue;

type Props = {
  liveQueues?: Record<string, QueueLiveSnap>;
  connected?: boolean;
  display?: boolean;
};

function errText(data: Record<string, unknown>): string {
  return typeof data.error === 'string' && data.error !== '' ? data.error : 'load_failed';
}

function toneClass(tone?: Tone): string | undefined {
  return tone ? `is-${tone}` : undefined;
}

function localTimezone(): string {
  try {
    return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
  } catch {
    return 'UTC';
  }
}

function clockInZone(now: number, timezone: string): { time: string; date: string; zone: string; iso: string } {
  const stamp = new Date(now);
  const iso = stamp.toISOString();
  try {
    const parts = new Intl.DateTimeFormat(undefined, {
      timeZone: timezone,
      timeZoneName: 'short',
      hour: '2-digit',
      minute: '2-digit',
      second: '2-digit',
      hour12: false,
      weekday: 'long',
      month: 'long',
      day: 'numeric',
    }).formatToParts(stamp);
    const get = (type: Intl.DateTimeFormatPartTypes): string =>
      parts.find((part) => part.type === type)?.value ?? '';
    return {
      time: `${get('hour')}:${get('minute')}:${get('second')}`,
      date: `${get('weekday')}, ${get('month')} ${get('day')}`,
      zone: get('timeZoneName') || timezone,
      iso,
    };
  } catch {
    return {
      time: stamp.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false }),
      date: stamp.toLocaleDateString(undefined, { weekday: 'long', month: 'long', day: 'numeric' }),
      zone: timezone,
      iso,
    };
  }
}

export function shouldShowApplianceClock(browserZone: string, applianceZone: string, now = Date.now()): boolean {
  return !sameTimezone(browserZone, applianceZone, now);
}

function sameTimezone(left: string, right: string, now: number): boolean {
  if (left === right) {
    return true;
  }
  try {
    const stamp = new Date(now);
    const key = (timezone: string): string =>
      new Intl.DateTimeFormat('en-US', {
        timeZone: timezone,
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hour12: false,
        timeZoneName: 'shortOffset',
      }).format(stamp);
    return key(left) === key(right);
  } catch {
    return false;
  }
}

function LiveValue({ value, tone, large }: { value: string | number; tone?: Tone; large?: boolean }) {
  const prev = useRef(value);
  const [flash, setFlash] = useState(false);
  useEffect(() => {
    if (prev.current === value) {
      return;
    }
    prev.current = value;
    setFlash(true);
    const tick = window.setTimeout(() => setFlash(false), 700);
    return () => window.clearTimeout(tick);
  }, [value]);
  return (
    <strong className={`${toneClass(tone) ?? ''}${large ? ' is-lg' : ''}${flash ? ' is-flash' : ''}`.trim()}>
      {value}
    </strong>
  );
}

export function PortalWallboardPage({ liveQueues = {}, connected = false, display }: Props) {
  const t = useT('portal');
  const kiosk = display ?? isWallboardDisplay();
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [queues, setQueues] = useState<BoardQueue[]>([]);
  const [timezone, setTimezone] = useState('UTC');
  const [now, setNow] = useState(() => Date.now());
  const [sampledAt, setSampledAt] = useState(() => Date.now());
  const [highlight, setHighlight] = useState('');

  const load = useCallback(async () => {
    const res = await api('GET', '/api/v1/queue-command/wallboard');
    if (!res.ok) {
      setError(errText(res.data));
      return;
    }
    setError('');
    const rows = Array.isArray(res.data.queues) ? (res.data.queues as BoardQueue[]) : [];
    setQueues(
      rows.map((row) => ({
        ...row,
        callers: Array.isArray(row.callers) ? row.callers : [],
        members: Array.isArray(row.members) ? row.members : [],
        can_supervise: row.can_supervise !== false,
        my_desk: row.my_desk || 'supervisor',
      })),
    );
    setSampledAt(Date.now());
    if (typeof res.data.timezone === 'string' && res.data.timezone !== '') {
      setTimezone(res.data.timezone);
    }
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
    // When WS is down, poll as often as the desk so the TV does not freeze.
    const pollMs = connected
      ? portalLoadTune().wallboardPollMs
      : Math.min(portalLoadTune().deskPollMs, portalLoadTune().wallboardPollMs);
    const id = window.setInterval(tick, pollMs);
    const vis = (): void => {
      tick();
    };
    document.addEventListener('visibilitychange', vis);
    return () => {
      window.clearInterval(id);
      document.removeEventListener('visibilitychange', vis);
    };
  }, [load, connected]);

  useEffect(() => {
    const tick = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(tick);
  }, []);

  const liveBoard = useMemo(() => {
    return queues.map((queue) => {
      const next = applyLive(queue, liveQueues[queue.id]);
      // Conserve ready when WS bumps talking between polls (poll owns staffed counts).
      const prevTalking = Number(queue.talking || 0);
      const prevReady = Number(queue.ready ?? 0);
      const talking = Number(next.talking || 0);
      const ready = Math.max(0, prevReady + prevTalking - talking);
      return { ...next, ready };
    });
  }, [queues, liveQueues]);

  // WS frames should refresh the wait clock immediately (not wait for poll).
  useEffect(() => {
    if (Object.keys(liveQueues).length === 0) {
      return;
    }
    setSampledAt(Date.now());
  }, [liveQueues]);

  const board = useMemo(
    () =>
      liveBoard.map((queue) => {
        const fromCallers = longestWaitSeconds(queue.callers, 0, queue.waiting, now);
        return {
          ...queue,
          longest_wait:
            fromCallers > 0 ? fromCallers : tickLongestWait(queue.longest_wait ?? 0, queue.waiting, now, sampledAt),
        };
      }),
    [liveBoard, now, sampledAt],
  );

  useEffect(() => {
    const hot = board
      .filter((queue) => {
        const heat = queueHeat({
          waiting: queue.waiting,
          longestWait: queue.longest_wait ?? 0,
          ready: queue.ready ?? 0,
          servicelevel: queue.servicelevel,
        });
        return heat === 'hot' || queue.waiting > 0;
      })
      .sort((a, b) => b.waiting - a.waiting);
    if (hot.length === 0) {
      setHighlight('');
      return;
    }
    setHighlight((prev) => (hot.some((queue) => queue.id === prev) ? prev : hot[0].id));
    let i = 0;
    const tick = window.setInterval(() => {
      i = (i + 1) % hot.length;
      setHighlight(hot[i].id);
    }, 4000);
    return () => window.clearInterval(tick);
  }, [board]);

  const totals = useMemo(() => {
    const waiting = board.reduce((sum, queue) => sum + queue.waiting, 0);
    const answered = board.reduce((sum, queue) => sum + queue.answered_today, 0);
    const abandoned = board.reduce((sum, queue) => sum + queue.abandoned_today, 0);
    const talking = board.reduce((sum, queue) => sum + queue.talking, 0);
    const ready = board.reduce((sum, queue) => sum + (queue.ready ?? 0), 0);
    const paused = board.reduce((sum, queue) => sum + (queue.paused ?? 0), 0);
    const longest = board.reduce((sum, queue) => Math.max(sum, queue.longest_wait ?? 0), 0);
    const sla = answeredPct(answered, abandoned);
    const abandonRate = abandonPct(answered, abandoned);
    const heat = queueHeat({ waiting, longestWait: longest, ready, servicelevel: 60 });
    return { waiting, answered, abandoned, talking, ready, paused, longest, sla, abandonRate, heat };
  }, [board]);

  if (loading) {
    return <BootSplash embed />;
  }

  const browserZone = localTimezone();
  const local = clockInZone(now, browserZone);
  const appliance = clockInZone(now, timezone);
  const showAppliance = shouldShowApplianceClock(browserZone, timezone, now);
  const localTitle = t('wall.clock.local', { zone: local.zone });
  const applianceTitle = t('wall.clock.title', { timezone, zone: appliance.zone });

  return (
    <section className={`portal-tv${kiosk ? ' is-display' : ''}`}>
      <header className="portal-tv-top">
        <div className="portal-tv-kicker">
          <span className={`portal-tv-dot${connected ? ' is-live' : ''}`} aria-hidden="true" />
          <h1>{t('wall.title')}</h1>
          <small>{connected ? t('queues.live') : t('wall.reconnecting')}</small>
          {!kiosk ? (
            <button type="button" className="portal-tv-link" onClick={() => openWallboardWindow()}>
              {t('wall.popout')}
            </button>
          ) : null}
        </div>
        <div className="portal-tv-clock" title={localTitle}>
          <span className="portal-tv-clock-label">{t('wall.clock.you')}</span>
          <time dateTime={local.iso} aria-label={localTitle}>
            {local.time}
          </time>
          <span className="portal-tv-date">{local.date}</span>
          <span className="portal-tv-zone">{local.zone}</span>
        </div>
        {showAppliance ? (
          <div className="portal-tv-pbx" title={applianceTitle}>
            <span className="portal-tv-pbx-label">{t('wall.clock.pbx')}</span>
            <time dateTime={appliance.iso} aria-label={applianceTitle}>
              {appliance.time}
            </time>
            <span className="portal-tv-zone">{appliance.zone}</span>
          </div>
        ) : (
          <span className="portal-tv-pbx is-empty" aria-hidden="true" />
        )}
      </header>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {board.length === 0 ? <EmptyState title={t('wall.empty')}>{t('wall.empty.body')}</EmptyState> : null}
      {board.length > 0 ? (
        <>
          <div className="portal-tv-hero">
            <Hero label={t('wall.kpi.waiting')} value={totals.waiting} tone={waitTone(totals.waiting, totals.heat)} />
            <Hero
              label={t('wall.kpi.longest')}
              value={totals.waiting > 0 ? formatWait(totals.longest) : '—'}
              tone={longestWaitTone(totals.longest, totals.waiting)}
            />
            <Hero label={t('queues.stat.answered_pct')} value={`${totals.sla}%`} tone={slaTone(totals.sla)} />
            <Hero
              label={t('wall.stat.abandon_rate')}
              value={`${totals.abandonRate}%`}
              tone={totals.abandonRate > 10 ? 'hot' : totals.abandonRate > 5 ? 'warn' : 'good'}
            />
            <Hero label={t('wall.kpi.talking')} value={totals.talking} tone="cyan" />
            <Hero label={t('wall.kpi.ready')} value={totals.ready} tone={readyTone(totals.ready, totals.waiting)} />
          </div>
          <div className="portal-tv-grid" style={{ '--tv-cols': wallColumns(board.length) } as CSSProperties}>
            {board.map((queue) => {
              const sla = answeredPct(queue.answered_today, queue.abandoned_today);
              const left = abandonPct(queue.answered_today, queue.abandoned_today);
              const wait = queue.longest_wait ?? 0;
              const ready = queue.ready ?? 0;
              const paused = queue.paused ?? 0;
              const heat = queueHeat({
                waiting: queue.waiting,
                longestWait: wait,
                ready,
                servicelevel: queue.servicelevel,
              });
              const heatClass = heat === 'calm' ? '' : ` is-heat-${heat}`;
              const focus = highlight === queue.id ? ' is-focus' : '';
              const pressure = waitPressurePct(wait, queue.waiting, queue.servicelevel);
              return (
                <article
                  key={queue.id}
                  className={`portal-tv-tile${queue.waiting > 0 ? ' has-wait' : ''}${heatClass}${focus}`}
                >
                  <header>
                    <div>
                      <strong title={queue.name}>{queue.name}</strong>
                      <span>
                        {t('wall.tile.mix', {
                          ready: String(ready),
                          talking: String(queue.talking),
                          paused: String(paused),
                        })}
                      </span>
                    </div>
                    {queue.waiting > 0 && ready <= 0 ? (
                      <em>{t('wall.tile.none_ready')}</em>
                    ) : heat === 'hot' ? (
                      <em>{t('queues.priority')}</em>
                    ) : (
                      <small>{queue.number}</small>
                    )}
                  </header>
                  <div className="portal-tv-metrics">
                    <Metric label={t('queues.stat.waiting')} value={queue.waiting} tone={waitTone(queue.waiting, heat)} large />
                    <Metric
                      label={t('wall.kpi.longest')}
                      value={queue.waiting > 0 ? formatWait(wait) : '—'}
                      tone={longestWaitTone(wait, queue.waiting, queue.servicelevel)}
                      large
                    />
                    <Metric label={t('queues.stat.ready')} value={ready} tone={readyTone(ready, queue.waiting)} large />
                    <Metric label={t('queues.stat.talking')} value={queue.talking} tone="cyan" />
                    <Metric label={t('queues.stat.paused')} value={paused} tone={paused > 0 ? 'warn' : 'muted'} />
                    <Metric
                      label={t('wall.stat.abandon_rate')}
                      value={`${left}%`}
                      tone={left > 10 ? 'hot' : left > 5 ? 'warn' : 'good'}
                    />
                  </div>
                  <div className="portal-tv-bar" aria-hidden="true">
                    <span style={{ width: `${pressure}%` }} className={toneClass(heat === 'hot' ? 'hot' : heat === 'warn' ? 'warn' : undefined)} />
                  </div>
                </article>
              );
            })}
          </div>
          <div className="portal-tv-ticker" aria-hidden="true">
            <div className="portal-tv-ticker-track">
              {[...board, ...board].map((queue, index) => {
                const sla = answeredPct(queue.answered_today, queue.abandoned_today);
                const heat = queueHeat({
                  waiting: queue.waiting,
                  longestWait: queue.longest_wait ?? 0,
                  ready: queue.ready ?? 0,
                  servicelevel: queue.servicelevel,
                });
                return (
                  <span key={`${queue.id}-${index}`}>
                    <b>{queue.name}</b>
                    {' · '}
                    {t('wall.ticker.w')}: <em className={toneClass(waitTone(queue.waiting, heat))}>{queue.waiting}</em>
                    {' · '}
                    {t('wall.kpi.longest')}:{' '}
                    <em className={toneClass(longestWaitTone(queue.longest_wait ?? 0, queue.waiting, queue.servicelevel))}>
                      {queue.waiting > 0 ? formatWait(queue.longest_wait ?? 0) : '—'}
                    </em>
                    {' · '}
                    {t('wall.ticker.t')}: <em className="is-cyan">{queue.talking}</em>
                    {' · '}
                    {t('queues.stat.answered_pct')}: <em className={toneClass(slaTone(sla))}>{sla}%</em>
                    <i>│</i>
                  </span>
                );
              })}
            </div>
          </div>
        </>
      ) : null}
    </section>
  );
}

/** Cards per row, so the rows fill a wide screen with the largest cards that fit. */
export function wallColumns(queues: number): number {
  if (queues <= 3) {
    return Math.max(1, queues);
  }
  if (queues === 4) {
    return 2;
  }
  return queues <= 6 || queues === 9 ? 3 : queues <= 12 ? 4 : 5;
}

function Hero({ label, value, tone }: { label: string; value: string | number; tone?: Tone }) {
  return (
    <div>
      <span>{label}</span>
      <LiveValue value={value} tone={tone} large />
    </div>
  );
}

function Metric({
  label,
  value,
  tone,
  large,
}: {
  label: string;
  value: string | number;
  tone?: Tone;
  large?: boolean;
}) {
  return (
    <div>
      <span>{label}</span>
      <LiveValue value={value} tone={tone} large={large} />
    </div>
  );
}
