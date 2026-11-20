import { useEffect, useRef, useState, type PointerEvent as ReactPointerEvent } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Modal, Spinner } from '@captaincore/ui';

type Point = { sampled_at?: string; current?: number; inbound?: number; outbound?: number };
type LiveLeg = {
  caller_number?: string;
  connected_number?: string;
  direction?: string;
  duration?: number;
};
type RegEvent = { id?: string; event?: string; status?: string; server_uri?: string; occurred_at?: string };
type Detail = {
  trunk?: { name?: string; sends_register?: boolean };
  live?: { current?: number; inbound?: number; outbound?: number; utilization?: number | null; channels?: LiveLeg[] };
  history?: Point[];
  peak?: { peak?: number; at?: string | null; calls?: Array<{ source?: string; destination?: string; billsec?: number; start_at?: string; linkedid?: string }> };
  pattern?: { hours?: Array<{ hour: number; average: number }>; weekdays?: Array<{ weekday: number; average: number }> };
  registration?: { sends?: boolean; status?: string | null; updated_at?: string | null; events?: RegEvent[] };
};

function formatWhen(raw?: string | null): string {
  if (!raw) return '—';
  const d = new Date(raw.includes('T') ? raw : raw.replace(' ', 'T'));
  if (Number.isNaN(d.getTime())) return raw;
  return d.toLocaleString(undefined, {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

const WEEKDAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

export function TrunkHistoryModal({
  trunkId,
  title,
  onClose,
}: {
  trunkId: string;
  title: string;
  onClose: () => void;
}): React.ReactElement {
  const t = useT('endpointwatch');
  const [range, setRange] = useState<'24h' | '7d' | '30d'>('24h');
  const [detail, setDetail] = useState<Detail | null>(null);
  const [filterBusy, setFilterBusy] = useState(true);
  const [hover, setHover] = useState<{ point: Point; x: number; y: number } | null>(null);
  const chartRef = useRef<HTMLDivElement | null>(null);

  useEffect(() => {
    let cancelled = false;
    setFilterBusy(true);
    void (async () => {
      try {
        const res = await api('GET', `/api/v1/endpointwatch/trunks/${encodeURIComponent(trunkId)}/history?range=${range}`);
        if (!cancelled && res.ok) {
          setDetail(res.data as Detail);
        }
      } finally {
        if (!cancelled) {
          setFilterBusy(false);
        }
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [trunkId, range]);

  const history = detail?.history ?? [];
  const max = Math.max(1, ...history.map((p) => Number(p.current ?? 0)));

  function onBar(pt: Point, e: ReactPointerEvent<HTMLDivElement>): void {
    const box = chartRef.current?.getBoundingClientRect();
    setHover({
      point: pt,
      x: box ? e.clientX - box.left : e.clientX,
      y: box ? e.clientY - box.top : e.clientY,
    });
  }

  return (
    <Modal size="lg" title={title} onClose={onClose}>
      <div className="ew-range" role="group" aria-label={t('section.history')}>
        {(['24h', '7d', '30d'] as const).map((r) => (
          <button
            key={r}
            type="button"
            className={range === r ? 'is-active' : undefined}
            disabled={filterBusy}
            onClick={() => setRange(r)}
          >
            {t(`range.${r}`)}
          </button>
        ))}
        {filterBusy ? (
          <span className="ew-range-busy" role="status" aria-live="polite">
            <Spinner />
            {t('filter.applying')}
          </span>
        ) : null}
      </div>
      <div className={filterBusy ? 'ew-history-body is-busy' : 'ew-history-body'} aria-busy={filterBusy}>
      <div className="ew-kpis" aria-label={t('kpi.trunk_now')}>
        <div className="ew-kpi is-ok">
          <span className="ew-kpi-label">{t('kpi.trunk_now')}</span>
          <strong>{detail?.live?.current ?? 0}</strong>
        </div>
        <div className="ew-kpi">
          <span className="ew-kpi-label">{t('kpi.trunk_in')}</span>
          <strong>{detail?.live?.inbound ?? 0}</strong>
        </div>
        <div className="ew-kpi">
          <span className="ew-kpi-label">{t('kpi.trunk_out')}</span>
          <strong>{detail?.live?.outbound ?? 0}</strong>
        </div>
        <div className="ew-kpi is-warn">
          <span className="ew-kpi-label">{t('kpi.trunk_peak')}</span>
          <strong>{detail?.peak?.peak ?? 0}</strong>
        </div>
      </div>
      {detail?.peak?.at ? (
        <p className="ew-muted">{t('trunk.busiest', { when: formatWhen(detail.peak.at) })}</p>
      ) : null}
      {detail?.registration?.sends ? (
        <div className="ew-trunk-reg">
          <h3 className="ew-muted">{t('section.trunk_registration')}</h3>
          <p className="ew-muted">
            {t(`trunk.reg.${detail.registration.status || 'unregistered'}`)}
            {detail.registration.updated_at ? ` · ${formatWhen(detail.registration.updated_at)}` : ''}
          </p>
          {(detail.registration.events ?? []).length === 0 ? (
            <p className="ew-muted">{t('trunk.reg.none')}</p>
          ) : (
            <ul className="ew-leg-list">
              {(detail.registration.events ?? []).map((ev) => (
                <li key={ev.id || `${ev.occurred_at}-${ev.event}`}>
                  <span className={`ew-status ${ev.status === 'registered' ? 'is-online' : 'is-offline'}`}>
                    {t(`trunk.reg.event.${ev.event || ev.status || 'unreg'}`)}
                  </span>
                  {' · '}
                  {formatWhen(ev.occurred_at)}
                  {ev.server_uri ? ` · ${ev.server_uri}` : ''}
                </li>
              ))}
            </ul>
          )}
        </div>
      ) : null}
      <div
        ref={chartRef}
        className="ew-chart"
        role="img"
        aria-label={t('section.history')}
        onPointerLeave={() => setHover(null)}
      >
        {history.length === 0 ? (
          <p className="ew-muted">{t('empty.no_trunk_traffic')}</p>
        ) : (
          history.map((pt, i) => (
            <div
              key={`${pt.sampled_at}-${i}`}
              className="ew-bar"
              style={{ height: `${Math.max(4, Math.round((Number(pt.current ?? 0) / max) * 100))}%` }}
              onPointerEnter={(e) => onBar(pt, e)}
              onPointerMove={(e) => onBar(pt, e)}
            />
          ))
        )}
        {hover ? (
          <div className="ew-chart-tip" style={{ left: hover.x, top: hover.y }} role="tooltip">
            <div className="ew-chart-tip-when">{formatWhen(hover.point.sampled_at)}</div>
            <div>
              {t('kpi.trunk_now')}: <strong>{hover.point.current ?? 0}</strong>
            </div>
            <div>
              {t('kpi.trunk_in')}: <strong>{hover.point.inbound ?? 0}</strong>
            </div>
            <div>
              {t('kpi.trunk_out')}: <strong>{hover.point.outbound ?? 0}</strong>
            </div>
          </div>
        ) : null}
        {filterBusy ? (
          <div className="ew-chart-busy" role="status">
            <Spinner />
            {t('filter.applying')}
          </div>
        ) : null}
      </div>
      {(detail?.live?.channels ?? []).length > 0 ? (
        <div>
          <h3 className="ew-muted">{t('section.on_a_call')}</h3>
          <ul className="ew-leg-list">
            {(detail?.live?.channels ?? []).map((leg, i) => (
              <li key={i}>
                {leg.caller_number || '—'} → {leg.connected_number || '—'} · {leg.direction || '—'} · {leg.duration ?? 0}s
              </li>
            ))}
          </ul>
        </div>
      ) : null}
      {(detail?.peak?.calls ?? []).length > 0 ? (
        <div>
          <h3 className="ew-muted">{t('section.busy_calls')}</h3>
          <ul className="ew-leg-list">
            {(detail?.peak?.calls ?? []).map((call, i) => (
              <li key={call.linkedid || i}>
                {call.source || '—'} → {call.destination || '—'} · {call.billsec ?? 0}s · {formatWhen(call.start_at)}
              </li>
            ))}
          </ul>
        </div>
      ) : null}
      {detail?.pattern ? (
        <div className="ew-pattern">
          <div>
            <h3 className="ew-muted">{t('section.typical_hour')}</h3>
            <div className="ew-mini-bars">
              {(detail.pattern.hours ?? []).map((h) => (
                <div key={h.hour} className="ew-mini-bar" title={`${h.hour}:00 · ${h.average}`} style={{ height: `${Math.max(8, Math.min(72, h.average * 8))}px` }}>
                  <span>{h.hour}</span>
                </div>
              ))}
            </div>
          </div>
          <div>
            <h3 className="ew-muted">{t('section.typical_weekday')}</h3>
            <div className="ew-mini-bars">
              {(detail.pattern.weekdays ?? []).map((d) => (
                <div key={d.weekday} className="ew-mini-bar" title={`${WEEKDAYS[d.weekday] ?? d.weekday} · ${d.average}`} style={{ height: `${Math.max(8, Math.min(72, d.average * 8))}px` }}>
                  <span>{WEEKDAYS[d.weekday] ?? d.weekday}</span>
                </div>
              ))}
            </div>
          </div>
        </div>
      ) : null}
      </div>
    </Modal>
  );
}
