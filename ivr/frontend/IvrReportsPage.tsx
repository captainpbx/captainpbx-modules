import { useCallback, useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  DataTable,
  Drawer,
  EmptyState,
  FilterBar,
  FilterSelect,
  Metric,
  Page,
  RangeBar,
  Ranking,
  ReportCard,
  ReportFrame,
  SearchBox,
  Tabs,
  usePageLoading,
} from '@captaincore/ui';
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

const PRESETS: PresetKey[] = ['today', 'yesterday', '7d', '30d', 'month'];

const FALLBACK_TEMPLATES: ReportTemplate[] = ['overview', 'menu', 'funnel', 'timeouts', 'paths', 'timing', 'exits', 'sessions'].map((id) => ({
  id,
  title: id,
  blurb: '',
  range: '7d',
}));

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
  const [applied, setApplied] = useState<Filters>({
    from: range7.from,
    to: range7.to,
    flow_id: '',
    linkedid: initialLinked,
  });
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
        setError(t('report.no_access'));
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
  }, [finishLoading, t]);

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
    const merged = { ...applied, ...next };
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
    if (template !== 'sessions' && template !== 'overview') {
      setTemplate('sessions');
      writeUrl('sessions', row.linkedid);
    } else {
      writeUrl(template, row.linkedid);
    }
  }

  const listTotal = total ?? summary.sessions;
  const pageCount = Math.max(1, Math.ceil((listTotal || 0) / perPage));
  // Scripts and dialplan give an answer. Only a menu has keys.
  const answers = (kindOrOutcome?: string | null): boolean => ['agi', 'dialplan', 'step_ok', 'step_failed'].includes(kindOrOutcome ?? '');
  const outcomeText = (outcome: string): string => (outcome === 'step_ok' ? '' : outcome === 'step_failed' ? t('report.step_failed') : outcome);
  const inputText = (input: string, kindOrOutcome?: string | null): string =>
    answers(kindOrOutcome) ? t('report.answer', { answer: input }) : input === 't' || input === 'timeout' ? t('report.no_key') : input === 'i' || input === 'invalid' ? t('report.wrong_key') : t('report.key', { key: input });
  const flowName = (id: string) => flows.find((f) => f.id === id)?.name ?? id.slice(0, 8);
  const timeoutDigits = digits.filter((d) => !answers(d.node_kind)).filter((d) => d.input === 't' || d.input === 'i' || d.input === 'timeout' || d.input === 'invalid');
  function show(id: TemplateId): boolean {
    if (template === id) return true;
    if (template !== 'overview') return false;
    return id === 'overview' || id === 'menu' || id === 'funnel';
  }
  const pct = (n: number | undefined) => Math.round((n ?? 0) * 100);

  const kind = (value: string) => t(`report.kind.${value}`) === `report.kind.${value}` ? value : t(`report.kind.${value}`);
  const pressed = (row: DigitRow) => `${row.node_label || row.node_id}: ${inputText(row.input, row.node_kind)}`;
  const none = t('report.empty');

  return (
    <Page title={t('nav.ivr-reports')} lede={t('report.lede')} loading={pageLoading}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <Tabs
        aria-label={t('report.views')}
        tabs={templates.map((item) => ({ id: item.id, label: isTemplate(item.id) ? t(`report.view.${item.id}`) : item.title }))}
        current={template}
        onChange={(id) => openTemplate(id as TemplateId)}
      />
      <ReportFrame
        busy={loading}
        range={
          <RangeBar
            presets={PRESETS.map((key) => ({ key, label: t(`preset.${key}`) }))}
            value={preset}
            onPick={(key) => applyPreset(key as PresetKey)}
            type="datetime-local"
            from={applied.from}
            to={applied.to}
            onDates={(field, value) => applyFilters({ [field]: value }, '')}
          />
        }
        filters={
          <FilterBar
            search={
              <SearchBox
                label={t('placeholder.cdr_linkedid')}
                value={applied.linkedid}
                onSearch={(value) => {
                  const linkedid = value.trim();
                  applyFilters({ linkedid }, preset);
                  if (linkedid === '') {
                    setSelectedLinked('');
                  }
                }}
              />
            }
          >
            <FilterSelect
              label={t('report.flow')}
              value={applied.flow_id}
              onChange={(flow_id) => applyFilters({ flow_id }, preset)}
              options={[{ value: '', label: t('report.flow_all') }, ...flows.map((flow) => ({ value: flow.id, label: flow.name }))]}
            />
          </FilterBar>
        }
        metrics={
          show('overview') ? (
            <>
              <Metric label={t('report.sessions')} help={t('help.report.sessions')} value={summary.sessions.toLocaleString()} />
              <Metric label={t('report.calls')} help={t('help.report.calls')} value={summary.calls.toLocaleString()} />
              <Metric label={t('report.digit_presses')} help={t('help.report.digit_presses')} value={summary.digit_presses.toLocaleString()} />
              <Metric label={t('report.timeouts')} help={t('help.report.timeouts')} value={summary.timeouts.toLocaleString()} />
              <Metric label={t('report.invalids')} help={t('help.report.invalids')} value={summary.invalids.toLocaleString()} />
              <Metric label={t('report.goal_rate')} help={t('help.report.goal_rate')} value={`${pct(summary.goal_rate)}%`} />
            </>
          ) : undefined
        }
        picture={
          template === 'timing' || template === 'sessions' ? undefined : (
            <>
              {show('menu') ? (
                <ReportCard wide={template !== 'overview'} title={t('report.view.menu')} help={t('report.menu_help')}>
                  <Ranking
                    empty={t('report.empty_menu')}
                    items={digits.slice(0, template === 'menu' ? 40 : 12).map((row) => ({ key: `${row.node_id}-${row.input}`, label: pressed(row), value: row.presses }))}
                  />
                </ReportCard>
              ) : null}
              {show('funnel') ? (
                <ReportCard wide={template !== 'overview'} title={t('report.view.funnel')} help={t('report.funnel_help')}>
                  <Ranking empty={none} items={funnel.map((row) => ({ key: row.node_id, label: row.node_label || kind(row.node_kind), value: row.sessions }))} />
                </ReportCard>
              ) : null}
              {show('timeouts') ? (
                <ReportCard
                  wide
                  title={t('report.view.timeouts')}
                  help={t('report.timeouts_help')}
                  action={<span className="ax-metric__note">{t('report.timeouts_share', { timeout: pct(summary.timeout_rate), invalid: pct(summary.invalid_rate), sessions: summary.sessions })}</span>}
                >
                  <Ranking tone="warn" empty={t('report.empty_timeouts')} items={timeoutDigits.map((row) => ({ key: `${row.node_id}-${row.input}`, label: pressed(row), value: row.presses }))} />
                </ReportCard>
              ) : null}
              {show('paths') ? (
                <ReportCard wide title={t('report.view.paths')} help={t('report.paths_help')}>
                  <Ranking
                    empty={none}
                    items={paths.map((row) => ({
                      key: row.signature,
                      label: row.signature,
                      value: row.sessions,
                      text: row.goals > 0 ? t('report.with_goal', { sessions: row.sessions, goals: row.goals }) : undefined,
                    }))}
                  />
                </ReportCard>
              ) : null}
              {show('exits') ? (
                <ReportCard
                  wide
                  title={t('report.view.exits')}
                  help={t('report.exits_help')}
                  action={<span className="ax-metric__note">{t('report.exits_share', { goal: summary.goal_sessions, exit: summary.exit_sessions ?? 0, abandoned: summary.abandoned_sessions ?? 0 })}</span>}
                >
                  <Ranking
                    empty={none}
                    items={exits.map((row) => ({
                      key: `${row.outcome}-${row.input}-${row.label}`,
                      label: [row.label || t('nav.ivr'), outcomeText(row.outcome), row.input ? inputText(row.input, row.outcome) : ''].filter(Boolean).join(', '),
                      value: row.sessions,
                    }))}
                  />
                </ReportCard>
              ) : null}
            </>
          )
        }
      >
        {show('timing') ? (
          <DataTable
            title={t('report.view.timing')}
            label={t('report.view.timing')}
            loading={loading}
            rows={timing}
            rowKey={(row) => row.node_id}
            empty={<EmptyState title={t('report.empty_timing')} />}
            columns={[
              { key: 'node', label: t('report.step'), help: t('help.report.node'), render: (row) => row.node_label || kind(row.node_kind) },
              { key: 'kind', label: t('report.kind'), help: t('help.report.kind'), render: (row) => kind(row.node_kind) },
              { key: 'visits', label: t('report.visits'), help: t('help.report.visits'), align: 'end', render: (row) => row.visits.toLocaleString() },
              { key: 'min', label: t('report.min'), help: t('help.report.min'), align: 'end', render: (row) => fmtMs(row.min_ms) },
              { key: 'avg', label: t('report.avg'), help: t('help.report.avg'), align: 'end', render: (row) => fmtMs(row.avg_ms) },
              { key: 'max', label: t('report.max'), help: t('help.report.max'), align: 'end', render: (row) => fmtMs(row.max_ms) },
            ]}
          />
        ) : null}
        {show('sessions') ? (
          <DataTable
            title={t('report.view.sessions')}
            label={t('report.view.sessions')}
            loading={loading}
            rows={sessions}
            rowKey={(row) => row.session_id}
            onRow={openSession}
            page={page}
            pageCount={listTotal ? pageCount : undefined}
            hasMore={hasMore}
            onPage={setPage}
            total={listTotal || null}
            perPage={perPage}
            empty={<EmptyState title={t('report.empty_sessions')} />}
            columns={[
              {
                key: 'started',
                label: t('report.started'),
                help: t('help.report.started'),
                render: (row) => (
                  <button type="button" className="ax-linkbtn ax-view-ok" onClick={() => openSession(row)}>
                    {fmtWhen(row.started_at)}
                  </button>
                ),
              },
              { key: 'flow', label: t('report.flow'), help: t('help.report.flow'), render: (row) => flowName(row.flow_id) },
              { key: 'last', label: t('report.last_step'), help: t('help.report.last_step'), render: (row) => [row.last_label || '—', row.last_input ? inputText(row.last_input, row.last_outcome) : ''].filter(Boolean).join(', ') },
              { key: 'steps', label: t('report.steps'), help: t('help.report.steps'), align: 'end', render: (row) => row.steps },
              {
                key: 'goal',
                label: t('report.goal'),
                help: t('help.report.goal'),
                render: (row) => <span className={`ax-status is-${row.goal_reached ? 'ok' : 'off'}`}>{t(row.goal_reached ? 'report.yes' : 'report.no')}</span>,
              },
            ]}
          />
        ) : null}
      </ReportFrame>
      {show('sessions') && selectedLinked ? (
        <Drawer
          title={t('report.path_title')}
          onClose={() => {
            setSelectedLinked('');
            writeUrl(template, '');
          }}
          footer={
            <a className="ax-btn ax-btn-secondary ax-view-ok" href={`/call-analytics?q=${encodeURIComponent(selectedLinked)}`}>
              {t('report.open_call')}
            </a>
          }
        >
          {pathSteps.length === 0 ? (
            <p>{t('report.path_empty')}</p>
          ) : (
            <ol className="ax-timeline">
              {pathSteps.map((step, index) => (
                <li key={`${step.session_id}-${step.seq}-${index}`}>
                  <time>{fmtWhen(step.entered_at).slice(11, 19)}</time>
                  <div>
                    <strong>{step.node_label || kind(step.node_kind)}</strong>
                    <span>{[kind(step.node_kind), step.input ? inputText(step.input, step.node_kind) : '', outcomeText(step.outcome), step.goal_reached ? t('report.goal_reached') : ''].filter(Boolean).join(', ')}</span>
                  </div>
                </li>
              ))}
            </ol>
          )}
        </Drawer>
      ) : null}
    </Page>
  );
}
