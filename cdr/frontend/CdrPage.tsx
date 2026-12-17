import { useCallback, useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  AudioPlayer,
  Badge,
  Button,
  Chart,
  DataTable,
  FilterBar,
  FilterSelect,
  Legend,
  Metric,
  Page,
  RangeBar,
  Ranking,
  ReportCard,
  ReportFrame,
  RowExpandButton,
  SearchBox,
  Split,
  useToast,
  type ChartTone,
  type DataColumn,
  type FilterChip,
  type SortState,
} from '@captaincore/ui';
import './cdr.css';

export const routePath = '/call-analytics';
const PAGE_SIZE = 25;

type CallRow = {
  id: string;
  direction: string;
  did: string | null;
  source: string;
  original_destination: string | null;
  destination: string;
  orig_channel: string | null;
  uniqueid: string;
  disposition: string;
  start_at: string | null;
  ringsec: number;
  billsec: number;
  duration: number;
  linkedid: string;
  mos: number | null;
  quality: 'poor' | 'fair' | 'good' | null;
  rtp_jitter_ms: number | null;
  rtp_lost_pct: number | null;
  rtp_rtt_ms: number | null;
  recording: { relative: string; stream_url: string | null; locked: boolean } | null;
};

type Summary = {
  incoming: number;
  outgoing: number;
  internal: number;
  missed: number;
  answered: number;
  poor_quality: number;
  talk_seconds: number;
  calls: number;
  asr: number;
};

type Charts = {
  volume: Array<{
    bucket: string;
    inbound: number;
    outbound: number;
    internal: number;
    missed: number;
    calls?: number;
    answered?: number;
  }>;
  disposition_mix: Array<{ disposition: string; calls: number }>;
  top_dids: Array<{ did: string; calls: number }>;
  grain: string;
};

type FlowStep = {
  id: string;
  kind?: string;
  type: string;
  cel_name?: string;
  occurred_at: string;
  label: string;
  payload?: Record<string, unknown>;
  uniqueid?: string;
  channel?: string;
  party?: string;
  role?: string;
};

const DEFAULT_PRESET: PresetKey = '60d';

/** The color of each way a call can end. Anything else is neutral. */
const ENDED: Record<string, ChartTone> = {
  ANSWERED: 'good',
  'NO ANSWER': 'bad',
  FAILED: 'bad',
  BUSY: 'warn',
  CANCEL: 'warn',
};

type Filters = {
  from: string;
  to: string;
  direction: string;
  did: string;
  disposition: string;
  quality: string;
  q: string;
};

type PresetKey = 'today' | 'yesterday' | '7d' | '30d' | '60d' | '90d' | 'month';

const PRESETS: PresetKey[] = ['today', 'yesterday', '7d', '30d', '60d', '90d', 'month'];

function pad(n: number): string {
  return String(n).padStart(2, '0');
}

function toLocalInput(d: Date): string {
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

function startOfDay(d: Date): Date {
  const x = new Date(d);
  x.setHours(0, 0, 0, 0);
  return x;
}

function endOfDay(d: Date): Date {
  const x = new Date(d);
  x.setHours(23, 59, 59, 0);
  return x;
}

function presetRange(key: PresetKey): Pick<Filters, 'from' | 'to'> {
  const now = new Date();
  if (key === 'today') {
    return { from: toLocalInput(startOfDay(now)), to: toLocalInput(endOfDay(now)) };
  }
  if (key === 'yesterday') {
    const y = new Date(now);
    y.setDate(y.getDate() - 1);
    return { from: toLocalInput(startOfDay(y)), to: toLocalInput(endOfDay(y)) };
  }
  if (key === '7d' || key === '30d' || key === '60d' || key === '90d') {
    const days = key === '7d' ? 7 : key === '30d' ? 30 : key === '60d' ? 60 : 90;
    const a = new Date(now);
    a.setDate(a.getDate() - (days - 1));
    return { from: toLocalInput(startOfDay(a)), to: toLocalInput(endOfDay(now)) };
  }
  const a = new Date(now.getFullYear(), now.getMonth(), 1);
  return { from: toLocalInput(startOfDay(a)), to: toLocalInput(endOfDay(now)) };
}

/** datetime-local → API timestamp (avoids double-seconds / truncated end-of-day). */
function toApiDateTime(local: string, endOfMinute = false): string {
  const raw = local.trim().replace('T', ' ');
  const full = raw.match(/^(\d{4}-\d{2}-\d{2})[ ](\d{2}):(\d{2})(?::(\d{2}))?/);
  if (!full) {
    return raw;
  }
  const sec = full[4] ?? (endOfMinute ? '59' : '00');
  return `${full[1]} ${full[2]}:${full[3]}:${sec}.000000`;
}

/** The applied dates, such as "Oct 19 – Dec 17, 2026". */
function rangeText(from: string, to: string): string {
  const a = new Date(from);
  const b = new Date(to);
  if (Number.isNaN(a.getTime()) || Number.isNaN(b.getTime())) {
    return '';
  }
  return new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' }).formatRange(a, b);
}

function filterQs(filters: Filters, sort: SortState): string {
  const p = new URLSearchParams();
  if (filters.from) p.set('from', toApiDateTime(filters.from, false));
  if (filters.to) p.set('to', toApiDateTime(filters.to, true));
  if (filters.direction) p.set('direction', filters.direction);
  if (filters.did) p.set('did', filters.did);
  if (filters.disposition) p.set('disposition', filters.disposition);
  if (filters.quality) p.set('quality', filters.quality);
  if (filters.q) p.set('q', filters.q);
  p.set('sort', sort.by);
  p.set('dir', sort.dir);
  return p.toString();
}

function endedTone(value: string): 'ok' | 'warn' | 'bad' | 'off' {
  const tone = ENDED[value.toUpperCase()];
  return tone === 'good' ? 'ok' : tone === 'warn' ? 'warn' : tone === 'bad' ? 'bad' : 'off';
}

function fmtHms(n: number): string {
  const s = Math.max(0, Math.floor(n));
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const r = s % 60;
  return `${h}:${pad(m)}:${pad(r)}`;
}

/** Short times read as 1:05 and long ones as 1:02:05. */
function fmtShort(n: number): string {
  const s = Math.max(0, Math.floor(n));
  return s >= 3600 ? fmtHms(s) : `${Math.floor(s / 60)}:${pad(s % 60)}`;
}

function fmtWhen(value: string | null): string {
  if (!value) return '—';
  const at = new Date(String(value).slice(0, 19).replace(' ', 'T'));
  return Number.isNaN(at.getTime()) ? String(value) : at.toLocaleString(undefined, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
}

function mosTone(q: CallRow['quality']): 'ok' | 'warn' | 'bad' | 'muted' {
  if (q === 'good') return 'ok';
  if (q === 'fair') return 'warn';
  if (q === 'poor') return 'bad';
  return 'muted';
}

function mosTitle(row: CallRow): string {
  if (row.mos == null) {
    return 'Asterisk did not report MOS for this call';
  }
  const bits = [`MOS ${row.mos.toFixed(2)}`];
  if (row.rtp_jitter_ms != null) bits.push(`jitter ${row.rtp_jitter_ms} ms`);
  if (row.rtp_lost_pct != null) bits.push(`lost ${row.rtp_lost_pct}%`);
  if (row.rtp_rtt_ms != null) bits.push(`RTT ${row.rtp_rtt_ms} ms`);
  return bits.join(' · ');
}

function qFromUrl(): string {
  try {
    return new URLSearchParams(window.location.search).get('q')?.trim() ?? '';
  } catch {
    return '';
  }
}

const emptySummary: Summary = {
  incoming: 0,
  outgoing: 0,
  internal: 0,
  missed: 0,
  answered: 0,
  poor_quality: 0,
  talk_seconds: 0,
  calls: 0,
  asr: 0,
};

export function CdrPage() {
  const t = useT('cdr');
  const toast = useToast();
  const initialQ = qFromUrl();
  const [filters, setFilters] = useState<Filters>({
    ...presetRange(DEFAULT_PRESET),
    direction: '',
    did: '',
    disposition: '',
    quality: '',
    q: initialQ,
  });
  const [preset, setPreset] = useState<PresetKey | ''>(DEFAULT_PRESET);
  const [rows, setRows] = useState<CallRow[]>([]);
  const [total, setTotal] = useState<number | null>(null);
  const [hasMore, setHasMore] = useState(false);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(PAGE_SIZE);
  const [sort, setSort] = useState<SortState>({ by: 'start', dir: 'desc' });
  const [summary, setSummary] = useState<Summary>(emptySummary);
  const [charts, setCharts] = useState<Charts | null>(null);
  const [dids, setDids] = useState<Array<{ did: string; calls: number }>>([]);
  const [error, setError] = useState<string | null>(null);
  const [expanded, setExpanded] = useState<string | null>(null);
  const [flow, setFlow] = useState<FlowStep[]>([]);
  const [flowIvrUrl, setFlowIvrUrl] = useState<string | null>(null);
  const [flowLoading, setFlowLoading] = useState(false);
  const [loading, setLoading] = useState(true);
  const [tableLoading, setTableLoading] = useState(true);

  const loadMeta = useCallback(async (next: Filters) => {
    setLoading(true);
    try {
      const q = filterQs(next, { by: 'start', dir: 'desc' });
      const [sumRes, chartRes, didRes] = await Promise.all([
        api('GET', `/api/v1/cdr/summary?${q}`),
        api('GET', `/api/v1/cdr/charts?${q}`),
        api('GET', `/api/v1/cdr/filters/dids?${q}`),
      ]);
      if (sumRes.ok && sumRes.data.summary) {
        setSummary(sumRes.data.summary as Summary);
      }
      setCharts(chartRes.ok && chartRes.data.charts ? (chartRes.data.charts as Charts) : null);
      if (didRes.ok && Array.isArray(didRes.data.dids)) {
        setDids(didRes.data.dids as Array<{ did: string; calls: number }>);
      }
    } finally {
      setLoading(false);
    }
  }, []);

  const loadCalls = useCallback(
    async (next: Filters, pageNum: number, size: number, order: SortState) => {
      setTableLoading(true);
      const res = await api('GET', `/api/v1/cdr/calls?${filterQs(next, order)}&page=${pageNum}&per_page=${size}`);
      setTableLoading(false);
      if (!res.ok) {
        setError(t('error.load'));
        setRows([]);
        setTotal(null);
        setHasMore(false);
        return;
      }
      setError(null);
      setRows(Array.isArray(res.data.items) ? (res.data.items as CallRow[]) : []);
      setTotal(typeof res.data.total === 'number' ? res.data.total : null);
      setHasMore(res.data.has_more === true);
      const serverPage = Number(res.data.page ?? pageNum);
      if (serverPage !== pageNum) {
        setPage(serverPage);
      }
    },
    [t],
  );

  useEffect(() => {
    void loadMeta(filters);
  }, [filters, loadMeta]);

  useEffect(() => {
    void loadCalls(filters, page, perPage, sort);
  }, [filters, page, perPage, sort, loadCalls]);

  function change(next: Partial<Filters>, nextPreset: PresetKey | '' = preset): void {
    setFilters((current) => ({ ...current, ...next }));
    setPreset(nextPreset);
    setPage(1);
    setExpanded(null);
  }

  function retry(): void {
    void loadMeta(filters);
    void loadCalls(filters, page, perPage, sort);
  }

  type KpiFilter = { direction?: string; disposition?: string; quality?: string };

  function kpiActive(match: KpiFilter): boolean {
    return (Object.keys(match) as Array<keyof KpiFilter>).every((key) => filters[key] === match[key]);
  }

  /** A second press on the same number clears what the first one set. */
  function toggleKpi(match: KpiFilter): void {
    const on = kpiActive(match);
    change(Object.fromEntries(Object.entries(match).map(([key, value]) => [key, on ? '' : value])));
  }

  async function toggleExpand(id: string) {
    if (expanded === id) {
      setExpanded(null);
      setFlow([]);
      setFlowIvrUrl(null);
      return;
    }
    setExpanded(id);
    setFlowLoading(true);
    setFlowIvrUrl(null);
    const res = await api('GET', `/api/v1/cdr/calls/${id}/flow`);
    setFlowLoading(false);
    if (res.ok && Array.isArray(res.data.steps)) {
      setFlow(res.data.steps as FlowStep[]);
      setFlowIvrUrl(typeof res.data.ivr_report_url === 'string' ? res.data.ivr_report_url : null);
    } else {
      setFlow([]);
    }
  }

  async function downloadExport(format: 'csv' | 'json') {
    const q = `${filterQs(filters, sort)}&format=${format}`;
    const res = await fetch(`/api/v1/cdr/export?${q}`, { credentials: 'same-origin' });
    if (!res.ok) {
      toast.error(t('export.failed'), t(res.status === 403 ? 'export.no_permission' : 'export.too_many'));
      return;
    }
    const blob = await res.blob();
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `cdr_export.${format}`;
    a.click();
    URL.revokeObjectURL(url);
  }

  const listTotal = total ?? summary.calls;
  const volume = charts?.volume ?? [];
  const byBucket = (field: 'inbound' | 'outbound' | 'internal') => Object.fromEntries(volume.map((v) => [v.bucket, v[field]]));
  const ended = (value: string): string => {
    const key = `ended.${value.toLowerCase().replace(/ /g, '_')}`;
    const label = t(key);
    return label === key ? value || t('ended.unknown') : label;
  };
  const way = (value: string): string => (['inbound', 'outbound', 'internal'].includes(value) ? t(`direction.${value}`) : value || '—');

  const kpis: Array<{ key: string; value: string; match?: KpiFilter; bad?: boolean }> = [
    { key: 'incoming', value: summary.incoming.toLocaleString(), match: { direction: 'inbound', disposition: '' } },
    { key: 'outgoing', value: summary.outgoing.toLocaleString(), match: { direction: 'outbound', disposition: '' } },
    { key: 'missed', value: summary.missed.toLocaleString(), match: { direction: 'inbound', disposition: 'missed' }, bad: summary.missed > 0 },
    { key: 'answered', value: summary.answered.toLocaleString(), match: { disposition: 'ANSWERED' } },
    { key: 'poor_quality', value: summary.poor_quality.toLocaleString(), match: { quality: 'poor' }, bad: summary.poor_quality > 0 },
    { key: 'talk', value: fmtHms(summary.talk_seconds) },
    { key: 'asr', value: `${Math.round(summary.asr * 100)}%` },
  ];

  const chips: FilterChip[] = [];
  if (filters.q) {
    chips.push({ key: 'q', label: filters.q, onClear: () => change({ q: '' }) });
  }
  if (filters.direction) {
    chips.push({ key: 'direction', label: way(filters.direction), onClear: () => change({ direction: '' }) });
  }
  if (filters.did) {
    chips.push({ key: 'did', label: `${t('column.did')} ${filters.did}`, onClear: () => change({ did: '' }) });
  }
  if (filters.disposition) {
    chips.push({ key: 'disposition', label: ended(filters.disposition), onClear: () => change({ disposition: '' }) });
  }
  if (filters.quality) {
    chips.push({ key: 'quality', label: `${t('filter.quality')}: ${t(`quality.${filters.quality}`)}`, onClear: () => change({ quality: '' }) });
  }

  const all = { value: '', label: t('filter.all') };
  const columns: DataColumn<CallRow>[] = [
    {
      key: 'open',
      label: t('aria-label.toggle_call_flow'),
      hideLabel: true,
      className: 'ax-col-expand',
      render: (row) => <RowExpandButton open={expanded === row.id} onClick={() => void toggleExpand(row.id)} label={t('aria-label.toggle_call_flow')} />,
    },
    { key: 'start', label: t('column.started'), help: t('help.started'), sort: 'start', first: 'desc', className: 'is-num', render: (row) => <time title={row.start_at ?? undefined}>{fmtWhen(row.start_at)}</time> },
    { key: 'dir', label: t('column.direction'), help: t('help.dir'), sort: 'dir', first: 'asc', className: 'is-tight', render: (row) => way(row.direction) },
    { key: 'from', label: t('column.from'), help: t('help.from'), sort: 'from', className: 'is-cut', render: (row) => <span title={row.source}>{row.source || '—'}</span> },
    {
      key: 'to',
      label: t('column.to'),
      help: t('help.to'),
      sort: 'to',
      className: 'is-cut',
      render: (row) => (
        <span title={row.destination}>
          {row.destination || '—'}
          {row.original_destination && row.original_destination !== row.destination ? (
            <span className="ax-cell-sub"> {t('flow.first', { number: row.original_destination })}</span>
          ) : null}
        </span>
      ),
    },
    { key: 'did', label: t('column.did'), help: t('help.did'), sort: 'did', className: 'is-num', render: (row) => row.did || '—' },
    {
      key: 'status',
      label: t('column.result'),
      help: t('help.status'),
      sort: 'status',
      render: (row) => <span className={`ax-status is-${endedTone(row.disposition)}`}>{ended(row.disposition)}</span>,
    },
    { key: 'ring', label: t('column.ring'), help: t('help.ring'), sort: 'ring', first: 'desc', align: 'end', render: (row) => fmtShort(row.ringsec) },
    { key: 'talk', label: t('column.talk'), help: t('help.talk'), sort: 'talk', first: 'desc', align: 'end', render: (row) => (row.billsec > 0 ? fmtShort(row.billsec) : '—') },
    {
      key: 'mos',
      label: t('column.mos'),
      help: t('help.mos'),
      sort: 'mos',
      first: 'desc',
      align: 'end',
      render: (row) =>
        row.mos == null ? (
          '—'
        ) : (
          <span title={mosTitle(row)}>{row.quality && row.quality !== 'good' ? <Badge tone={mosTone(row.quality)}>{`${row.mos.toFixed(2)} ${t(`quality.${row.quality}`)}`}</Badge> : row.mos.toFixed(2)}</span>
        ),
    },
    {
      key: 'recording',
      label: t('column.recording'),
      hideLabel: true,
      render: (row) =>
        row.recording?.stream_url ? (
          <AudioPlayer fetchUrl={row.recording.stream_url} />
        ) : row.recording?.locked ? (
          <span title={t('page.title_2')}>{t('recording.locked')}</span>
        ) : (
          '—'
        ),
    },
  ];

  function flowOf(row: CallRow) {
    return (
      <div className="cdr-flow">
        <header>
          <div>
            <strong>{t('flow.title')}</strong>
            <span>
              {row.source || '—'} → {row.destination || '—'}
              {row.original_destination && row.original_destination !== row.destination ? ` · ${t('flow.first', { number: row.original_destination })}` : ''}
            </span>
            <span>
              {t('flow.call_id', { id: row.uniqueid || row.linkedid })}
              {row.orig_channel ? ` · ${row.orig_channel}` : ''}
              {row.mos != null ? t('text.mos', { n: String(row.mos.toFixed(2)) }) : ''}
            </span>
          </div>
          {flowIvrUrl && flow.some((s) => s.kind === 'ivr') ? <a href={flowIvrUrl}>{t('flow.ivr_report')}</a> : null}
        </header>
        {flowLoading ? <p>{t('flow.loading')}</p> : null}
        {!flowLoading && flow.length === 0 ? <p>{t('flow.empty')}</p> : null}
        <ol>
          {flow.map((step) => (
            <li key={step.id} className={step.kind === 'ivr' ? 'is-ivr' : step.role === 'peer' ? 'is-peer' : undefined}>
              <time>{String(step.occurred_at).replace('T', ' ').slice(11, 19)}</time>
              <div className="cdr-flow__body">
                <strong>{step.label}</strong>
                {step.kind === 'note' && step.payload?.text ? <span className="cdr-flow__note">{String(step.payload.text)}</span> : null}
                {step.role === 'peer' || step.party || step.channel ? (
                  <span className="cdr-flow__meta">
                    {t(step.role === 'peer' ? 'flow.other_leg' : 'flow.first_leg')}
                    {step.party ? ` · ${step.party}` : ''}
                    {step.channel ? ` · ${step.channel}` : ''}
                  </span>
                ) : null}
              </div>
              <code>{step.cel_name || step.type.replace(/^call\./, '')}</code>
            </li>
          ))}
        </ol>
      </div>
    );
  }

  const quiet = volume.every((v) => v.inbound + v.outbound + v.internal === 0);
  const series = [
    { key: 'inbound', label: t('direction.inbound'), tone: 'a' as const, values: byBucket('inbound') },
    { key: 'outbound', label: t('direction.outbound'), tone: 'b' as const, values: byBucket('outbound') },
    { key: 'internal', label: t('direction.internal'), tone: 'off' as const, values: byBucket('internal') },
  ];

  return (
    <Page
      title={t('page.title')}
      actions={
        <>
          <Button viewOk onClick={() => void downloadExport('csv')}>
            {t('export.csv')}
          </Button>
          <Button viewOk onClick={() => void downloadExport('json')}>
            {t('export.json')}
          </Button>
        </>
      }
    >
      <ReportFrame
        busy={loading}
        range={
          <RangeBar
            presets={PRESETS.map((key) => ({ key, label: t(`range.${key}`) }))}
            value={preset}
            onPick={(key) => change(presetRange(key as PresetKey), key as PresetKey)}
            type="datetime-local"
            from={filters.from}
            to={filters.to}
            onDates={(field, value) => change({ [field]: value }, '')}
            summary={rangeText(filters.from, filters.to)}
          />
        }
        filters={
          <FilterBar
            search={<SearchBox label={t('placeholder.number_or_extension')} value={filters.q} onSearch={(q) => change({ q: q.trim() })} />}
            chips={chips}
            onReset={() => change({ ...presetRange(DEFAULT_PRESET), direction: '', did: '', disposition: '', quality: '', q: '' }, DEFAULT_PRESET)}
          >
            <FilterSelect
              label={t('column.direction')}
              value={filters.direction}
              onChange={(direction) => change({ direction })}
              options={[all, ...['inbound', 'outbound', 'internal'].map((value) => ({ value, label: t(`direction.${value}`) }))]}
            />
            <FilterSelect
              label={t('column.did')}
              value={filters.did}
              onChange={(did) => change({ did })}
              options={[
                all,
                ...(filters.did && !dids.some((d) => d.did === filters.did) ? [{ value: filters.did, label: filters.did }] : []),
                ...dids.map((d) => ({ value: d.did, label: `${d.did} (${d.calls.toLocaleString()})` })),
              ]}
            />
            <FilterSelect
              label={t('column.result')}
              value={filters.disposition}
              onChange={(disposition) => change({ disposition })}
              options={[all, ...['ANSWERED', 'missed', 'NO ANSWER', 'BUSY', 'FAILED'].map((value) => ({ value, label: ended(value) }))]}
            />
            <FilterSelect
              label={t('filter.quality')}
              value={filters.quality}
              onChange={(quality) => change({ quality })}
              options={[all, ...['poor', 'fair', 'good'].map((value) => ({ value, label: t(`quality.${value}`) }))]}
            />
          </FilterBar>
        }
        metrics={kpis.map((kpi) => (
          <Metric
            key={kpi.key}
            label={t(`kpi.${kpi.key}`)}
            help={t(`help.kpi.${kpi.key}`)}
            value={kpi.value}
            tone={kpi.bad ? 'danger' : 'neutral'}
            pressed={kpi.match ? kpiActive(kpi.match) : false}
            onClick={kpi.match ? () => toggleKpi(kpi.match!) : undefined}
          />
        ))}
        picture={
          <>
            <ReportCard wide title={t(charts?.grain === 'hour' ? 'chart.per_hour' : 'chart.per_day')} action={<Legend items={series} />}>
              {quiet ? <p className="ax-chart-empty">{t('chart.no_volume')}</p> : <Chart label={t('aria-label.series')} days={volume.map((v) => v.bucket)} series={series} />}
            </ReportCard>
            <ReportCard title={t('chart.ended')}>
              {(charts?.disposition_mix ?? []).length === 0 ? (
                <p className="ax-chart-empty">{t('chart.no_data')}</p>
              ) : (
                <Split items={(charts?.disposition_mix ?? []).map((d) => ({ key: d.disposition, label: ended(d.disposition), value: d.calls, tone: ENDED[d.disposition.toUpperCase()] ?? 'off' }))} />
              )}
            </ReportCard>
            <ReportCard title={t('chart.top_dids')}>
              <Ranking
                items={(charts?.top_dids ?? []).map((d) => ({ key: d.did, label: d.did, value: d.calls }))}
                empty={t('chart.no_dids')}
                onOpen={(did) => change({ did, direction: 'inbound' })}
              />
            </ReportCard>
          </>
        }
      >
        <DataTable
          label={t('page.title')}
          columns={columns}
          rows={rows}
          rowKey={(row) => row.id}
          sort={sort}
          onSort={(next) => {
            setSort(next);
            setPage(1);
            setExpanded(null);
          }}
          detail={(row) => (expanded === row.id ? flowOf(row) : null)}
          loading={tableLoading}
          error={error}
          onRetry={retry}
          empty={<p>{t('table.no_calls')}</p>}
          page={page}
          pageCount={total != null || summary.calls > 0 ? Math.max(1, Math.ceil(listTotal / perPage)) : undefined}
          hasMore={hasMore}
          total={total ?? (summary.calls > 0 ? summary.calls : null)}
          perPage={perPage}
          onPage={setPage}
          onPerPage={(size) => {
            setPerPage(size);
            setPage(1);
            setExpanded(null);
          }}
        />
      </ReportFrame>
    </Page>
  );
}
