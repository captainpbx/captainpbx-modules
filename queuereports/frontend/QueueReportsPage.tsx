import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { api, axFetch } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  Button,
  Chart,
  DataTable,
  EmptyState,
  FilterBar,
  FilterSelect,
  Heatmap,
  Legend,
  Metric,
  Page,
  RangeBar,
  Ranking,
  ReportCard,
  ReportFrame,
  Split,
  usePageLoading,
  type ChartSeries,
  type ChartTone,
  type DataColumn,
} from '@captaincore/ui';
import { hasSection, type CatalogCategory, type CatalogReport, type ReportSection } from './reportCatalog';

export const routePath = '/queue-analytics';

type Kpis = {
  offered: number;
  answered: number;
  abandoned: number;
  short_abandoned: number;
  overflow: number;
  answer_rate: number;
  service_level: number;
  sl_answered: number;
  asa_seconds: number;
  avg_abandon_wait: number;
  aht_seconds: number;
  talk_seconds: number;
  max_wait: number;
  sla_seconds: number;
  short_abandon_seconds?: number;
};

type Filters = {
  from: string;
  to: string;
  queue_id: string;
  agent_id: string;
  template: string;
  sla: string;
};

type VolumePoint = {
  bucket: string;
  answered: number;
  abandoned: number;
  overflow: number;
  offered: number;
  sl_answered: number;
};

type MixRow = { result: string; calls: number };
type WaitRow = { id: string; label: string; answered: number; abandoned: number; total: number };
type QueueRow = Kpis & { queue: string };
type AgentRow = {
  agent: string;
  answered: number;
  missed: number;
  rings: number;
  talk_seconds: number;
  aht_seconds: number;
  avg_wait: number;
  pauses: number;
  pause_seconds: number;
  open_pauses: number;
  unpauses: number;
  logins: number;
  logouts: number;
  session_seconds: number;
};
type AgentKpis = {
  missed: number;
  pauses: number;
  pause_seconds: number;
  open_pauses: number;
  unpauses: number;
  logins: number;
  talk_seconds?: number;
};
type CallRow = {
  id: string;
  queue_name: string;
  caller: string | null;
  agent?: string | null;
  agent_interface: string | null;
  disposition: string;
  wait_seconds: number;
  talk_seconds: number;
  offered_at: string;
  within_sla?: boolean;
};
type PauseReason = { code: string; label: string; pauses: number; seconds: number };
type PauseByAgentRow = {
  agent: string;
  extension_id: string;
  code: string;
  label: string;
  pauses: number;
  seconds: number;
};
type PauseByAgent = {
  agents: Array<{
    agent: string;
    extension_id: string;
    pauses: number;
    pause_seconds: number;
    by_reason: PauseReason[];
  }>;
  rows: PauseByAgentRow[];
};
type AgentOpt = { id: string; number: string; name: string; label: string };
type HourRow = { hour: number; offered: number; answered: number; abandoned: number; service_level: number };
type DowRow = { dow: number; label: string; offered: number; answered: number; abandoned: number; service_level: number };
type HeatCell = { dow: number; hour: number; offered: number; service_level: number };
type AgentQueueRow = { agent: string; queue: string; answered: number; talk_seconds: number };
type MissedRow = { agent: string; queue_name?: string; occurred_at?: string; outcome?: string };
type Productivity = {
  talk_seconds: number;
  answered: number;
  aht_seconds: number;
};

type Report = {
  template: string;
  category: string;
  sections: ReportSection[];
  label_key: string;
  lede_key: string;
  from: string;
  to: string;
  prior_from?: string;
  prior_to?: string;
  kpis: Kpis;
  charts: { grain: string; volume: VolumePoint[]; result_mix: MixRow[]; wait_buckets: WaitRow[] };
  wait_percentiles?: { p50: number; p90: number; p95: number; samples: number };
  talk_buckets?: Array<{ id: string; label: string; calls: number }>;
  by_queue: QueueRow[];
  by_agent: AgentRow[];
  agent_kpis?: AgentKpis;
  agent_by_queue?: AgentQueueRow[];
  pause: { pauses: number; paused_seconds: number; open: number; by_reason: PauseReason[] };
  pause_by_agent?: PauseByAgent;
  calls: CallRow[];
  call_count: number;
  missed_rings?: MissedRow[];
  by_hour?: HourRow[];
  by_dow?: DowRow[];
  heatmap?: HeatCell[];
  peaks?: { peak_offered_bucket: string; peak_offered: number; peak_wait: number; peak_talk: number };
  period_delta?: Record<string, { current: number; prior: number; delta: number | null }>;
  breaches?: CallRow[];
  outliers?: CallRow[];
  productivity?: Productivity;
  agent_options?: AgentOpt[];
  agent_id?: string;
};

type QueueOpt = { id: string; name: string; number: string };
type PresetKey = 'today' | 'yesterday' | '7d' | '30d' | 'month';

const PRESETS: PresetKey[] = ['today', 'yesterday', '7d', '30d', 'month'];

const MIX_TONE: Record<string, ChartTone> = { answered: 'good', abandoned: 'bad', overflow: 'warn', open: 'a', other: 'off' };

function pad(n: number): string {
  return String(n).padStart(2, '0');
}

function agentFromInterface(iface: string | null | undefined): string {
  const raw = String(iface || '').trim();
  if (raw === '') {
    return '';
  }
  const m = raw.match(/(?:PJSIP|SIP|Local)\/([^@/;]+)/i);
  if (!m) {
    return /^\d{2,8}$/.test(raw) ? raw : '';
  }
  const token = m[1] ?? '';
  const num = token.match(/^(\d{2,8})(?:-\d+)?$/);
  return num?.[1] ?? token;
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

function presetRange(key: PresetKey): { from: string; to: string } {
  const now = new Date();
  if (key === 'today') {
    return { from: toLocalInput(startOfDay(now)), to: toLocalInput(endOfDay(now)) };
  }
  if (key === 'yesterday') {
    const y = new Date(now);
    y.setDate(y.getDate() - 1);
    return { from: toLocalInput(startOfDay(y)), to: toLocalInput(endOfDay(y)) };
  }
  if (key === '7d') {
    const a = new Date(now);
    a.setDate(a.getDate() - 6);
    return { from: toLocalInput(startOfDay(a)), to: toLocalInput(endOfDay(now)) };
  }
  if (key === '30d') {
    const a = new Date(now);
    a.setDate(a.getDate() - 29);
    return { from: toLocalInput(startOfDay(a)), to: toLocalInput(endOfDay(now)) };
  }
  return { from: toLocalInput(startOfDay(new Date(now.getFullYear(), now.getMonth(), 1))), to: toLocalInput(endOfDay(now)) };
}

function toApiDateTime(local: string, endOfMinute = false): string {
  const raw = local.trim().replace('T', ' ');
  const full = raw.match(/^(\d{4}-\d{2}-\d{2})[ ](\d{2}):(\d{2})(?::(\d{2}))?/);
  if (!full) {
    return raw;
  }
  const sec = full[4] ?? (endOfMinute ? '59' : '00');
  return `${full[1]} ${full[2]}:${full[3]}:${sec}.000000`;
}

function fmtDur(seconds: number): string {
  const total = Math.max(0, Math.floor(seconds));
  const h = Math.floor(total / 3600);
  const m = Math.floor((total % 3600) / 60);
  const s = total % 60;
  if (h > 0) {
    return `${h}h ${m}m`;
  }
  if (m > 0) {
    return `${m}m ${s}s`;
  }
  return `${s}s`;
}

function pct(value: number): string {
  return `${Math.round(value * 100)}%`;
}

function resultKey(disposition: string): string {
  const d = disposition.trim().toLowerCase();
  if (d === 'answered' || d === 'complete') {
    return 'answered';
  }
  if (d === 'abandoned' || d === 'timeout' || d === 'left') {
    return 'abandoned';
  }
  if (['full', 'empty', 'key', 'dumped'].includes(d)) {
    return 'overflow';
  }
  if (d === 'waiting') {
    return 'open';
  }
  return 'other';
}

function qs(filters: Filters): string {
  const p = new URLSearchParams();
  p.set('template', filters.template);
  if (filters.from) {
    p.set('from', toApiDateTime(filters.from, false));
  }
  if (filters.to) {
    p.set('to', toApiDateTime(filters.to, true));
  }
  if (filters.queue_id) {
    p.set('queue_id', filters.queue_id);
  }
  if (filters.agent_id) {
    p.set('agent_id', filters.agent_id);
  }
  p.set('sla_seconds', filters.sla);
  return p.toString();
}

function sec(report: Report | null, id: ReportSection): boolean {
  return hasSection(report?.sections, id);
}

type Col<T> = [key: string, label: string, help: string, text: (row: T) => ReactNode, isText?: boolean];

/** One table of a report: a title, columns with help, and what to say when it is empty. */
function Section<T>({
  title,
  help,
  rows,
  rowKey,
  cols,
  empty,
  emptyBody,
}: {
  title: string;
  help?: string;
  rows: T[];
  rowKey: (row: T) => string;
  cols: Col<T>[];
  empty: string;
  emptyBody: string;
}) {
  const t = useT('queuereports');
  const columns: DataColumn<T>[] = cols.map(([key, label, tip, render, isText]) => ({
    key,
    label: t(label),
    help: tip ? t(tip) : undefined,
    align: isText ? 'start' : 'end',
    render,
  }));
  return <DataTable title={title} label={help ?? title} columns={columns} rows={rows} rowKey={rowKey} empty={<EmptyState title={empty}>{emptyBody}</EmptyState>} />;
}

export function QueueReportsPage() {
  const t = useT('queuereports');
  const [categories, setCategories] = useState<CatalogCategory[]>([]);
  const [open, setOpen] = useState(false);
  const [preset, setPreset] = useState<PresetKey | ''>('7d');
  const [applied, setApplied] = useState<Filters>(() => ({ ...presetRange('7d'), queue_id: '', agent_id: '', template: 'performance', sla: '20' }));
  const [queues, setQueues] = useState<QueueOpt[]>([]);
  const [agentOptions, setAgentOptions] = useState<AgentOpt[]>([]);
  const [report, setReport] = useState<Report | null>(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [loading, finishLoading] = usePageLoading();
  const asked = useRef(0);

  const loadCatalog = useCallback(async () => {
    const res = await api('GET', '/api/v1/queue-analytics/templates');
    if (!res.ok) {
      setError(typeof res.data.message === 'string' ? res.data.message : t('error.load'));
      return;
    }
    const cats = Array.isArray(res.data.categories) ? (res.data.categories as CatalogCategory[]) : [];
    setCategories(cats);
  }, [t]);

  const load = useCallback(
    async (filters: Filters) => {
      const mine = ++asked.current;
      setError('');
      setBusy(true);
      try {
        const res = await api('GET', `/api/v1/queue-analytics/performance?${qs(filters)}`);
        if (mine !== asked.current) {
          return;
        }
        if (!res.ok) {
          setError(typeof res.data.message === 'string' ? res.data.message : t('error.load'));
          setReport(null);
          return;
        }
        setReport(res.data as unknown as Report);
        if (Array.isArray(res.data.queues)) {
          setQueues(res.data.queues as QueueOpt[]);
        }
        if (Array.isArray(res.data.agent_options)) {
          setAgentOptions(res.data.agent_options as AgentOpt[]);
        }
        if (Array.isArray(res.data.categories)) {
          setCategories(res.data.categories as CatalogCategory[]);
        }
      } finally {
        if (mine === asked.current) {
          setBusy(false);
        }
      }
    },
    [t],
  );

  useEffect(() => {
    void loadCatalog().finally(finishLoading);
  }, [loadCatalog, finishLoading]);

  const meta: CatalogReport | null = categories.flatMap((c) => c.reports).find((r) => r.id === applied.template) ?? null;

  function run(next: Partial<Filters>, nextPreset: PresetKey | '' = preset): void {
    const merged = { ...applied, ...next };
    setApplied(merged);
    setPreset(nextPreset);
    void load(merged);
  }

  function openReport(id: string): void {
    setReport(null);
    setOpen(true);
    run({ template: id });
  }

  function closeReport(): void {
    asked.current += 1;
    setOpen(false);
    setBusy(false);
    setReport(null);
    setError('');
  }

  async function download(format: 'csv' | 'json' | 'pdf'): Promise<void> {
    const q = qs(applied) + `&format=${format}`;
    const res = await axFetch(`/api/v1/queue-analytics/export?${q}`);
    if (!res.ok) {
      setError(t('error.export'));
      return;
    }
    const blob = await res.blob();
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `queue-report.${format}`;
    a.click();
    URL.revokeObjectURL(url);
  }

  const kpis = report?.kpis;
  const charts = report?.charts;
  const has = (id: ReportSection): boolean => sec(report, id);
  const showAgentFilter = hasSection(meta?.sections, 'pause_by_agent') || hasSection(meta?.sections, 'by_agent');
  const shortSeconds = kpis?.short_abandon_seconds ?? 5;
  const slDenom = kpis ? Math.max(0, kpis.offered - kpis.short_abandoned) : 0;
  const agentOf = (row: CallRow): string => row.agent || agentFromInterface(row.agent_interface) || '—';
  const none = { empty: t('empty'), emptyBody: t('empty.body') };
  const noPause = { empty: t('pause.empty'), emptyBody: t('pause.empty.body') };

  function measure(metric: string, value: number): string {
    if (metric === 'service_level' || metric === 'answer_rate') {
      return pct(value);
    }
    return metric.endsWith('_seconds') || metric === 'max_wait' ? fmtDur(value) : value.toLocaleString();
  }

  if (!open) {
    return (
      <Page title={t('title')} lede={t('lede')} loading={loading}>
        {error ? <Alert tone="danger">{error}</Alert> : null}
        <div className="ax-library">
          {categories.map((category) => (
            <section key={category.id}>
              <header>
                <h2>{t(category.label_key)}</h2>
                <p>{t(category.lede_key)}</p>
              </header>
              <ul>
                {category.reports.map((row) => (
                  <li key={row.id}>
                    <button type="button" className="ax-view-ok" onClick={() => openReport(row.id)}>
                      <strong>{t(row.label_key)}</strong>
                      <span>{t(row.lede_key)}</span>
                    </button>
                  </li>
                ))}
              </ul>
            </section>
          ))}
        </div>
      </Page>
    );
  }

  const volume = charts?.volume ?? [];
  const perBucket = (pick: (point: VolumePoint) => number): Record<string, number> => Object.fromEntries(volume.map((point) => [point.bucket, pick(point)]));
  const series: ChartSeries[] = [
    { key: 'answered', label: t('kpi.answered'), tone: 'good', values: perBucket((v) => v.answered) },
    { key: 'abandoned', label: t('kpi.abandoned'), tone: 'bad', values: perBucket((v) => v.abandoned) },
    { key: 'overflow', label: t('kpi.overflow'), tone: 'warn', values: perBucket((v) => v.overflow) },
  ];
  const heat = new Map<string, HeatCell>((report?.heatmap ?? []).map((cell) => [`${cell.dow}-${cell.hour}`, cell]));
  const heatMax = Math.max(1, ...(report?.heatmap ?? []).map((cell) => cell.offered));
  const heatDays = [...new Set((report?.heatmap ?? []).map((cell) => cell.dow))].sort((a, b) => a - b);
  const agents = report?.by_agent ?? [];

  return (
    <Page
      title={t(meta?.label_key ?? 'title')}
      lede={t(meta?.lede_key ?? 'lede')}
      back={{ label: t('title'), onClick: closeReport }}
      actions={(['pdf', 'csv', 'json'] as const).map((format) => (
        <Button key={format} variant="secondary" viewOk disabled={busy} onClick={() => void download(format)}>
          {t(`export.${format}`)}
        </Button>
      ))}
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <ReportFrame
        busy={busy}
        range={
          <RangeBar
            presets={PRESETS.map((key) => ({ key, label: t(`preset.${key}`) }))}
            value={preset}
            onPick={(key) => run(presetRange(key as PresetKey), key as PresetKey)}
            type="datetime-local"
            from={applied.from}
            to={applied.to}
            onDates={(field, value) => run({ [field]: value }, '')}
          />
        }
        filters={
          <FilterBar>
            <FilterSelect
              label={t('filter.queue')}
              value={applied.queue_id}
              onChange={(queue_id) => run({ queue_id })}
              options={[{ value: '', label: t('filter.queue.all') }, ...queues.map((row) => ({ value: row.id, label: `${row.name} (${row.number})` }))]}
            />
            {showAgentFilter ? (
              <FilterSelect
                label={t('filter.agent')}
                value={applied.agent_id}
                onChange={(agent_id) => run({ agent_id })}
                options={[{ value: '', label: t('filter.agent.all') }, ...agentOptions.map((row) => ({ value: row.id, label: row.label }))]}
              />
            ) : null}
            <FilterSelect
              label={t('filter.sla')}
              help={t('filter.sla.help')}
              base="20"
              value={applied.sla}
              onChange={(sla) => run({ sla })}
              options={['15', '20', '30', '45', '60'].map((value) => ({ value, label: `${value}s` }))}
            />
          </FilterBar>
        }
        metrics={
          report ? (
            <>
              {has('kpis') && kpis ? (
                <>
                  <Metric label={t('kpi.offered')} help={t('help.kpi.offered')} value={kpis.offered.toLocaleString()} />
                  <Metric label={t('kpi.answered')} help={t('help.kpi.answered')} value={kpis.answered.toLocaleString()} note={`${t('kpi.answer_rate')}: ${pct(kpis.answer_rate)}`} />
                  <Metric
                    label={t('kpi.abandoned')}
                    help={t('help.kpi.abandoned')}
                    value={kpis.abandoned.toLocaleString()}
                    note={t('kpi.short', { n: String(kpis.short_abandoned) })}
                    tone={kpis.abandoned > 0 ? 'warning' : 'neutral'}
                  />
                  <Metric
                    label={t('kpi.sl')}
                    help={`${t('kpi.sl_tip', { n: String(kpis.sla_seconds), short: String(shortSeconds) })} ${t('kpi.sl_help', {
                      n: String(kpis.sla_seconds),
                      hit: String(kpis.sl_answered),
                      offered: String(kpis.offered),
                      short: String(kpis.short_abandoned),
                    })}`}
                    value={pct(kpis.service_level)}
                    note={t('kpi.sl_note', { hit: kpis.sl_answered, n: kpis.sla_seconds })}
                  />
                  <Metric label={t('kpi.asa')} help={t('help.kpi.asa')} value={fmtDur(kpis.asa_seconds)} />
                  <Metric label={t('kpi.aht')} help={t('help.kpi.aht')} value={fmtDur(kpis.aht_seconds)} />
                  <Metric label={t('kpi.abandon_wait')} help={t('help.kpi.abandon_wait')} value={fmtDur(kpis.avg_abandon_wait)} />
                  <Metric label={t('kpi.max_wait')} help={t('help.kpi.max_wait')} value={fmtDur(kpis.max_wait)} />
                </>
              ) : null}
              {has('wait_percentiles') && report.wait_percentiles ? (
                <>
                  <Metric label={t('kpi.p50')} value={fmtDur(report.wait_percentiles.p50)} />
                  <Metric label={t('kpi.p90')} value={fmtDur(report.wait_percentiles.p90)} />
                  <Metric label={t('kpi.p95')} value={fmtDur(report.wait_percentiles.p95)} />
                </>
              ) : null}
              {has('agent_kpis') ? (
                <>
                  <Metric label={t('kpi.missed')} help={t('help.kpi.missed')} value={(report.agent_kpis?.missed ?? 0).toLocaleString()} />
                  <Metric
                    label={t('kpi.pauses')}
                    help={t('help.kpi.pauses')}
                    value={(report.agent_kpis?.pauses ?? report.pause.pauses).toLocaleString()}
                    note={`${t('pause.open')}: ${report.agent_kpis?.open_pauses ?? report.pause.open}`}
                  />
                  <Metric label={t('kpi.pause_time')} help={t('help.kpi.pause_time')} value={fmtDur(report.agent_kpis?.pause_seconds ?? report.pause.paused_seconds)} />
                  <Metric label={t('kpi.unpause')} help={t('help.kpi.unpause')} value={(report.agent_kpis?.unpauses ?? 0).toLocaleString()} />
                  <Metric label={t('kpi.logins')} help={t('help.kpi.logins')} value={(report.agent_kpis?.logins ?? 0).toLocaleString()} />
                  <Metric label={t('kpi.talk')} help={t('help.kpi.talk')} value={fmtDur(report.agent_kpis?.talk_seconds ?? 0)} />
                </>
              ) : null}
              {has('productivity') && report.productivity ? (
                <>
                  <Metric label={t('kpi.answered')} value={report.productivity.answered.toLocaleString()} />
                  <Metric label={t('kpi.talk')} value={fmtDur(report.productivity.talk_seconds)} />
                  <Metric label={t('kpi.aht')} value={fmtDur(report.productivity.aht_seconds)} />
                </>
              ) : null}
              {has('peaks') && report.peaks ? (
                <>
                  <Metric label={t('kpi.peak_bucket')} value={report.peaks.peak_offered_bucket || '—'} note={`${t('kpi.offered')}: ${report.peaks.peak_offered}`} />
                  <Metric label={t('kpi.peak_wait')} value={fmtDur(report.peaks.peak_wait)} />
                  <Metric label={t('kpi.peak_talk')} value={fmtDur(report.peaks.peak_talk)} />
                </>
              ) : null}
            </>
          ) : undefined
        }
        picture={
          report && charts ? (
            <>
              {has('volume') ? (
                <ReportCard wide title={t('chart.volume')} help={t(charts.grain === 'hour' ? 'chart.volume.hour' : 'chart.volume.day')} action={<Legend items={series} />}>
                  {volume.length > 0 ? <Chart label={t('chart.volume')} days={volume.map((v) => v.bucket)} series={series} /> : <p className="ax-chart-empty">{t('empty')}</p>}
                </ReportCard>
              ) : null}
              {has('result_mix') ? (
                <ReportCard title={t('chart.mix')}>
                  <Split items={charts.result_mix.map((row) => ({ key: row.result, label: t(`result.${row.result}`), value: row.calls, tone: MIX_TONE[row.result] ?? 'off' }))} />
                </ReportCard>
              ) : null}
              {has('wait_buckets') ? (
                <ReportCard title={t('chart.wait')} help={t('chart.wait.lede')}>
                  <Ranking
                    empty={t('empty')}
                    items={charts.wait_buckets.map((row) => ({
                      key: row.id,
                      label: row.label,
                      value: row.total,
                      text: t('chart.wait.row', { total: row.total, abandoned: row.abandoned }),
                    }))}
                  />
                </ReportCard>
              ) : null}
              {has('talk_buckets') && report.talk_buckets ? (
                <ReportCard title={t('chart.talk')} help={t('chart.talk.lede')}>
                  <Ranking empty={t('empty')} items={report.talk_buckets.map((row) => ({ key: row.id, label: row.label, value: row.calls }))} />
                </ReportCard>
              ) : null}
              {has('by_agent') && agents.length > 0 ? (
                <ReportCard title={t('chart.agents')} help={t('chart.agents.lede')}>
                  <Ranking empty={t('empty.agents')} items={agents.slice(0, 12).map((row) => ({ key: row.agent, label: row.agent, value: row.answered }))} />
                </ReportCard>
              ) : null}
              {has('by_agent') && has('pause') && agents.length > 0 ? (
                <ReportCard title={t('chart.pause')} help={t('chart.pause.lede')}>
                  <Ranking
                    tone="warn"
                    empty={t('pause.empty')}
                    items={[...agents]
                      .sort((a, b) => b.pause_seconds - a.pause_seconds)
                      .slice(0, 12)
                      .map((row) => ({ key: row.agent, label: row.agent, value: row.pause_seconds, text: fmtDur(row.pause_seconds) }))}
                  />
                </ReportCard>
              ) : null}
              {has('heatmap') && heatDays.length > 0 ? (
                <ReportCard wide title={t('table.heatmap')}>
                  <Heatmap
                    label={t('table.heatmap')}
                    rows={heatDays.map((dow) => ({ key: String(dow), label: t(`dow.${dow}`) }))}
                    hours={Array.from({ length: 24 }, (_, hour) => hour)}
                    cell={(dow, hour) => {
                      const cell = heat.get(`${dow}-${hour}`);
                      return {
                        share: cell ? cell.offered / heatMax : null,
                        title: cell ? t('heat.cell', { day: t(`dow.${dow}`), hour: `${pad(hour)}:00`, offered: cell.offered, sl: pct(cell.service_level) }) : undefined,
                      };
                    }}
                  />
                </ReportCard>
              ) : null}
              {has('sl_formula') && kpis ? (
                <ReportCard wide title={t('sl.method.title')}>
                  <div className="ax-prose">
                    <p>{t('sl.method.lede', { n: String(kpis.sla_seconds) })}</p>
                    <p>
                      <strong>{t('sl.method.formula', { n: String(kpis.sla_seconds) })}</strong>
                    </p>
                    <p>
                      {slDenom > 0
                        ? t('sl.method.example', {
                            hit: String(kpis.sl_answered),
                            n: String(kpis.sla_seconds),
                            offered: String(kpis.offered),
                            short: String(kpis.short_abandoned),
                            denom: String(slDenom),
                            pct: pct(kpis.service_level),
                          })
                        : t('sl.method.example_empty')}
                    </p>
                    <ul>
                      {(['in', 'against', 'exclude'] as const).map((part) => (
                        <li key={part}>
                          <strong>{t(`sl.method.${part}`)}</strong> {t(`sl.method.${part}.body`, { n: String(kpis.sla_seconds), short: String(shortSeconds) })}
                        </li>
                      ))}
                    </ul>
                    <p>{t('sl.method.answer_rate')}</p>
                  </div>
                </ReportCard>
              ) : null}
            </>
          ) : undefined
        }
      >
        {has('period_delta') && report?.period_delta ? (
          <Section
            title={t('table.period_delta')}
            rows={Object.entries(report.period_delta)}
            rowKey={([metric]) => metric}
            {...none}
            cols={[
              ['metric', 'col.metric', '', ([metric]) => t(`kpi.${metric}`), true],
              ['current', 'col.current', '', ([metric, row]) => measure(metric, Number(row.current))],
              ['prior', 'col.prior', '', ([metric, row]) => measure(metric, Number(row.prior))],
              ['delta', 'col.delta', '', ([, row]) => (row.delta == null ? '—' : `${Math.round(row.delta * 100)}%`)],
            ]}
          />
        ) : null}
        {has('by_hour') && report?.by_hour ? (
          <Section
            title={t('table.by_hour')}
            rows={report.by_hour}
            rowKey={(row) => String(row.hour)}
            {...none}
            cols={[
              ['hour', 'col.hour', '', (row) => `${pad(row.hour)}:00`, true],
              ['offered', 'kpi.offered', 'help.kpi.offered', (row) => row.offered],
              ['answered', 'kpi.answered', 'help.kpi.answered', (row) => row.answered],
              ['abandoned', 'kpi.abandoned', 'help.kpi.abandoned', (row) => row.abandoned],
              ['sl', 'kpi.sl', 'help.kpi.sl', (row) => pct(row.service_level)],
            ]}
          />
        ) : null}
        {has('by_dow') && report?.by_dow ? (
          <Section
            title={t('table.by_dow')}
            rows={report.by_dow}
            rowKey={(row) => String(row.dow)}
            {...none}
            cols={[
              ['label', 'col.dow', '', (row) => row.label, true],
              ['offered', 'kpi.offered', 'help.kpi.offered', (row) => row.offered],
              ['answered', 'kpi.answered', 'help.kpi.answered', (row) => row.answered],
              ['abandoned', 'kpi.abandoned', 'help.kpi.abandoned', (row) => row.abandoned],
              ['sl', 'kpi.sl', 'help.kpi.sl', (row) => pct(row.service_level)],
            ]}
          />
        ) : null}
        {has('by_queue') && report ? (
          <Section
            title={t('table.queues')}
            rows={report.by_queue}
            rowKey={(row) => row.queue}
            {...none}
            cols={[
              ['queue', 'col.queue', 'help.col.queue', (row) => row.queue, true],
              ['offered', 'kpi.offered', 'help.kpi.offered', (row) => row.offered],
              ['answered', 'kpi.answered', 'help.kpi.answered', (row) => row.answered],
              ['abandoned', 'kpi.abandoned', 'help.kpi.abandoned', (row) => row.abandoned],
              ['sl', 'kpi.sl', 'help.kpi.sl', (row) => pct(row.service_level)],
              ['asa', 'kpi.asa', 'help.kpi.asa', (row) => fmtDur(row.asa_seconds)],
              ['aht', 'kpi.aht', 'help.kpi.aht', (row) => fmtDur(row.aht_seconds)],
              ['max', 'kpi.max_wait', 'help.kpi.max_wait', (row) => fmtDur(row.max_wait)],
            ]}
          />
        ) : null}
        {has('by_agent') && report ? (
          <Section
            title={t('table.agents')}
            rows={report.by_agent}
            rowKey={(row) => row.agent}
            empty={t('empty.agents')}
            emptyBody={t('empty.agents.body')}
            cols={[
              ['agent', 'col.agent', 'help.col.agent', (row) => row.agent, true],
              ['answered', 'kpi.answered', 'help.kpi.answered', (row) => row.answered],
              ['missed', 'kpi.missed', 'help.kpi.missed', (row) => row.missed],
              ['aht', 'kpi.aht', 'help.kpi.aht', (row) => fmtDur(row.aht_seconds)],
              ['talk', 'kpi.talk', 'help.kpi.talk', (row) => fmtDur(row.talk_seconds)],
              ['pauses', 'kpi.pauses', 'help.kpi.pauses', (row) => row.pauses],
              ['pause_time', 'kpi.pause_time', 'help.kpi.pause_time', (row) => fmtDur(row.pause_seconds)],
              ['unpause', 'kpi.unpause', 'help.kpi.unpause', (row) => row.unpauses],
              ['open', 'pause.open', '', (row) => row.open_pauses],
            ]}
          />
        ) : null}
        {has('agent_by_queue') && report?.agent_by_queue && report.agent_by_queue.length > 0 ? (
          <Section
            title={t('table.agent_by_queue')}
            rows={report.agent_by_queue}
            rowKey={(row) => `${row.agent}-${row.queue}`}
            {...none}
            cols={[
              ['agent', 'col.agent', 'help.col.agent', (row) => row.agent, true],
              ['queue', 'col.queue', 'help.col.queue', (row) => row.queue, true],
              ['answered', 'kpi.answered', 'help.kpi.answered', (row) => row.answered],
              ['talk', 'kpi.talk', 'help.kpi.talk', (row) => fmtDur(row.talk_seconds)],
            ]}
          />
        ) : null}
        {has('pause') && report ? (
          <Section
            title={t('pause.title')}
            rows={report.pause.by_reason}
            rowKey={(row) => row.code}
            {...noPause}
            cols={[
              ['reason', 'col.reason', 'help.col.reason', (row) => row.label || row.code, true],
              ['pauses', 'col.pauses', 'help.col.pauses', (row) => row.pauses],
              ['duration', 'col.duration', 'help.col.duration', (row) => fmtDur(row.seconds)],
            ]}
          />
        ) : null}
        {has('pause_by_agent') && report ? (
          <Section
            title={t('table.pause_by_agent')}
            help={t('table.pause_by_agent.lede')}
            rows={report.pause_by_agent?.rows ?? []}
            rowKey={(row) => `${row.extension_id}-${row.code}`}
            {...noPause}
            cols={[
              ['agent', 'col.agent', 'help.col.agent', (row) => row.agent, true],
              ['reason', 'col.reason', 'help.col.reason', (row) => row.label || row.code, true],
              ['pauses', 'col.pauses', 'help.col.pauses', (row) => row.pauses],
              ['duration', 'col.duration', 'help.col.duration', (row) => fmtDur(row.seconds)],
            ]}
          />
        ) : null}
        {has('missed_rings') && report?.missed_rings ? (
          <Section
            title={t('table.missed')}
            rows={report.missed_rings.map((row, index) => ({ ...row, key: `${row.agent}-${row.occurred_at ?? ''}-${index}` }))}
            rowKey={(row) => row.key}
            empty={t('empty.missed')}
            emptyBody={t('empty.missed.body')}
            cols={[
              ['when', 'col.when', 'help.col.when', (row) => row.occurred_at || '—', true],
              ['agent', 'col.agent', 'help.col.agent', (row) => row.agent, true],
              ['queue', 'col.queue', 'help.col.queue', (row) => row.queue_name || '—', true],
            ]}
          />
        ) : null}
        {has('breaches') && report?.breaches ? (
          <Section
            title={t('table.breaches')}
            rows={report.breaches}
            rowKey={(row) => row.id}
            empty={t('empty.breaches')}
            emptyBody={t('empty.breaches.body')}
            cols={[
              ['when', 'col.when', 'help.col.when', (row) => row.offered_at, true],
              ['queue', 'col.queue', 'help.col.queue', (row) => row.queue_name, true],
              ['caller', 'col.caller', 'help.col.caller', (row) => row.caller || '—', true],
              ['agent', 'col.agent', 'help.col.agent', agentOf, true],
              ['wait', 'col.wait', 'help.col.wait', (row) => fmtDur(row.wait_seconds)],
            ]}
          />
        ) : null}
        {has('outliers') && report?.outliers ? (
          <Section
            title={t('table.outliers')}
            rows={report.outliers}
            rowKey={(row) => row.id}
            empty={t('empty.outliers')}
            emptyBody={t('empty.outliers.body')}
            cols={[
              ['when', 'col.when', 'help.col.when', (row) => row.offered_at, true],
              ['queue', 'col.queue', 'help.col.queue', (row) => row.queue_name, true],
              ['agent', 'col.agent', 'help.col.agent', agentOf, true],
              ['talk', 'col.talk', 'help.col.talk', (row) => fmtDur(row.talk_seconds)],
              ['wait', 'col.wait', 'help.col.wait', (row) => fmtDur(row.wait_seconds)],
            ]}
          />
        ) : null}
        {has('calls') && report ? (
          <Section
            title={t('table.calls')}
            rows={report.calls}
            rowKey={(row) => row.id}
            {...none}
            cols={[
              ['when', 'col.when', 'help.col.when', (row) => row.offered_at, true],
              ['queue', 'col.queue', 'help.col.queue', (row) => row.queue_name, true],
              ['caller', 'col.caller', 'help.col.caller', (row) => row.caller || '—', true],
              ['agent', 'col.agent', 'help.col.agent', agentOf, true],
              ['disposition', 'col.disposition', 'help.col.disposition', (row) => t(`result.${resultKey(row.disposition)}`), true],
              ['wait', 'col.wait', 'help.col.wait', (row) => fmtDur(row.wait_seconds)],
              ['talk', 'col.talk', 'help.col.talk', (row) => fmtDur(row.talk_seconds)],
            ]}
          />
        ) : null}
      </ReportFrame>
    </Page>
  );
}
