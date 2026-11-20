import { useCallback, useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, ColHelp, Page, Pagination, Table, usePageLoading } from '@captaincore/ui';
import './ivr.css';

export const routePath = '/ivr-analytics';

type Summary = {
  sessions: number;
  calls: number;
  steps: number;
  digit_presses: number;
  timeouts: number;
  invalids: number;
  goal_sessions: number;
  goal_rate: number;
  exit_sessions?: number;
  abandoned_sessions?: number;
  timeout_rate?: number;
  invalid_rate?: number;
  avg_steps?: number;
};

type DigitRow = {
  node_id: string;
  node_label: string;
  node_kind: string;
  input: string;
  presses: number;
};

type FunnelRow = {
  node_id: string;
  node_label: string;
  node_kind: string;
  visits: number;
  sessions: number;
};

type PathRow = { signature: string; sessions: number; goals: number };
type TimingRow = {
  node_id: string;
  node_label: string;
  node_kind: string;
  visits: number;
  sessions: number;
  avg_ms: number;
  min_ms: number;
  max_ms: number;
};
type ExitRow = { outcome: string; input: string; label: string; sessions: number };

type SessionRow = {
  session_id: string;
  linkedid: string;
  flow_id: string;
  started_at: string;
  last_at: string;
  steps: number;
  goal_reached: boolean;
  last_label: string;
  last_outcome?: string;
  last_input?: string;
};

type PathStep = {
  seq: number;
  node_id: string;
  node_kind: string;
  node_label: string;
  input: string;
  outcome: string;
  goal_reached: boolean;
  entered_at: string;
  flow_id: string;
  linkedid: string;
  session_id: string;
};

type FlowOption = { id: string; name: string };
type ReportTemplate = { id: string; title: string; blurb: string; range: string };

type Filters = {
  from: string;
  to: string;
  flow_id: string;
  linkedid: string;
};

type PresetKey = 'today' | 'yesterday' | '7d' | '30d' | 'month';
type TemplateId =
  | 'overview'
  | 'menu'
  | 'funnel'
  | 'timeouts'
  | 'paths'
  | 'timing'
  | 'exits'
  | 'sessions';

const PRESETS: Array<{ key: PresetKey; label: string }> = [
  { key: 'today', label: 'Today' },
  { key: 'yesterday', label: 'Yesterday' },
  { key: '7d', label: '7 days' },
  { key: '30d', label: '30 days' },
  { key: 'month', label: 'This month' },
];

const FALLBACK_TEMPLATES: ReportTemplate[] = [
  { id: 'overview', title: 'IVR performance', blurb: 'Sessions, goal rate, timeouts, and invalids at a glance.', range: '7d' },
  { id: 'menu', title: 'Menu analysis', blurb: 'What callers pressed at each prompt, including timeout and invalid.', range: '7d' },
  { id: 'funnel', title: 'Drop-off funnel', blurb: 'How many sessions reached each node, in walk order.', range: '7d' },
  { id: 'timeouts', title: 'Timeouts & invalids', blurb: 'Prompt health — callers who waited too long or pressed a dead key.', range: '7d' },
  { id: 'paths', title: 'Path traversal', blurb: 'Most common routes through the tree, start to exit.', range: '7d' },
  { id: 'timing', title: 'Node timing', blurb: 'Time spent on each step (min / avg / max).', range: '7d' },
  { id: 'exits', title: 'Exits & goals', blurb: 'Where callers left the IVR — destination, hangup, or still in tree.', range: '7d' },
  { id: 'sessions', title: 'Caller sessions', blurb: 'Per-call path from first node to last, joined to CDR by linkedid.', range: '7d' },
];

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
  const monthStart = new Date(now.getFullYear(), now.getMonth(), 1);
  return { from: toLocalInput(startOfDay(monthStart)), to: toLocalInput(endOfDay(now)) };
}

function toApiTs(local: string): string {
  if (!local) return '';
  const d = new Date(local);
  if (Number.isNaN(d.getTime())) return '';
  return d.toISOString().slice(0, 19).replace('T', ' ');
}

function filterQs(f: Filters): string {
  const p = new URLSearchParams();
  const from = toApiTs(f.from);
  const to = toApiTs(f.to);
  if (from) p.set('from', from);
  if (to) p.set('to', to);
  if (f.flow_id) p.set('flow_id', f.flow_id);
  if (f.linkedid) p.set('linkedid', f.linkedid);
  return p.toString();
}

function paramFromUrl(name: string): string {
  try {
    return new URLSearchParams(window.location.search).get(name)?.trim() ?? '';
  } catch {
    return '';
  }
}

function fmtWhen(iso: string): string {
  if (!iso) return '—';
  return iso.replace('T', ' ').slice(0, 19);
}

function inputLabel(input: string): string {
  if (input === 't' || input === 'timeout') return 'timeout';
  if (input === 'i' || input === 'invalid') return 'invalid';
  return input;
}

function fmtMs(ms: number): string {
  if (!ms || ms < 0) return '—';
  if (ms < 1000) return `${ms} ms`;
  const s = ms / 1000;
  if (s < 60) return `${s.toFixed(1)} s`;
  return `${Math.floor(s / 60)}m ${Math.round(s % 60)}s`;
}

function isTemplate(id: string): id is TemplateId {
  return FALLBACK_TEMPLATES.some((t) => t.id === id);
}

const emptySummary: Summary = {
  sessions: 0,
  calls: 0,
  steps: 0,
  digit_presses: 0,
  timeouts: 0,
  invalids: 0,
  goal_sessions: 0,
  goal_rate: 0,
};

export function IvrReportsPage() {
  const t = useT('ivr');
  const initialLinked = paramFromUrl('linkedid');
  const initialTemplate = isTemplate(paramFromUrl('template')) ? paramFromUrl('template') : 'overview';
  const range7 = presetRange('7d');
  const [draft, setDraft] = useState<Filters>({
    from: range7.from,
    to: range7.to,
    flow_id: '',
    linkedid: initialLinked,
  });
  const [applied, setApplied] = useState<Filters>(draft);
  const [preset, setPreset] = useState<PresetKey | ''>(initialLinked ? '' : '7d');
  const [template, setTemplate] = useState<TemplateId>(initialTemplate as TemplateId);
  const [templates, setTemplates] = useState<ReportTemplate[]>(FALLBACK_TEMPLATES);
  const [summary, setSummary] = useState<Summary>(emptySummary);
  const [digits, setDigits] = useState<DigitRow[]>([]);
  const [funnel, setFunnel] = useState<FunnelRow[]>([]);
  const [paths, setPaths] = useState<PathRow[]>([]);
  const [timing, setTiming] = useState<TimingRow[]>([]);
  const [exits, setExits] = useState<ExitRow[]>([]);
  const [sessions, setSessions] = useState<SessionRow[]>([]);
  const [total, setTotal] = useState<number | null>(null);
  const [hasMore, setHasMore] = useState(false);
  const [page, setPage] = useState(1);
  const [perPage] = useState(25);
  const [flows, setFlows] = useState<FlowOption[]>([]);
  const [pathSteps, setPathSteps] = useState<PathStep[]>([]);
  const [selectedLinked, setSelectedLinked] = useState(initialLinked);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [pageLoading, finishLoading] = usePageLoading();

  const loadFlows = useCallback(async () => {
    const res = await api('GET', '/api/v1/ivr/flows');
    if (res.ok && Array.isArray(res.data.flows)) {
      setFlows(
        (res.data.flows as Array<{ id: string; name: string }>).map((f) => ({
          id: f.id,
          name: f.name,
        })),
      );
    }
    const tpl = await api('GET', '/api/v1/ivr/reports/templates');
    if (tpl.ok && Array.isArray(tpl.data.templates) && tpl.data.templates.length > 0) {
      setTemplates(tpl.data.templates as ReportTemplate[]);
    }
  }, []);

  const loadMeta = useCallback(async (filters: Filters) => {
    setLoading(true);
    setError(null);
    try {
      const q = filterQs(filters);
      const [sumRes, digRes, funRes, pathRes, timeRes, exitRes] = await Promise.all([
        api('GET', `/api/v1/ivr/reports/summary?${q}`),
        api('GET', `/api/v1/ivr/reports/digits?${q}`),
        api('GET', `/api/v1/ivr/reports/funnel?${q}`),
        api('GET', `/api/v1/ivr/reports/paths?${q}`),
        api('GET', `/api/v1/ivr/reports/timing?${q}`),
        api('GET', `/api/v1/ivr/reports/exits?${q}`),
      ]);
      if (!sumRes.ok) {
        setError('Select a tenant with ivr.reports to view IVR analytics');
        return;
      }
      if (sumRes.data.summary) {
        setSummary(sumRes.data.summary as Summary);
      }
      setDigits(Array.isArray(digRes.data?.digits) ? (digRes.data.digits as DigitRow[]) : []);
      setFunnel(Array.isArray(funRes.data?.funnel) ? (funRes.data.funnel as FunnelRow[]) : []);
      setPaths(Array.isArray(pathRes.data?.paths) ? (pathRes.data.paths as PathRow[]) : []);
      setTiming(Array.isArray(timeRes.data?.timing) ? (timeRes.data.timing as TimingRow[]) : []);
      setExits(Array.isArray(exitRes.data?.exits) ? (exitRes.data.exits as ExitRow[]) : []);
    } finally {
      setLoading(false);
      finishLoading();
    }
  }, [finishLoading]);

  const loadSessions = useCallback(async (filters: Filters, pageNum: number) => {
    const q = filterQs(filters) + `&page=${pageNum}&per_page=${perPage}`;
    const res = await api('GET', `/api/v1/ivr/reports/sessions?${q}`);
    if (!res.ok) {
      setSessions([]);
      setTotal(null);
      setHasMore(false);
      return;
    }
    setSessions(Array.isArray(res.data.items) ? (res.data.items as SessionRow[]) : []);
    setTotal(typeof res.data.total === 'number' ? res.data.total : null);
    setHasMore(res.data.has_more === true);
  }, [perPage]);

  const loadPath = useCallback(async (linkedid: string) => {
    if (!linkedid) {
      setPathSteps([]);
      return;
    }
    const res = await api('GET', `/api/v1/ivr/reports/path?linkedid=${encodeURIComponent(linkedid)}`);
    if (res.ok && Array.isArray(res.data.steps)) {
      setPathSteps(res.data.steps as PathStep[]);
    } else {
      setPathSteps([]);
    }
  }, []);

  useEffect(() => {
    void loadFlows();
  }, [loadFlows]);

  useEffect(() => {
    void loadMeta(applied);
  }, [applied, loadMeta]);

  useEffect(() => {
    void loadSessions(applied, page);
  }, [applied, page, loadSessions]);

  useEffect(() => {
    void loadPath(selectedLinked);
  }, [selectedLinked, loadPath]);

  function writeUrl(nextTemplate: string, linkedid: string) {
    const p = new URLSearchParams();
    if (nextTemplate && nextTemplate !== 'overview') p.set('template', nextTemplate);
    if (linkedid) p.set('linkedid', linkedid);
    const qs = p.toString();
    window.history.replaceState(null, '', qs ? `/ivr-analytics?${qs}` : '/ivr-analytics');
  }

  function applyFilters(next?: Partial<Filters>, nextPreset: PresetKey | '' = '') {
    const merged = { ...draft, ...next };
    setDraft(merged);
    setApplied(merged);
    setPreset(nextPreset);
    setPage(1);
    if (merged.linkedid) {
      setSelectedLinked(merged.linkedid);
    }
    writeUrl(template, merged.linkedid);
  }

  function applyPreset(key: PresetKey) {
    applyFilters(presetRange(key), key);
  }

  function openTemplate(id: TemplateId) {
    setTemplate(id);
    writeUrl(id, selectedLinked);
    if (id === 'sessions' || id === 'overview') {
      setPage(1);
    }
  }

  function openSession(row: SessionRow) {
    setSelectedLinked(row.linkedid);
    setDraft((d) => ({ ...d, linkedid: row.linkedid }));
    if (template !== 'sessions' && template !== 'overview') {
      setTemplate('sessions');
      writeUrl('sessions', row.linkedid);
    } else {
      writeUrl(template, row.linkedid);
    }
  }

  const listTotal = total ?? summary.sessions;
  const pageCount = Math.max(1, Math.ceil((listTotal || 0) / perPage));
  const maxDigit = Math.max(1, ...digits.map((d) => d.presses));
  const maxFunnel = Math.max(1, ...funnel.map((f) => f.sessions));
  const maxPath = Math.max(1, ...paths.map((p) => p.sessions));
  const maxExit = Math.max(1, ...exits.map((e) => e.sessions));
  const flowName = (id: string) => flows.find((f) => f.id === id)?.name ?? id.slice(0, 8);
  const timeoutDigits = digits.filter((d) => d.input === 't' || d.input === 'i' || d.input === 'timeout' || d.input === 'invalid');
  function show(id: TemplateId): boolean {
    if (template === id) return true;
    if (template !== 'overview') return false;
    return id === 'overview' || id === 'menu' || id === 'funnel';
  }
  const activeTpl = templates.find((x) => x.id === template) ?? templates[0];
  const pct = (n: number | undefined) => Math.round((n ?? 0) * 100);

  return (
    <Page
      title={t('nav.ivr-reports')}
      lede="Click a report template, pick a date range, and walk from IVR start to exit. Path events are stored per call and join CDR by linkedid."
      loading={pageLoading}
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}

      <section className={`ivr-reports${loading ? ' is-loading' : ''}`}>
        <div className="ivr-templates" role="list">
          {templates.map((tpl) => (
            <button
              key={tpl.id}
              type="button"
              role="listitem"
              className={`ivr-template${template === tpl.id ? ' is-active' : ''}`}
              onClick={() => openTemplate(tpl.id as TemplateId)}
            >
              <strong>{tpl.title}</strong>
              <span>{tpl.blurb}</span>
            </button>
          ))}
        </div>

        <div className="ivr-reports__toolbar">
          <div className="ivr-reports__presets" role="group" aria-label={t('aria-label.date_range')}>
            {PRESETS.map((p) => (
              <button
                key={p.key}
                type="button"
                className={`ivr-chip${preset === p.key ? ' is-active' : ''}`}
                onClick={() => applyPreset(p.key)}
              >
                {p.label}
              </button>
            ))}
          </div>
          <div className="ivr-reports__fields">
            <label>
              <span>From</span>
              <input
                type="datetime-local"
                value={draft.from}
                onChange={(e) => setDraft({ ...draft, from: e.target.value })}
              />
            </label>
            <label>
              <span>To</span>
              <input
                type="datetime-local"
                value={draft.to}
                onChange={(e) => setDraft({ ...draft, to: e.target.value })}
              />
            </label>
            <label>
              <span>Flow</span>
              <select
                value={draft.flow_id}
                onChange={(e) => setDraft({ ...draft, flow_id: e.target.value })}
              >
                <option value="">All flows</option>
                {flows.map((f) => (
                  <option key={f.id} value={f.id}>
                    {f.name}
                  </option>
                ))}
              </select>
            </label>
            <label>
              <span>Linkedid</span>
              <input
                type="text"
                value={draft.linkedid}
                placeholder={t('placeholder.cdr_linkedid')}
                onChange={(e) => setDraft({ ...draft, linkedid: e.target.value.trim() })}
              />
            </label>
            <div className="ivr-reports__actions">
              <Button type="button" onClick={() => applyFilters({}, '')}>
                Apply
              </Button>
              <Button
                type="button"
                variant="ghost"
                onClick={() => {
                  const r = presetRange('7d');
                  applyFilters({ ...r, flow_id: '', linkedid: '' }, '7d');
                  setSelectedLinked('');
                  setTemplate('overview');
                  writeUrl('overview', '');
                }}
              >
                Reset
              </Button>
            </div>
          </div>
        </div>

        <p className="ivr-reports__lede">
          <strong>{activeTpl?.title}</strong>
          {activeTpl?.blurb ? ` — ${activeTpl.blurb}` : null}
        </p>

        {show('overview') ? (
          <div className="ivr-reports__kpis">
            <div className="ivr-kpi">
              <span className="ivr-kpi__label">
                <ColHelp label="Sessions" help={t('help.report.sessions')} />
              </span>
              <span className="ivr-kpi__value">{summary.sessions}</span>
            </div>
            <div className="ivr-kpi">
              <span className="ivr-kpi__label">
                <ColHelp label="Calls" help={t('help.report.calls')} />
              </span>
              <span className="ivr-kpi__value">{summary.calls}</span>
            </div>
            <div className="ivr-kpi">
              <span className="ivr-kpi__label">
                <ColHelp label="Digit presses" help={t('help.report.digit_presses')} />
              </span>
              <span className="ivr-kpi__value">{summary.digit_presses}</span>
            </div>
            <div className="ivr-kpi is-warn">
              <span className="ivr-kpi__label">
                <ColHelp label="Timeouts" help={t('help.report.timeouts')} />
              </span>
              <span className="ivr-kpi__value">{summary.timeouts}</span>
            </div>
            <div className="ivr-kpi is-warn">
              <span className="ivr-kpi__label">
                <ColHelp label="Invalids" help={t('help.report.invalids')} />
              </span>
              <span className="ivr-kpi__value">{summary.invalids}</span>
            </div>
            <div className="ivr-kpi is-good">
              <span className="ivr-kpi__label">
                <ColHelp label="Goal rate" help={t('help.report.goal_rate')} />
              </span>
              <span className="ivr-kpi__value">{pct(summary.goal_rate)}%</span>
            </div>
          </div>
        ) : null}

        {show('menu') ? (
          <div className="ivr-panel">
            <header>
              <strong>Menu analysis</strong>
              <span>Presses per prompt in this range</span>
            </header>
            {digits.length === 0 ? (
              <p className="ivr-empty">No digit events yet. Place a call into a published IVR menu.</p>
            ) : (
              <ul className="ivr-bars">
                {digits.slice(0, template === 'menu' ? 40 : 12).map((d) => (
                  <li key={`${d.node_id}-${d.input}`}>
                    <div className="ivr-bars__meta">
                      <span>
                        {d.node_label || d.node_id} · <code>{inputLabel(d.input)}</code>
                      </span>
                      <span>{d.presses}</span>
                    </div>
                    <div className="ivr-bars__track">
                      <i style={{ width: `${(d.presses / maxDigit) * 100}%` }} />
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </div>
        ) : null}

        {show('funnel') ? (
          <div className="ivr-panel">
            <header>
              <strong>Drop-off funnel</strong>
              <span>Sessions reaching each node</span>
            </header>
            {funnel.length === 0 ? (
              <p className="ivr-empty">No funnel data yet.</p>
            ) : (
              <ul className="ivr-bars">
                {funnel.map((f) => (
                  <li key={f.node_id}>
                    <div className="ivr-bars__meta">
                      <span>
                        {f.node_label || f.node_id}{' '}
                        <Badge tone="muted">{f.node_kind}</Badge>
                      </span>
                      <span>{f.sessions}</span>
                    </div>
                    <div className="ivr-bars__track">
                      <i style={{ width: `${(f.sessions / maxFunnel) * 100}%` }} />
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </div>
        ) : null}

        {show('timeouts') ? (
          <div className="ivr-panel">
            <header>
              <strong>Timeouts & invalids</strong>
              <span>
                {pct(summary.timeout_rate)}% timeout · {pct(summary.invalid_rate)}% invalid of {summary.sessions} sessions
              </span>
            </header>
            {timeoutDigits.length === 0 ? (
              <p className="ivr-empty">No timeout or invalid presses in this range.</p>
            ) : (
              <ul className="ivr-bars">
                {timeoutDigits.map((d) => (
                  <li key={`to-${d.node_id}-${d.input}`}>
                    <div className="ivr-bars__meta">
                      <span>
                        {d.node_label || d.node_id} · <code>{inputLabel(d.input)}</code>
                      </span>
                      <span>{d.presses}</span>
                    </div>
                    <div className="ivr-bars__track">
                      <i className="is-warn" style={{ width: `${(d.presses / maxDigit) * 100}%` }} />
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </div>
        ) : null}

        {show('paths') ? (
          <div className="ivr-panel">
            <header>
              <strong>Path traversal</strong>
              <span>Most common walks through the tree</span>
            </header>
            {paths.length === 0 ? (
              <p className="ivr-empty">No complete paths yet.</p>
            ) : (
              <ul className="ivr-bars ivr-bars--paths">
                {paths.map((p) => (
                  <li key={p.signature}>
                    <div className="ivr-bars__meta">
                      <span className="ivr-path-sig">{p.signature}</span>
                      <span>
                        {p.sessions}
                        {p.goals > 0 ? ` · ${p.goals} goal` : ''}
                      </span>
                    </div>
                    <div className="ivr-bars__track">
                      <i style={{ width: `${(p.sessions / maxPath) * 100}%` }} />
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </div>
        ) : null}

        {show('timing') ? (
          <div className="ivr-panel">
            <header>
              <strong>Node timing</strong>
              <span>Time on each step before the next event</span>
            </header>
            {timing.length === 0 ? (
              <p className="ivr-empty">Timing appears after two or more path events on a call.</p>
            ) : (
              <div className="ivr-table-wrap">
                <Table>
                  <thead>
                    <tr>
                      <th><ColHelp label="Node" help={t('help.report.node')} /></th>
                      <th><ColHelp label="Kind" help={t('help.report.kind')} /></th>
                      <th><ColHelp label="Visits" help={t('help.report.visits')} /></th>
                      <th><ColHelp label="Min" help={t('help.report.min')} /></th>
                      <th><ColHelp label="Avg" help={t('help.report.avg')} /></th>
                      <th><ColHelp label="Max" help={t('help.report.max')} /></th>
                    </tr>
                  </thead>
                  <tbody>
                    {timing.map((row) => (
                      <tr key={row.node_id}>
                        <td>{row.node_label || row.node_id}</td>
                        <td>
                          <Badge tone="muted">{row.node_kind}</Badge>
                        </td>
                        <td className="is-end">{row.visits}</td>
                        <td className="ivr-mono">{fmtMs(row.min_ms)}</td>
                        <td className="ivr-mono">{fmtMs(row.avg_ms)}</td>
                        <td className="ivr-mono">{fmtMs(row.max_ms)}</td>
                      </tr>
                    ))}
                  </tbody>
                </Table>
              </div>
            )}
          </div>
        ) : null}

        {show('exits') ? (
          <div className="ivr-panel">
            <header>
              <strong>Exits & goals</strong>
              <span>
                {summary.goal_sessions} goal · {summary.exit_sessions ?? 0} exit · {summary.abandoned_sessions ?? 0} timeout
              </span>
            </header>
            {exits.length === 0 ? (
              <p className="ivr-empty">No session exits in this range.</p>
            ) : (
              <ul className="ivr-bars">
                {exits.map((e) => (
                  <li key={`${e.outcome}-${e.input}-${e.label}`}>
                    <div className="ivr-bars__meta">
                      <span>
                        {e.label || 'IVR'} · {e.outcome || 'step'}
                        {e.input ? ` · ${inputLabel(e.input)}` : ''}
                      </span>
                      <span>{e.sessions}</span>
                    </div>
                    <div className="ivr-bars__track">
                      <i style={{ width: `${(e.sessions / maxExit) * 100}%` }} />
                    </div>
                  </li>
                ))}
              </ul>
            )}
          </div>
        ) : null}

        {show('sessions') ? (
          <div className="ivr-reports__split">
            <div className="ivr-panel ivr-panel--grow">
              <header>
                <strong>Sessions</strong>
                <span>
                  Showing {sessions.length === 0 ? 0 : (page - 1) * perPage + 1}–
                  {Math.min(page * perPage, total)} of {total}
                </span>
              </header>
              <div className="ivr-table-wrap">
                <Table>
                  <thead>
                    <tr>
                      <th><ColHelp label="Started" help={t('help.report.started')} /></th>
                      <th><ColHelp label="Flow" help={t('help.report.flow')} /></th>
                      <th><ColHelp label="Last step" help={t('help.report.last_step')} /></th>
                      <th><ColHelp label="Steps" help={t('help.report.steps')} /></th>
                      <th><ColHelp label="Goal" help={t('help.report.goal')} /></th>
                    </tr>
                  </thead>
                  <tbody>
                    {sessions.map((row) => (
                      <tr
                        key={row.session_id}
                        className={selectedLinked === row.linkedid ? 'is-selected' : undefined}
                        onClick={() => openSession(row)}
                      >
                        <td className="ivr-mono">{fmtWhen(row.started_at)}</td>
                        <td>{flowName(row.flow_id)}</td>
                        <td>
                          {row.last_label || '—'}
                          {row.last_input ? ` · ${inputLabel(row.last_input)}` : ''}
                        </td>
                        <td className="is-end">{row.steps}</td>
                        <td>
                          <Badge tone={row.goal_reached ? 'ok' : 'muted'}>
                            {row.goal_reached ? 'Yes' : 'No'}
                          </Badge>
                        </td>
                      </tr>
                    ))}
                    {sessions.length === 0 ? (
                      <tr>
                        <td colSpan={5} className="ivr-empty-row">
                          No IVR sessions in this range.
                        </td>
                      </tr>
                    ) : null}
                  </tbody>
                </Table>
              </div>
              <div className="ivr-pager">
                <Pagination
                  page={page}
                  pageCount={listTotal ? pageCount : undefined}
                  hasMore={hasMore}
                  onPage={setPage}
                  total={listTotal || null}
                  perPage={perPage}
                />
              </div>
            </div>

            <div className="ivr-panel">
              <header>
                <strong>Caller path</strong>
                <span>{selectedLinked || 'Select a session'}</span>
              </header>
              {selectedLinked ? (
                <div className="ivr-path-actions">
                  <a className="ivr-link" href={`/cdr?q=${encodeURIComponent(selectedLinked)}`}>
                    Open in Call analytics
                  </a>
                </div>
              ) : null}
              {!selectedLinked ? <p className="ivr-empty">Pick a session to see the node sequence.</p> : null}
              {selectedLinked && pathSteps.length === 0 ? (
                <p className="ivr-empty">No path steps for this linkedid.</p>
              ) : null}
              {pathSteps.length > 0 ? (
                <ol className="ivr-path">
                  {pathSteps.map((step, idx) => (
                    <li key={`${step.session_id}-${step.seq}-${idx}`}>
                      <time>{fmtWhen(step.entered_at).slice(11, 19)}</time>
                      <div>
                        <strong>
                          {step.node_label || step.node_id}
                          {step.goal_reached ? ' · goal' : ''}
                        </strong>
                        <span>
                          {step.node_kind}
                          {step.input ? ` · ${inputLabel(step.input)}` : ''}
                          {step.outcome ? ` · ${step.outcome}` : ''}
                        </span>
                      </div>
                    </li>
                  ))}
                </ol>
              ) : null}
            </div>
          </div>
        ) : null}
      </section>
    </Page>
  );
}
