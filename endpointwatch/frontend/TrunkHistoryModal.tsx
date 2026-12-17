import { useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Chart, DataTable, Legend, Metric, Modal, RangeBar, ReportCard, ReportFrame, type ChartSeries } from '@captaincore/ui';
import { chartTime } from './geoDisplay';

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
    hour: '2-digit',
    minute: '2-digit',
  });
}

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

  const registration = detail?.registration;
  const legs = detail?.live?.channels ?? [];
  const busy = detail?.peak?.calls ?? [];
  return (
    <Modal
      size="lg"
      title={title}
      hint={detail?.peak?.at ? t('trunk.busiest', { when: formatWhen(detail.peak.at) }) : undefined}
      onClose={onClose}
    >
      <ReportFrame
        busy={filterBusy}
        range={
          <RangeBar
            presets={(['24h', '7d', '30d'] as const).map((key) => ({ key, label: t(`range.${key}`) }))}
            value={range}
            onPick={(key) => setRange(key as typeof range)}
          />
        }
        metrics={
          <>
            <Metric label={t('kpi.trunk_now')} value={detail?.live?.current ?? 0} />
            <Metric label={t('kpi.trunk_in')} value={detail?.live?.inbound ?? 0} />
            <Metric label={t('kpi.trunk_out')} value={detail?.live?.outbound ?? 0} />
            <Metric label={t('kpi.trunk_peak')} value={detail?.peak?.peak ?? 0} />
          </>
        }
        picture={
          <>
            <ReportCard wide title={t('section.trunk_call_history_one')}>
              <TrunkChart points={detail?.history ?? []} />
            </ReportCard>
            {detail?.pattern ? (
              <>
                <ReportCard title={t('section.typical_hour')}>
                  <AverageChart
                    label={t('section.typical_hour')}
                    points={(detail.pattern.hours ?? []).map((h) => [`${String(h.hour).padStart(2, '0')}:00`, h.average])}
                  />
                </ReportCard>
                <ReportCard title={t('section.typical_weekday')}>
                  <AverageChart
                    label={t('section.typical_weekday')}
                    points={(detail.pattern.weekdays ?? []).map((d) => [weekday(d.weekday), d.average])}
                  />
                </ReportCard>
              </>
            ) : null}
          </>
        }
      >
        {registration?.sends ? (
          <DataTable
            title={t('section.trunk_registration')}
            tools={
              <span className={`ax-status ${registration.status === 'registered' ? 'is-ok' : 'is-bad'}`}>
                {t(`trunk.reg.${registration.status || 'unregistered'}`)}
                {registration.updated_at ? `, ${formatWhen(registration.updated_at)}` : ''}
              </span>
            }
            label={t('section.trunk_registration')}
            rows={registration.events ?? []}
            rowKey={(ev) => ev.id || `${ev.occurred_at}-${ev.event}`}
            empty={<p>{t('trunk.reg.none')}</p>}
            columns={[
              { key: 'when', label: t('reg.col.when'), render: (ev) => formatWhen(ev.occurred_at) },
              {
                key: 'what',
                label: t('reg.col.what'),
                render: (ev) => (
                  <span className={`ax-status ${ev.status === 'registered' ? 'is-ok' : 'is-bad'}`}>
                    {t(`trunk.reg.event.${ev.event || ev.status || 'unreg'}`)}
                  </span>
                ),
              },
              { key: 'server', label: t('col.server'), render: (ev) => ev.server_uri || '—' },
            ]}
          />
        ) : null}
        {legs.length > 0 ? (
          <DataTable
            title={t('section.on_a_call')}
            label={t('section.on_a_call')}
            rows={legs.map((leg, i) => ({ ...leg, key: String(i) }))}
            rowKey={(leg) => leg.key}
            columns={[
              { key: 'from', label: t('col.from'), render: (leg) => leg.caller_number || '—' },
              { key: 'to', label: t('col.to'), render: (leg) => leg.connected_number || '—' },
              { key: 'direction', label: t('col.direction'), render: (leg) => leg.direction || '—' },
              { key: 'length', label: t('col.length'), align: 'end', render: (leg) => clock(leg.duration) },
            ]}
          />
        ) : null}
        {busy.length > 0 ? (
          <DataTable
            title={t('section.busy_calls')}
            label={t('section.busy_calls')}
            rows={busy.map((call, i) => ({ ...call, key: call.linkedid || String(i) }))}
            rowKey={(call) => call.key}
            columns={[
              { key: 'when', label: t('reg.col.when'), render: (call) => formatWhen(call.start_at) },
              { key: 'from', label: t('col.from'), render: (call) => call.source || '—' },
              { key: 'to', label: t('col.to'), render: (call) => call.destination || '—' },
              { key: 'length', label: t('col.length'), align: 'end', render: (call) => clock(call.billsec) },
            ]}
          />
        ) : null}
      </ReportFrame>
    </Modal>
  );
}

function clock(seconds = 0): string {
  return `${Math.floor(seconds / 60)}:${String(Math.floor(seconds % 60)).padStart(2, '0')}`;
}

/** Day 0 is Sunday. 2026-11-01 was one. */
function weekday(day: number): string {
  return new Date(Date.UTC(2026, 10, 1 + day)).toLocaleDateString(undefined, { weekday: 'short', timeZone: 'UTC' });
}

function AverageChart({ label, points }: { label: string; points: Array<[string, number]> }) {
  const t = useT('endpointwatch');
  return (
    <Chart
      label={label}
      days={points.map(([name]) => name)}
      series={[{ key: 'average', label: t('kpi.average'), tone: 'a', values: Object.fromEntries(points) }]}
      format={(n) => n.toLocaleString(undefined, { maximumFractionDigits: 1 })}
    />
  );
}

/** Calls on at each sample. Inbound and outbound stack to the number of calls. */
export function TrunkChart({ points }: { points: Point[] }) {
  const t = useT('endpointwatch');
  if (points.length === 0) {
    return <p className="ax-muted">{t('empty.no_trunk_traffic')}</p>;
  }
  const values = (field: 'current' | 'inbound' | 'outbound') =>
    Object.fromEntries(points.map((p) => [chartTime(p.sampled_at), Number(p[field] ?? 0)]));
  const drawn: ChartSeries[] = [
    { key: 'in', label: t('kpi.trunk_in'), tone: 'a', values: values('inbound') },
    { key: 'out', label: t('kpi.trunk_out'), tone: 'b', values: values('outbound') },
  ];
  return (
    <>
      <Legend items={drawn} />
      <Chart
        label={t('section.trunk_call_history')}
        days={points.map((p) => chartTime(p.sampled_at))}
        series={drawn}
        also={[{ key: 'now', label: t('kpi.calls'), tone: 'off', values: values('current') }]}
      />
    </>
  );
}
