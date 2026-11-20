import { useEffect, useRef, useState } from 'react';
import { axFetch } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, ColHelp, EmptyState, Page, Pagination, Panel, Spinner, Table } from '@captaincore/ui';
import './captaincode.css';
import { CodeChip, IncidentDialog, StatusBadge } from './Incidents';
import { call, duration, when, type Code, type IncidentRow, type Options } from './codeTypes';

type Summary = {
  totals: {
    incidents: number; open: number; resolved: number; false_alarms: number; repeat_activations: number;
    avg_duration_seconds: number | null; avg_first_response_seconds: number | null; with_response: number;
    callouts: number; callouts_answered: number; answer_rate: number | null; failed_alerts: number;
  };
  by_code: { name: string; color: string; count: number; avg_duration_seconds: number | null }[];
  by_day: { day: string; resolved: number; false_alarm: number; open: number }[];
  heatmap: { weekday: number; hour: number; count: number }[];
  by_location: { name: string; count: number }[];
  responses_by_channel: { channel: string; kind: string; count: number }[];
};

type Preset = 'today' | '7d' | '30d' | '90d' | 'month';
type Filters = { from: string; to: string; code_id: string; status: string; extension: string; location: string; department: string; q: string; tests: string };

const TZ = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
const SEGMENTS = ['resolved', 'false_alarm', 'open'] as const;
const HOURS = Array.from({ length: 24 }, (_, i) => i);
const PER_PAGE = 25;

function ymd(d: Date): string {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function rangeFor(p: Preset): { from: string; to: string } {
  const now = new Date();
  const back = (days: number) => ymd(new Date(now.getFullYear(), now.getMonth(), now.getDate() - days));
  switch (p) {
    case 'today':
      return { from: ymd(now), to: ymd(now) };
    case '7d':
      return { from: back(6), to: ymd(now) };
    case '90d':
      return { from: back(89), to: ymd(now) };
    case 'month':
      return { from: ymd(new Date(now.getFullYear(), now.getMonth(), 1)), to: ymd(now) };
    default:
      return { from: back(29), to: ymd(now) };
  }
}

/** Captain Code Reports (Captain Insights): same layout as the other reports. */
export function ReportsPage() {
  const t = useT('captaincode');
  const initialCode = new URLSearchParams(window.location.search).get('code_id') ?? '';
  const [preset, setPreset] = useState<Preset | ''>('30d');
  const [filters, setFilters] = useState<Filters>({ ...rangeFor('30d'), code_id: initialCode, status: '', extension: '', location: '', department: '', q: '', tests: '' });
  const [query, setQuery] = useState(filters);
  const [summary, setSummary] = useState<Summary | null>(null);
  const [rows, setRows] = useState<IncidentRow[]>([]);
  const [total, setTotal] = useState(0);
  const [page, setPage] = useState(1);
  const [codes, setCodes] = useState<Code[]>([]);
  const [options, setOptions] = useState<Options | null>(null);
  const [open, setOpen] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const typing = useRef<number | null>(null);

  const qs = (x: Filters) => new URLSearchParams({ ...Object.fromEntries(Object.entries(x).filter(([, v]) => v !== '')), tz: TZ }).toString();

  // Text filters wait a moment so the report is not re-run on every key press.
  useEffect(() => {
    if (typing.current !== null) {
      window.clearTimeout(typing.current);
    }
    typing.current = window.setTimeout(() => {
      setPage(1);
      setQuery(filters);
    }, 350);
    return () => {
      if (typing.current !== null) {
        window.clearTimeout(typing.current);
      }
    };
  }, [filters]);

  useEffect(() => {
    Promise.all([call<{ codes: Code[] }>('GET', '/api/v1/captaincode/codes'), call<Options>('GET', '/api/v1/captaincode/options')]).then(
      ([c, o]) => {
        setCodes(c.codes);
        setOptions(o);
      },
      (e: Error) => setError(e.message),
    );
  }, []);

  useEffect(() => {
    setBusy(true);
    setError('');
    Promise.all([
      call<Summary>('GET', `/api/v1/captaincode/reports/summary?${qs(query)}`),
      call<{ rows: IncidentRow[]; total: number }>('GET', `/api/v1/captaincode/incidents?${qs(query)}&page=${page}&per_page=${PER_PAGE}`),
    ])
      .then(
        ([s, l]) => {
          setSummary(s);
          setRows(l.rows);
          setTotal(l.total);
        },
        (e: Error) => setError(e.message),
      )
      .finally(() => setBusy(false));
  }, [query, page]);

  async function download(format: 'csv' | 'json' | 'pdf'): Promise<void> {
    const res = await axFetch(`/api/v1/captaincode/reports/export?${qs(query)}&format=${format}`);
    if (!res.ok) {
      setError(t('error.export'));
      return;
    }
    const url = URL.createObjectURL(await res.blob());
    const a = document.createElement('a');
    a.href = url;
    a.download = `captain-code-report-${query.from}-${query.to}.${format}`;
    a.click();
    URL.revokeObjectURL(url);
  }

  const set = (patch: Partial<Filters>) => setFilters((f) => ({ ...f, ...patch }));
  const k = summary?.totals;
  const maxCode = Math.max(1, ...(summary?.by_code ?? []).map((c) => c.count));
  const maxLoc = Math.max(1, ...(summary?.by_location ?? []).map((c) => c.count));
  const maxChan = Math.max(1, ...(summary?.responses_by_channel ?? []).map((c) => c.count));
  const maxDay = Math.max(1, ...(summary?.by_day ?? []).map((d) => d.resolved + d.false_alarm + d.open));
  const heat = new Map((summary?.heatmap ?? []).map((h) => [`${h.weekday}-${h.hour}`, h.count]));
  const maxHeat = Math.max(1, ...(summary?.heatmap ?? []).map((h) => h.count));

  const tiles: [string, string][] = k
    ? [
        ['incidents', String(k.incidents)],
        ['open', String(k.open)],
        ['resolved', String(k.resolved)],
        ['false_alarms', String(k.false_alarms)],
        ['avg_duration', duration(k.avg_duration_seconds)],
        ...(k.avg_first_response_seconds !== null ? ([['first_response', duration(k.avg_first_response_seconds)]] as [string, string][]) : []),
        ...(k.answer_rate !== null ? ([['answer_rate', `${k.answer_rate}%`]] as [string, string][]) : []),
        ['failed_alerts', String(k.failed_alerts)],
        ['repeats', String(k.repeat_activations)],
      ]
    : [];

  const bar = (key: string, label: React.ReactNode, value: number, max: number, color?: string) => (
    <div key={key} className="cc-bar">
      <span className="cc-bar__label">{label}</span>
      <span className="cc-bar__track">
        <span className={`cc-bar__fill${color ? ` cc-code-${color}` : ''}`} style={{ width: `${(100 * value) / max}%` }} />
      </span>
      <span className="cc-bar__value">{value}</span>
    </div>
  );

  return (
    <Page
      className="cc-page"
      title={t('reports.title')}
      lede={t('reports.lede')}
      actions={
        <span className="cc-inline">
          <Button type="button" variant="secondary" viewOk disabled={busy || !summary} onClick={() => void download('csv')}>
            {t('action.export_csv')}
          </Button>
          <Button type="button" variant="secondary" viewOk disabled={busy || !summary} onClick={() => void download('pdf')}>
            {t('action.export_pdf')}
          </Button>
          <Button type="button" variant="secondary" viewOk disabled={busy || !summary} onClick={() => void download('json')}>
            {t('action.export_json')}
          </Button>
        </span>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <div className="cc-presets" role="group" aria-label={t('reports.range')}>
        {(['today', '7d', '30d', '90d', 'month'] as Preset[]).map((p) => (
          <Button
            key={p}
            type="button"
            variant={preset === p ? 'primary' : 'pill'}
            viewOk
            onClick={() => {
              setPreset(p);
              set(rangeFor(p));
            }}
          >
            {t(`preset.${p}`)}
          </Button>
        ))}
      </div>
      <div className="cc-toolbar">
        <label>
          {t('field.from')}
          <input type="date" value={filters.from} onChange={(e) => { setPreset(''); set({ from: e.target.value }); }} />
        </label>
        <label>
          {t('field.to')}
          <input type="date" value={filters.to} onChange={(e) => { setPreset(''); set({ to: e.target.value }); }} />
        </label>
        <label>
          {t('field.code')}
          <select value={filters.code_id} onChange={(e) => set({ code_id: e.target.value })}>
            <option value="">{t('reports.all')}</option>
            {codes.map((c) => (
              <option key={c.id} value={c.id}>
                {c.name}
              </option>
            ))}
          </select>
        </label>
        <label>
          {t('field.status')}
          <select value={filters.status} onChange={(e) => set({ status: e.target.value })}>
            <option value="">{t('reports.all')}</option>
            <option value="open">{t('status.open')}</option>
            {['resolved', 'false_alarm'].map((s) => (
              <option key={s} value={s}>
                {t(`status.${s}`)}
              </option>
            ))}
          </select>
        </label>
        <label>
          {t('field.extension')}
          <input value={filters.extension} inputMode="numeric" size={8} onChange={(e) => set({ extension: e.target.value.replace(/\D/g, '') })} />
        </label>
        <label>
          {t('field.location')}
          <input value={filters.location} inputMode="numeric" size={8} onChange={(e) => set({ location: e.target.value.replace(/\D/g, '') })} />
        </label>
        <label>
          {t('field.department')}
          <input value={filters.department} onChange={(e) => set({ department: e.target.value })} />
        </label>
        <label className="cc-toolbar__grow">
          {t('field.search')}
          <input type="search" value={filters.q} placeholder={t('help.search')} onChange={(e) => set({ q: e.target.value })} />
        </label>
        <label className="cc-toolbar__check">
          <span>
            <input type="checkbox" checked={filters.tests === '1'} onChange={(e) => set({ tests: e.target.checked ? '1' : '' })} /> {t('field.include_tests')}
          </span>
        </label>
      </div>

      {busy && !summary ? <Spinner block /> : null}
      {summary && k ? (
        k.incidents === 0 ? (
          <EmptyState title={t('reports.empty_title')}>{t('reports.empty_body')}</EmptyState>
        ) : (
          <>
            <div className="cc-tiles">
              {tiles.map(([key, value]) => (
                <div key={key} className={`cc-tile${key === 'open' && k.open > 0 ? ' cc-tile--warn' : ''}${key === 'failed_alerts' && k.failed_alerts > 0 ? ' cc-tile--warn' : ''}`}>
                  <span className="cc-tile__label">
                    <ColHelp label={t(`kpi.${key}`)} help={t(`help.kpi.${key}`)} />
                  </span>
                  <span className="cc-tile__value">{value}</span>
                </div>
              ))}
            </div>

            <div className="cc-grid-2">
              <Panel title={t('reports.by_code')}>
                <div className="cc-bars">{summary.by_code.map((c) => bar(c.name, <span className={`cc-codechip cc-code-${c.color}`}><span className="cc-dot" aria-hidden="true" />{c.name}</span>, c.count, maxCode, c.color))}</div>
              </Panel>
              <Panel title={t('reports.by_channel')}>
                {summary.responses_by_channel.length ? (
                  <div className="cc-bars">{summary.responses_by_channel.map((c) => bar(c.channel + c.kind, `${t(`channel.${c.channel}`)} · ${t(`response.${c.kind}`)}`, c.count, maxChan))}</div>
                ) : (
                  <p className="cc-muted">{t('reports.no_answers')}</p>
                )}
              </Panel>
            </div>

            <Panel title={t('reports.trend')}>
              <div className="cc-legend">
                {SEGMENTS.map((s) => (
                  <span key={s}>
                    <i className={`cc-seg--${s}`} />
                    {t(`segment.${s}`)}
                  </span>
                ))}
              </div>
              <div className="cc-trend" role="img" aria-label={t('reports.trend')}>
                {summary.by_day.map((d) => (
                  <div key={d.day} className="cc-trend__col" title={`${d.day}: ${d.resolved + d.false_alarm + d.open}`}>
                    {SEGMENTS.map((s) => (d[s] > 0 ? <div key={s} className={`cc-seg--${s}`} style={{ height: `${(100 * d[s]) / maxDay}%` }} /> : null))}
                  </div>
                ))}
              </div>
            </Panel>

            <div className="cc-grid-2">
              <Panel title={t('reports.heatmap')}>
                <p className="cc-muted">{t('reports.heatmap_help', { tz: TZ })}</p>
                <div className="cc-heat">
                  <span />
                  {HOURS.map((h) => (
                    <span key={h} className="cc-heat__label">
                      {h % 3 === 0 ? h : ''}
                    </span>
                  ))}
                  {[1, 2, 3, 4, 5, 6, 7].map((d) => (
                    <div key={d} style={{ display: 'contents' }}>
                      <span className="cc-heat__label">{t(`day.${d}`)}</span>
                      {HOURS.map((h) => {
                        const n = heat.get(`${d}-${h}`) ?? 0;
                        return (
                          <span
                            key={h}
                            className="cc-heat__cell"
                            title={`${t(`day.${d}`)} ${h}:00 · ${n}`}
                            style={{ opacity: n === 0 ? 0.08 : 0.25 + (0.75 * n) / maxHeat }}
                          />
                        );
                      })}
                    </div>
                  ))}
                </div>
              </Panel>
              <Panel title={t('reports.by_location')}>
                <div className="cc-bars">{summary.by_location.map((c) => bar(c.name, c.name, c.count, maxLoc))}</div>
              </Panel>
            </div>

            <Panel title={t('reports.incidents')}>
              <Table
                columns={[
                  { key: 'number', header: t('col.incident') },
                  { key: 'code', header: t('col.code') },
                  { key: 'when', header: t('col.activated') },
                  { key: 'where', header: t('col.location') },
                  { key: 'who', header: t('col.called_by') },
                  { key: 'status', header: t('col.status') },
                  { key: 'first', header: <ColHelp label={t('col.first_response')} help={t('help.kpi.first_response')} /> },
                  { key: 'duration', header: t('col.duration') },
                  { key: 'open', header: '' },
                ]}
                rows={rows.map((r) => ({
                  key: r.id,
                  number: r.number + (r.is_test ? ` (${t('incident.test')})` : ''),
                  code: <CodeChip code={r.code} />,
                  when: when(r.activated_at),
                  where: [r.location_name, r.department].filter(Boolean).join(' · ') || '—',
                  who: r.trigger_user || r.trigger_extension || t(`method.${r.trigger_method}`),
                  status: <StatusBadge status={r.status} />,
                  first: r.first_response_at ? duration(Math.max(0, Math.round((Date.parse(r.first_response_at.replace(' ', 'T') + 'Z') - Date.parse(r.activated_at.replace(' ', 'T') + 'Z')) / 1000))) : '—',
                  duration: ['active', 'acknowledged'].includes(r.status) ? t('reports.ongoing') : duration(r.duration_seconds),
                  open: (
                    <Button type="button" variant="secondary" viewOk onClick={() => setOpen(r.id)}>
                      {t('action.view')}
                    </Button>
                  ),
                }))}
              />
              <Pagination page={page} total={total} perPage={PER_PAGE} pageCount={Math.max(1, Math.ceil(total / PER_PAGE))} onPage={setPage} />
            </Panel>
          </>
        )
      ) : null}
      {open && options ? <IncidentDialog id={open} options={options} onClose={() => setOpen(null)} /> : null}
    </Page>
  );
}
