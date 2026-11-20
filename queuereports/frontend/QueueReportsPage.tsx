import { useCallback, useEffect, useRef, useState, type PointerEvent as ReactPointerEvent } from 'react';
import { api, axFetch } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, ColHelp, EmptyState, HelpTip, Page, Spinner, Table } from '@captaincore/ui';
import { hasSection, type CatalogCategory, type CatalogReport, type ReportSection } from './reportCatalog';
import './queuereports.css';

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
type View = 'categories' | 'reports' | 'run';

const PRESETS: Array<{ key: PresetKey; label: string }> = [
  { key: 'today', label: 'Today' },
  { key: 'yesterday', label: 'Yesterday' },
  { key: '7d', label: '7 days' },
  { key: '30d', label: '30 days' },
  { key: 'month', label: 'This month' },
];

const MIX_COLOR: Record<string, string> = {
  answered: '#12805c',
  abandoned: '#c2410c',
  overflow: '#b45309',
  other: '#64748b',
};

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

function donutGradient(mix: MixRow[], total: number): string {
  if (total <= 0 || mix.length === 0) {
    return 'conic-gradient(#e2e8f0 0 100%)';
  }
  let acc = 0;
  const parts: string[] = [];
  mix.forEach((row, i) => {
    const start = (acc / total) * 100;
    acc += row.calls;
    const end = i === mix.length - 1 ? 100 : (acc / total) * 100;
    parts.push(`${MIX_COLOR[row.result] ?? '#64748b'} ${start}% ${end}%`);
  });
  return `conic-gradient(${parts.join(', ')})`;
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

export function QueueReportsPage() {
  const t = useT('queuereports');
  const initial = presetRange('7d');
  const [view, setView] = useState<View>('categories');
  const [categories, setCategories] = useState<CatalogCategory[]>([]);
  const [categoryId, setCategoryId] = useState('');
  const [template, setTemplate] = useState('performance');
  const [from, setFrom] = useState(initial.from);
  const [to, setTo] = useState(initial.to);
  const [queueId, setQueueId] = useState('');
  const [agentId, setAgentId] = useState('');
  const [sla, setSla] = useState('20');
  const [preset, setPreset] = useState<PresetKey | ''>('7d');
  const [applied, setApplied] = useState<Filters>({
    from: initial.from,
    to: initial.to,
    queue_id: '',
    agent_id: '',
    template: 'performance',
    sla: '20',
  });
  const [queues, setQueues] = useState<QueueOpt[]>([]);
  const [agentOptions, setAgentOptions] = useState<AgentOpt[]>([]);
  const [report, setReport] = useState<Report | null>(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(true);
  const [volHover, setVolHover] = useState<{ point: VolumePoint; x: number; y: number } | null>(null);
  const [waitHover, setWaitHover] = useState<WaitRow | null>(null);
  const [agentHover, setAgentHover] = useState<string | null>(null);
  const volRef = useRef<HTMLDivElement | null>(null);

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
      setError('');
      setBusy(true);
      try {
        const res = await api('GET', `/api/v1/queue-analytics/performance?${qs(filters)}`);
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
        setBusy(false);
      }
    },
    [t],
  );

  useEffect(() => {
    void (async () => {
      setBusy(true);
      try {
        await loadCatalog();
      } finally {
        setBusy(false);
      }
    })();
  }, [loadCatalog]);

  const activeCategory = categories.find((c) => c.id === categoryId) ?? null;
  const activeReportMeta: CatalogReport | null =
    activeCategory?.reports.find((r) => r.id === template) ??
    categories.flatMap((c) => c.reports).find((r) => r.id === template) ??
    null;

  function draftFilters(nextTemplate = template): Filters {
    return { from, to, queue_id: queueId, agent_id: agentId, template: nextTemplate, sla };
  }

  function openCategory(id: string): void {
    setCategoryId(id);
    setView('reports');
    setReport(null);
  }

  function openReport(id: string): void {
    setTemplate(id);
    const next = draftFilters(id);
    setApplied(next);
    setView('run');
    setVolHover(null);
    void load(next);
  }

  function apply(): void {
    const next = draftFilters();
    setApplied(next);
    setVolHover(null);
    void load(next);
  }

  function applyPreset(key: PresetKey): void {
    const next = presetRange(key);
    setFrom(next.from);
    setTo(next.to);
    setPreset(key);
    setVolHover(null);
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
  const maxVol = Math.max(1, ...(charts?.volume ?? []).map((v) => v.offered));
  const maxWait = Math.max(1, ...(charts?.wait_buckets ?? []).map((v) => v.total));
  const maxTalk = Math.max(1, ...(report?.talk_buckets ?? []).map((v) => v.calls));
  const mixTotal = (charts?.result_mix ?? []).reduce((n, row) => n + row.calls, 0);
  const shortSeconds = kpis?.short_abandon_seconds ?? 5;
  const slDenom = kpis ? Math.max(0, kpis.offered - kpis.short_abandoned) : 0;
  const dirty =
    from !== applied.from ||
    to !== applied.to ||
    queueId !== applied.queue_id ||
    agentId !== applied.agent_id ||
    sla !== applied.sla ||
    template !== applied.template;
  const showAgentFilter =
    hasSection(activeReportMeta?.sections, 'pause_by_agent') || hasSection(activeReportMeta?.sections, 'by_agent');

  function onVolPointer(point: VolumePoint, e: ReactPointerEvent<HTMLDivElement>): void {
    const box = volRef.current?.getBoundingClientRect();
    if (!box) {
      return;
    }
    setVolHover({
      point,
      x: Math.min(box.width - 12, Math.max(12, e.clientX - box.left)),
      y: Math.max(8, e.clientY - box.top - 8),
    });
  }

  return (
    <Page
      className="qr-page"
      title={t('title')}
      lede={t('lede')}
      actions={
        view === 'run' ? (
          <div className="qr-export">
            <Button type="button" variant="secondary" disabled={busy} onClick={() => void download('pdf')}>
              {t('export.pdf')}
            </Button>
            <Button type="button" variant="secondary" disabled={busy} onClick={() => void download('csv')}>
              {t('export.csv')}
            </Button>
            <Button type="button" variant="ghost" disabled={busy} onClick={() => void download('json')}>
              {t('export.json')}
            </Button>
          </div>
        ) : null
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}

      <nav className="qr-crumb" aria-label={t('nav.crumb')}>
        <button type="button" className={view === 'categories' ? 'is-active' : ''} onClick={() => setView('categories')}>
          {t('nav.categories')}
        </button>
        {activeCategory ? (
          <>
            <span aria-hidden>/</span>
            <button
              type="button"
              className={view === 'reports' ? 'is-active' : ''}
              onClick={() => {
                setView('reports');
                setReport(null);
              }}
            >
              {t(activeCategory.label_key)}
            </button>
          </>
        ) : null}
        {view === 'run' && activeReportMeta ? (
          <>
            <span aria-hidden>/</span>
            <span className="is-current">{t(activeReportMeta.label_key)}</span>
          </>
        ) : null}
      </nav>

      {view === 'categories' ? (
        <div className={`qr-body${busy ? ' is-loading' : ''}`}>
          {busy ? (
            <div className="qr-body__spinner">
              <Spinner block />
            </div>
          ) : null}
          <div className="qr-cats">
            {categories.map((cat) => (
              <button key={cat.id} type="button" className="qr-cat" onClick={() => openCategory(cat.id)}>
                <strong>{t(cat.label_key)}</strong>
                <span>{t(cat.lede_key)}</span>
                <em>{t('cat.count', { n: String(cat.report_count) })}</em>
              </button>
            ))}
          </div>
        </div>
      ) : null}

      {view === 'reports' && activeCategory ? (
        <div className="qr-reports">
          <header className="qr-reports__head">
            <h2>{t(activeCategory.label_key)}</h2>
            <p>{t(activeCategory.lede_key)}</p>
          </header>
          <div className="qr-templates">
            {activeCategory.reports.map((row) => (
              <button key={row.id} type="button" onClick={() => openReport(row.id)}>
                <strong>{t(row.label_key)}</strong>
                <span>{t(row.lede_key)}</span>
              </button>
            ))}
          </div>
        </div>
      ) : null}

      {view === 'run' ? (
        <>
          <div className="qr-toolbar">
            <div className="qr-presets" role="group" aria-label={t('filter.range')}>
              {PRESETS.map((row) => (
                <button
                  key={row.key}
                  type="button"
                  className={preset === row.key ? 'is-active' : ''}
                  onClick={() => applyPreset(row.key)}
                >
                  {t(`preset.${row.key}`)}
                </button>
              ))}
            </div>
            <label>
              {t('filter.from')}
              <input
                type="datetime-local"
                value={from}
                onChange={(e) => {
                  setFrom(e.target.value);
                  setPreset('');
                }}
              />
            </label>
            <label>
              {t('filter.to')}
              <input
                type="datetime-local"
                value={to}
                onChange={(e) => {
                  setTo(e.target.value);
                  setPreset('');
                }}
              />
            </label>
            <label>
              {t('filter.queue')}
              <select value={queueId} onChange={(e) => setQueueId(e.target.value)}>
                <option value="">{t('filter.queue.all')}</option>
                {queues.map((row) => (
                  <option key={row.id} value={row.id}>
                    {row.name} ({row.number})
                  </option>
                ))}
              </select>
            </label>
            {showAgentFilter ? (
              <label>
                {t('filter.agent')}
                <select value={agentId} onChange={(e) => setAgentId(e.target.value)}>
                  <option value="">{t('filter.agent.all')}</option>
                  {agentOptions.map((row) => (
                    <option key={row.id} value={row.id}>
                      {row.label}
                    </option>
                  ))}
                </select>
              </label>
            ) : null}
            <label>
              <span className="qr-filter-label">
                {t('filter.sla')}
                <HelpTip float label={t('filter.sla')} help={t('filter.sla.help')} />
              </span>
              <select value={sla} onChange={(e) => setSla(e.target.value)}>
                <option value="15">15s</option>
                <option value="20">20s</option>
                <option value="30">30s</option>
                <option value="45">45s</option>
                <option value="60">60s</option>
              </select>
            </label>
            <Button type="button" disabled={busy} onClick={apply}>
              {busy ? t('filter.applying') : t('filter.apply')}
            </Button>
          </div>
          {dirty && !busy ? <p className="qr-pending">{t('filter.pending')}</p> : null}

          <div className={`qr-body${busy ? ' is-loading' : ''}`}>
            {busy ? (
              <div className="qr-body__spinner">
                <Spinner block />
              </div>
            ) : null}
            <div className="qr-body__content">
              {activeReportMeta ? (
                <header className="qr-run-head">
                  <h2>{t(activeReportMeta.label_key)}</h2>
                  <p>{t(activeReportMeta.lede_key)}</p>
                </header>
              ) : null}

              {sec(report, 'kpis') && kpis ? (
                <div className="qr-kpis">
                  <div>
                    <span className="qr-kpi-label">
                      <ColHelp label={t('kpi.offered')} help={t('help.kpi.offered')} />
                    </span>
                    <strong>{kpis.offered}</strong>
                  </div>
                  <div>
                    <span className="qr-kpi-label">
                      <ColHelp label={t('kpi.answered')} help={t('help.kpi.answered')} />
                    </span>
                    <strong>{kpis.answered}</strong>
                    <small>
                      {t('kpi.answer_rate')}: {pct(kpis.answer_rate)}
                    </small>
                  </div>
                  <div className={kpis.abandoned > 0 ? 'is-warn' : undefined}>
                    <span className="qr-kpi-label">
                      <ColHelp label={t('kpi.abandoned')} help={t('help.kpi.abandoned')} />
                    </span>
                    <strong>{kpis.abandoned}</strong>
                    <small>{t('kpi.short', { n: String(kpis.short_abandoned) })}</small>
                  </div>
                  <div>
                    <span className="qr-kpi-label">
                      {t('kpi.sl')}
                      <HelpTip
                        float
                        label={t('kpi.sl')}
                        help={t('kpi.sl_tip', {
                          n: String(kpis.sla_seconds),
                          short: String(shortSeconds),
                        })}
                      />
                    </span>
                    <strong>{pct(kpis.service_level)}</strong>
                    <small>
                      {t('kpi.sl_help', {
                        n: String(kpis.sla_seconds),
                        hit: String(kpis.sl_answered),
                        offered: String(kpis.offered),
                        short: String(kpis.short_abandoned),
                      })}
                    </small>
                  </div>
                  <div>
                    <span className="qr-kpi-label">
                      <ColHelp label={t('kpi.asa')} help={t('help.kpi.asa')} />
                    </span>
                    <strong>{fmtDur(kpis.asa_seconds)}</strong>
                  </div>
                  <div>
                    <span className="qr-kpi-label">
                      <ColHelp label={t('kpi.aht')} help={t('help.kpi.aht')} />
                    </span>
                    <strong>{fmtDur(kpis.aht_seconds)}</strong>
                  </div>
                  <div>
                    <span className="qr-kpi-label">
                      <ColHelp label={t('kpi.abandon_wait')} help={t('help.kpi.abandon_wait')} />
                    </span>
                    <strong>{fmtDur(kpis.avg_abandon_wait)}</strong>
                  </div>
                  <div>
                    <span className="qr-kpi-label">
                      <ColHelp label={t('kpi.max_wait')} help={t('help.kpi.max_wait')} />
                    </span>
                    <strong>{fmtDur(kpis.max_wait)}</strong>
                  </div>
                </div>
              ) : null}

              {sec(report, 'sl_formula') && kpis ? (
                <section className="qr-method" aria-labelledby="qr-sl-method">
                  <header>
                    <h2 id="qr-sl-method">{t('sl.method.title')}</h2>
                    <p>{t('sl.method.lede', { n: String(kpis.sla_seconds) })}</p>
                  </header>
                  <p className="qr-method__formula">{t('sl.method.formula', { n: String(kpis.sla_seconds) })}</p>
                  <p className="qr-method__example">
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
                    <li>
                      <strong>{t('sl.method.in')}</strong>
                      {t('sl.method.in.body', { n: String(kpis.sla_seconds) })}
                    </li>
                    <li>
                      <strong>{t('sl.method.against')}</strong>
                      {t('sl.method.against.body', { n: String(kpis.sla_seconds), short: String(shortSeconds) })}
                    </li>
                    <li>
                      <strong>{t('sl.method.exclude')}</strong>
                      {t('sl.method.exclude.body', { short: String(shortSeconds) })}
                    </li>
                  </ul>
                  <p className="qr-method__note">{t('sl.method.answer_rate')}</p>
                </section>
              ) : null}

              {sec(report, 'period_delta') && report?.period_delta ? (
                <>
                  <h2 className="qr-section">{t('table.period_delta')}</h2>
                  <Table
                    columns={[
                      { key: 'metric', header: t('col.metric') },
                      { key: 'current', header: t('col.current') },
                      { key: 'prior', header: t('col.prior') },
                      { key: 'delta', header: t('col.delta') },
                    ]}
                    rows={Object.entries(report.period_delta).map(([metric, row]) => ({
                      key: metric,
                      metric: t(`kpi.${metric}`),
                      current:
                        metric === 'service_level' || metric === 'answer_rate'
                          ? pct(Number(row.current))
                          : metric.endsWith('_seconds') || metric === 'max_wait'
                            ? fmtDur(Number(row.current))
                            : String(row.current),
                      prior:
                        metric === 'service_level' || metric === 'answer_rate'
                          ? pct(Number(row.prior))
                          : metric.endsWith('_seconds') || metric === 'max_wait'
                            ? fmtDur(Number(row.prior))
                            : String(row.prior),
                      delta: row.delta == null ? '—' : `${Math.round(row.delta * 100)}%`,
                    }))}
                  />
                </>
              ) : null}

              {sec(report, 'wait_percentiles') && report?.wait_percentiles ? (
                <div className="qr-kpis">
                  <div>
                    <span className="qr-kpi-label">{t('kpi.p50')}</span>
                    <strong>{fmtDur(report.wait_percentiles.p50)}</strong>
                  </div>
                  <div>
                    <span className="qr-kpi-label">{t('kpi.p90')}</span>
                    <strong>{fmtDur(report.wait_percentiles.p90)}</strong>
                  </div>
                  <div>
                    <span className="qr-kpi-label">{t('kpi.p95')}</span>
                    <strong>{fmtDur(report.wait_percentiles.p95)}</strong>
                  </div>
                </div>
              ) : null}

              {sec(report, 'agent_kpis') && report ? (
                <div className="qr-kpis">
                  <div>
                    <span className="qr-kpi-label">
                      <ColHelp label={t('kpi.missed')} help={t('help.kpi.missed')} />
                    </span>
                    <strong>{report.agent_kpis?.missed ?? 0}</strong>
                  </div>
                  <div>
                    <span className="qr-kpi-label">
                      <ColHelp label={t('kpi.pauses')} help={t('help.kpi.pauses')} />
                    </span>
                    <strong>{report.agent_kpis?.pauses ?? report.pause.pauses}</strong>
                    <small>
                      {t('pause.open')}: {report.agent_kpis?.open_pauses ?? report.pause.open}
                    </small>
                  </div>
                  <div>
                    <span className="qr-kpi-label">
                      <ColHelp label={t('kpi.pause_time')} help={t('help.kpi.pause_time')} />
                    </span>
                    <strong>{fmtDur(report.agent_kpis?.pause_seconds ?? report.pause.paused_seconds)}</strong>
                  </div>
                  <div>
                    <span className="qr-kpi-label">
                      <ColHelp label={t('kpi.unpause')} help={t('help.kpi.unpause')} />
                    </span>
                    <strong>{report.agent_kpis?.unpauses ?? 0}</strong>
                  </div>
                  <div>
                    <span className="qr-kpi-label">
                      <ColHelp label={t('kpi.logins')} help={t('help.kpi.logins')} />
                    </span>
                    <strong>{report.agent_kpis?.logins ?? 0}</strong>
                  </div>
                  <div>
                    <span className="qr-kpi-label">
                      <ColHelp label={t('kpi.talk')} help={t('help.kpi.talk')} />
                    </span>
                    <strong>{fmtDur(report.agent_kpis?.talk_seconds ?? 0)}</strong>
                  </div>
                </div>
              ) : null}

              {sec(report, 'productivity') && report?.productivity ? (
                <div className="qr-kpis">
                  <div>
                    <span className="qr-kpi-label">{t('kpi.answered')}</span>
                    <strong>{report.productivity.answered}</strong>
                  </div>
                  <div>
                    <span className="qr-kpi-label">{t('kpi.talk')}</span>
                    <strong>{fmtDur(report.productivity.talk_seconds)}</strong>
                  </div>
                  <div>
                    <span className="qr-kpi-label">{t('kpi.aht')}</span>
                    <strong>{fmtDur(report.productivity.aht_seconds)}</strong>
                  </div>
                </div>
              ) : null}

              {sec(report, 'by_agent') && report && report.by_agent.length > 0 ? (
                <div className="qr-charts qr-charts--agents">
                  <section className="qr-chart">
                    <header>
                      <h2>{t('chart.agents')}</h2>
                      <p>{t('chart.agents.lede')}</p>
                    </header>
                    <ul className="qr-wait qr-agent-bars">
                      {report.by_agent.slice(0, 12).map((row) => {
                        const maxAns = Math.max(1, ...report.by_agent.map((a) => a.answered));
                        return (
                          <li
                            key={`ans-${row.agent}`}
                            onMouseEnter={() => setAgentHover(`ans:${row.agent}`)}
                            onMouseLeave={() => setAgentHover(null)}
                          >
                            <span title={row.agent}>{row.agent}</span>
                            <b>
                              <i style={{ width: `${Math.round((row.answered / maxAns) * 100)}%` }} />
                            </b>
                            <em>{row.answered}</em>
                            {agentHover === `ans:${row.agent}` ? (
                              <div className="qr-tip qr-tip--inline" role="tooltip">
                                {t('kpi.missed')}: <strong>{row.missed}</strong>
                                {' · '}
                                {t('kpi.aht')}: <strong>{fmtDur(row.aht_seconds)}</strong>
                                {' · '}
                                {t('kpi.talk')}: <strong>{fmtDur(row.talk_seconds)}</strong>
                              </div>
                            ) : null}
                          </li>
                        );
                      })}
                    </ul>
                  </section>
                  {sec(report, 'pause') ? (
                    <section className="qr-chart">
                      <header>
                        <h2>{t('chart.pause')}</h2>
                        <p>{t('chart.pause.lede')}</p>
                      </header>
                      <ul className="qr-wait qr-agent-bars">
                        {report.by_agent
                          .slice()
                          .sort((a, b) => b.pause_seconds - a.pause_seconds)
                          .slice(0, 12)
                          .map((row) => {
                            const maxPause = Math.max(1, ...report.by_agent.map((a) => a.pause_seconds));
                            return (
                              <li
                                key={`pause-${row.agent}`}
                                onMouseEnter={() => setAgentHover(`pause:${row.agent}`)}
                                onMouseLeave={() => setAgentHover(null)}
                              >
                                <span title={row.agent}>{row.agent}</span>
                                <b>
                                  <i style={{ width: `${Math.round((row.pause_seconds / maxPause) * 100)}%` }} />
                                </b>
                                <em>{fmtDur(row.pause_seconds)}</em>
                                {agentHover === `pause:${row.agent}` ? (
                                  <div className="qr-tip qr-tip--inline" role="tooltip">
                                    {t('kpi.pauses')}: <strong>{row.pauses}</strong>
                                    {' · '}
                                    {t('kpi.unpause')}: <strong>{row.unpauses}</strong>
                                    {' · '}
                                    {t('pause.open')}: <strong>{row.open_pauses}</strong>
                                  </div>
                                ) : null}
                              </li>
                            );
                          })}
                      </ul>
                    </section>
                  ) : null}
                </div>
              ) : null}

              {(sec(report, 'volume') || sec(report, 'result_mix') || sec(report, 'wait_buckets')) && charts ? (
                <div className="qr-charts">
                  {sec(report, 'volume') ? (
                    <section className="qr-chart qr-chart--volume">
                      <header>
                        <h2>{t('chart.volume')}</h2>
                        <p>{t(charts.grain === 'hour' ? 'chart.volume.hour' : 'chart.volume.day')}</p>
                      </header>
                      <div className="qr-plot" ref={volRef} onMouseLeave={() => setVolHover(null)}>
                        <div className="qr-bars">
                          {(charts.volume ?? []).map((v) => {
                            const h = Math.max(2, Math.round((v.offered / maxVol) * 100));
                            const a = v.offered > 0 ? (v.answered / v.offered) * 100 : 0;
                            const b = v.offered > 0 ? (v.abandoned / v.offered) * 100 : 0;
                            const c = Math.max(0, 100 - a - b);
                            return (
                              <div
                                key={v.bucket}
                                className={`qr-bar${volHover?.point.bucket === v.bucket ? ' is-active' : ''}`}
                                onMouseEnter={(e) => onVolPointer(v, e)}
                                onMouseMove={(e) => onVolPointer(v, e)}
                              >
                                <div className="qr-bar__track" style={{ height: `${h}%` }}>
                                  <span className="is-ans" style={{ height: `${a}%` }} />
                                  <span className="is-abn" style={{ height: `${b}%` }} />
                                  <span className="is-ovf" style={{ height: `${c}%` }} />
                                </div>
                                <small>{v.bucket.slice(charts.grain === 'hour' ? 11 : 5)}</small>
                              </div>
                            );
                          })}
                        </div>
                        {volHover ? (
                          <div className="qr-tip" style={{ left: volHover.x, top: volHover.y }} role="tooltip">
                            <div className="qr-tip__when">{volHover.point.bucket}</div>
                            <div>
                              {t('kpi.offered')}: <strong>{volHover.point.offered}</strong>
                            </div>
                            <div>
                              {t('kpi.answered')}: <strong>{volHover.point.answered}</strong>
                            </div>
                            <div>
                              {t('kpi.abandoned')}: <strong>{volHover.point.abandoned}</strong>
                            </div>
                            <div>
                              {t('kpi.overflow')}: <strong>{volHover.point.overflow}</strong>
                            </div>
                            <div>
                              {t('kpi.sl_hit')}: <strong>{volHover.point.sl_answered}</strong>
                            </div>
                          </div>
                        ) : null}
                      </div>
                      <ul className="qr-legend">
                        <li>
                          <i className="is-ans" /> {t('kpi.answered')}
                        </li>
                        <li>
                          <i className="is-abn" /> {t('kpi.abandoned')}
                        </li>
                        <li>
                          <i className="is-ovf" /> {t('kpi.overflow')}
                        </li>
                      </ul>
                    </section>
                  ) : null}

                  {sec(report, 'result_mix') ? (
                    <section className="qr-chart">
                      <header>
                        <h2>{t('chart.mix')}</h2>
                        <p>{t(activeReportMeta?.lede_key ?? 'lede')}</p>
                      </header>
                      <div className="qr-disp">
                        <div
                          className="qr-donut"
                          style={{ background: donutGradient(charts.result_mix, mixTotal) }}
                          aria-hidden
                        />
                        <ul>
                          {(charts.result_mix ?? []).map((row) => (
                            <li key={row.result}>
                              <i style={{ background: MIX_COLOR[row.result] ?? '#64748b' }} />
                              {t(`result.${row.result}`)} <strong>{row.calls}</strong>
                            </li>
                          ))}
                        </ul>
                      </div>
                    </section>
                  ) : null}

                  {sec(report, 'wait_buckets') ? (
                    <section className="qr-chart">
                      <header>
                        <h2>{t('chart.wait')}</h2>
                        <p>{t('chart.wait.lede')}</p>
                      </header>
                      <ul className="qr-wait">
                        {(charts.wait_buckets ?? []).map((row) => (
                          <li
                            key={row.id}
                            onMouseEnter={() => setWaitHover(row)}
                            onMouseLeave={() => setWaitHover(null)}
                          >
                            <span>{row.label}</span>
                            <b>
                              <i style={{ width: `${Math.round((row.total / maxWait) * 100)}%` }} />
                            </b>
                            <em>{row.total}</em>
                            {waitHover?.id === row.id ? (
                              <div className="qr-tip qr-tip--inline" role="tooltip">
                                {t('kpi.answered')}: <strong>{row.answered}</strong>
                                {' · '}
                                {t('kpi.abandoned')}: <strong>{row.abandoned}</strong>
                              </div>
                            ) : null}
                          </li>
                        ))}
                      </ul>
                    </section>
                  ) : null}
                </div>
              ) : null}

              {sec(report, 'talk_buckets') && report?.talk_buckets ? (
                <section className="qr-chart">
                  <header>
                    <h2>{t('chart.talk')}</h2>
                    <p>{t('chart.talk.lede')}</p>
                  </header>
                  <ul className="qr-wait">
                    {report.talk_buckets.map((row) => (
                      <li key={row.id}>
                        <span>{row.label}</span>
                        <b>
                          <i style={{ width: `${Math.round((row.calls / maxTalk) * 100)}%` }} />
                        </b>
                        <em>{row.calls}</em>
                      </li>
                    ))}
                  </ul>
                </section>
              ) : null}

              {sec(report, 'peaks') && report?.peaks ? (
                <div className="qr-kpis">
                  <div>
                    <span className="qr-kpi-label">{t('kpi.peak_bucket')}</span>
                    <strong>{report.peaks.peak_offered_bucket || '—'}</strong>
                    <small>
                      {t('kpi.offered')}: {report.peaks.peak_offered}
                    </small>
                  </div>
                  <div>
                    <span className="qr-kpi-label">{t('kpi.peak_wait')}</span>
                    <strong>{fmtDur(report.peaks.peak_wait)}</strong>
                  </div>
                  <div>
                    <span className="qr-kpi-label">{t('kpi.peak_talk')}</span>
                    <strong>{fmtDur(report.peaks.peak_talk)}</strong>
                  </div>
                </div>
              ) : null}

              {sec(report, 'by_hour') && report?.by_hour ? (
                <>
                  <h2 className="qr-section">{t('table.by_hour')}</h2>
                  <Table
                    columns={[
                      { key: 'hour', header: t('col.hour') },
                      { key: 'offered', header: t('kpi.offered') },
                      { key: 'answered', header: t('kpi.answered') },
                      { key: 'abandoned', header: t('kpi.abandoned') },
                      { key: 'sl', header: t('kpi.sl') },
                    ]}
                    rows={report.by_hour.map((row) => ({
                      key: String(row.hour),
                      hour: `${pad(row.hour)}:00`,
                      offered: String(row.offered),
                      answered: String(row.answered),
                      abandoned: String(row.abandoned),
                      sl: pct(row.service_level),
                    }))}
                  />
                </>
              ) : null}

              {sec(report, 'by_dow') && report?.by_dow ? (
                <>
                  <h2 className="qr-section">{t('table.by_dow')}</h2>
                  <Table
                    columns={[
                      { key: 'label', header: t('col.dow') },
                      { key: 'offered', header: t('kpi.offered') },
                      { key: 'answered', header: t('kpi.answered') },
                      { key: 'abandoned', header: t('kpi.abandoned') },
                      { key: 'sl', header: t('kpi.sl') },
                    ]}
                    rows={report.by_dow.map((row) => ({
                      key: String(row.dow),
                      label: row.label,
                      offered: String(row.offered),
                      answered: String(row.answered),
                      abandoned: String(row.abandoned),
                      sl: pct(row.service_level),
                    }))}
                  />
                </>
              ) : null}

              {sec(report, 'heatmap') && report?.heatmap && report.heatmap.length > 0 ? (
                <>
                  <h2 className="qr-section">{t('table.heatmap')}</h2>
                  <div className="qr-heat" role="img" aria-label={t('table.heatmap')}>
                    {report.heatmap.map((cell) => {
                      const intensity = Math.min(1, cell.offered / Math.max(1, ...report.heatmap!.map((c) => c.offered)));
                      return (
                        <div
                          key={`${cell.dow}-${cell.hour}`}
                          className="qr-heat__cell"
                          title={`${cell.dow} ${pad(cell.hour)}:00 — ${cell.offered} · SL ${pct(cell.service_level)}`}
                          style={{ opacity: 0.2 + intensity * 0.8 }}
                        />
                      );
                    })}
                  </div>
                </>
              ) : null}

              {sec(report, 'by_queue') && report ? (
                <>
                  <h2 className="qr-section">{t('table.queues')}</h2>
                  {report.by_queue.length === 0 ? (
                    <EmptyState title={t('empty')}>{t('empty.body')}</EmptyState>
                  ) : (
                    <Table
                      columns={[
                        { key: 'queue', header: <ColHelp label={t('col.queue')} help={t('help.col.queue')} /> },
                        { key: 'offered', header: <ColHelp label={t('kpi.offered')} help={t('help.kpi.offered')} /> },
                        { key: 'answered', header: <ColHelp label={t('kpi.answered')} help={t('help.kpi.answered')} /> },
                        { key: 'abandoned', header: <ColHelp label={t('kpi.abandoned')} help={t('help.kpi.abandoned')} /> },
                        { key: 'sl', header: <ColHelp label={t('kpi.sl')} help={t('help.kpi.sl')} /> },
                        { key: 'asa', header: <ColHelp label={t('kpi.asa')} help={t('help.kpi.asa')} /> },
                        { key: 'aht', header: <ColHelp label={t('kpi.aht')} help={t('help.kpi.aht')} /> },
                        { key: 'max', header: <ColHelp label={t('kpi.max_wait')} help={t('help.kpi.max_wait')} /> },
                      ]}
                      rows={report.by_queue.map((row) => ({
                        key: row.queue,
                        queue: row.queue,
                        offered: String(row.offered),
                        answered: String(row.answered),
                        abandoned: String(row.abandoned),
                        sl: pct(row.service_level),
                        asa: fmtDur(row.asa_seconds),
                        aht: fmtDur(row.aht_seconds),
                        max: fmtDur(row.max_wait),
                      }))}
                    />
                  )}
                </>
              ) : null}

              {sec(report, 'by_agent') && report ? (
                <>
                  <h2 className="qr-section">{t('table.agents')}</h2>
                  {report.by_agent.length === 0 ? (
                    <EmptyState title={t('empty.agents')}>{t('empty.agents.body')}</EmptyState>
                  ) : (
                    <Table
                      columns={[
                        { key: 'agent', header: <ColHelp label={t('col.agent')} help={t('help.col.agent')} /> },
                        { key: 'answered', header: <ColHelp label={t('kpi.answered')} help={t('help.kpi.answered')} /> },
                        { key: 'missed', header: <ColHelp label={t('kpi.missed')} help={t('help.kpi.missed')} /> },
                        { key: 'aht', header: <ColHelp label={t('kpi.aht')} help={t('help.kpi.aht')} /> },
                        { key: 'talk', header: <ColHelp label={t('kpi.talk')} help={t('help.kpi.talk')} /> },
                        { key: 'pauses', header: <ColHelp label={t('kpi.pauses')} help={t('help.kpi.pauses')} /> },
                        { key: 'pause_time', header: <ColHelp label={t('kpi.pause_time')} help={t('help.kpi.pause_time')} /> },
                        { key: 'unpause', header: <ColHelp label={t('kpi.unpause')} help={t('help.kpi.unpause')} /> },
                      ]}
                      rows={report.by_agent.map((row) => ({
                        key: row.agent,
                        agent: row.agent,
                        answered: String(row.answered),
                        missed: String(row.missed),
                        aht: fmtDur(row.aht_seconds),
                        talk: fmtDur(row.talk_seconds),
                        pauses: String(row.pauses),
                        pause_time: fmtDur(row.pause_seconds),
                        unpause: String(row.unpauses),
                      }))}
                    />
                  )}
                </>
              ) : null}

              {sec(report, 'agent_by_queue') && report?.agent_by_queue && report.agent_by_queue.length > 0 ? (
                <>
                  <h2 className="qr-section">{t('table.agent_by_queue')}</h2>
                  <Table
                    columns={[
                      { key: 'agent', header: t('col.agent') },
                      { key: 'queue', header: t('col.queue') },
                      { key: 'answered', header: t('kpi.answered') },
                      { key: 'talk', header: t('kpi.talk') },
                    ]}
                    rows={report.agent_by_queue.map((row) => ({
                      key: `${row.agent}-${row.queue}`,
                      agent: row.agent,
                      queue: row.queue,
                      answered: String(row.answered),
                      talk: fmtDur(row.talk_seconds),
                    }))}
                  />
                </>
              ) : null}

              {sec(report, 'pause') && report ? (
                <>
                  <h2 className="qr-section">{t('pause.title')}</h2>
                  {report.pause.by_reason.length === 0 ? (
                    <EmptyState title={t('pause.empty')}>{t('pause.empty.body')}</EmptyState>
                  ) : (
                    <Table
                      columns={[
                        { key: 'reason', header: <ColHelp label={t('col.reason')} help={t('help.col.reason')} /> },
                        { key: 'pauses', header: <ColHelp label={t('col.pauses')} help={t('help.col.pauses')} /> },
                        { key: 'duration', header: <ColHelp label={t('col.duration')} help={t('help.col.duration')} /> },
                      ]}
                      rows={report.pause.by_reason.map((row) => ({
                        key: row.code,
                        reason: row.label || row.code,
                        pauses: String(row.pauses),
                        duration: fmtDur(row.seconds),
                      }))}
                    />
                  )}
                </>
              ) : null}

              {sec(report, 'pause_by_agent') && report ? (
                <>
                  <h2 className="qr-section">{t('table.pause_by_agent')}</h2>
                  <p className="qr-section-lede">{t('table.pause_by_agent.lede')}</p>
                  {(report.pause_by_agent?.rows ?? []).length === 0 ? (
                    <EmptyState title={t('pause.empty')}>{t('pause.empty.body')}</EmptyState>
                  ) : (
                    <Table
                      columns={[
                        { key: 'agent', header: <ColHelp label={t('col.agent')} help={t('help.col.agent')} /> },
                        { key: 'reason', header: <ColHelp label={t('col.reason')} help={t('help.col.reason')} /> },
                        { key: 'pauses', header: <ColHelp label={t('col.pauses')} help={t('help.col.pauses')} /> },
                        { key: 'duration', header: <ColHelp label={t('col.duration')} help={t('help.col.duration')} /> },
                      ]}
                      rows={(report.pause_by_agent?.rows ?? []).map((row) => ({
                        key: `${row.extension_id}-${row.code}`,
                        agent: row.agent,
                        reason: row.label || row.code,
                        pauses: String(row.pauses),
                        duration: fmtDur(row.seconds),
                      }))}
                    />
                  )}
                </>
              ) : null}

              {sec(report, 'missed_rings') && report?.missed_rings ? (
                <>
                  <h2 className="qr-section">{t('table.missed')}</h2>
                  {report.missed_rings.length === 0 ? (
                    <EmptyState title={t('empty.missed')}>{t('empty.missed.body')}</EmptyState>
                  ) : (
                    <Table
                      columns={[
                        { key: 'agent', header: t('col.agent') },
                        { key: 'queue', header: t('col.queue') },
                        { key: 'when', header: t('col.when') },
                        { key: 'missed', header: t('kpi.missed') },
                      ]}
                      rows={report.missed_rings.map((row, i) => ({
                        key: `${row.agent}-${row.occurred_at ?? i}`,
                        agent: row.agent,
                        queue: row.queue_name || '—',
                        when: row.occurred_at || '—',
                        missed: '1',
                      }))}
                    />
                  )}
                </>
              ) : null}

              {sec(report, 'breaches') && report?.breaches ? (
                <>
                  <h2 className="qr-section">{t('table.breaches')}</h2>
                  {report.breaches.length === 0 ? (
                    <EmptyState title={t('empty.breaches')}>{t('empty.breaches.body')}</EmptyState>
                  ) : (
                    <Table
                      columns={[
                        { key: 'when', header: t('col.when') },
                        { key: 'queue', header: t('col.queue') },
                        { key: 'caller', header: t('col.caller') },
                        { key: 'agent', header: t('col.agent') },
                        { key: 'wait', header: t('col.wait') },
                      ]}
                      rows={report.breaches.map((row) => ({
                        key: row.id,
                        when: row.offered_at,
                        queue: row.queue_name,
                        caller: row.caller || '—',
                        agent: row.agent || agentFromInterface(row.agent_interface) || '—',
                        wait: fmtDur(row.wait_seconds),
                      }))}
                    />
                  )}
                </>
              ) : null}

              {sec(report, 'outliers') && report?.outliers ? (
                <>
                  <h2 className="qr-section">{t('table.outliers')}</h2>
                  {report.outliers.length === 0 ? (
                    <EmptyState title={t('empty.outliers')}>{t('empty.outliers.body')}</EmptyState>
                  ) : (
                    <Table
                      columns={[
                        { key: 'when', header: t('col.when') },
                        { key: 'queue', header: t('col.queue') },
                        { key: 'agent', header: t('col.agent') },
                        { key: 'talk', header: t('col.talk') },
                        { key: 'wait', header: t('col.wait') },
                      ]}
                      rows={report.outliers.map((row) => ({
                        key: row.id,
                        when: row.offered_at,
                        queue: row.queue_name,
                        agent: row.agent || agentFromInterface(row.agent_interface) || '—',
                        talk: fmtDur(row.talk_seconds),
                        wait: fmtDur(row.wait_seconds),
                      }))}
                    />
                  )}
                </>
              ) : null}

              {sec(report, 'calls') && report ? (
                <>
                  <h2 className="qr-section">{t('table.calls')}</h2>
                  {report.calls.length === 0 ? (
                    <EmptyState title={t('empty')}>{t('empty.body')}</EmptyState>
                  ) : (
                    <Table
                      columns={[
                        { key: 'when', header: <ColHelp label={t('col.when')} help={t('help.col.when')} /> },
                        { key: 'queue', header: <ColHelp label={t('col.queue')} help={t('help.col.queue')} /> },
                        { key: 'caller', header: <ColHelp label={t('col.caller')} help={t('help.col.caller')} /> },
                        { key: 'agent', header: <ColHelp label={t('col.agent')} help={t('help.col.agent')} /> },
                        {
                          key: 'disposition',
                          header: <ColHelp label={t('col.disposition')} help={t('help.col.disposition')} />,
                        },
                        { key: 'wait', header: <ColHelp label={t('col.wait')} help={t('help.col.wait')} /> },
                        { key: 'talk', header: <ColHelp label={t('col.talk')} help={t('help.col.talk')} /> },
                      ]}
                      rows={report.calls.map((row) => ({
                        key: row.id,
                        when: row.offered_at,
                        queue: row.queue_name,
                        caller: row.caller || '—',
                        agent: row.agent || agentFromInterface(row.agent_interface) || '—',
                        disposition: t(`result.${resultKey(row.disposition)}`),
                        wait: fmtDur(row.wait_seconds),
                        talk: fmtDur(row.talk_seconds),
                      }))}
                    />
                  )}
                </>
              ) : null}
            </div>
          </div>
        </>
      ) : null}
    </Page>
  );
}
