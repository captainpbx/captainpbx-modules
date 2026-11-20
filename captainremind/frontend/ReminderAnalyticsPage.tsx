import { useCallback, useEffect, useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Alert, Button, ColHelp, EmptyState, Page, Panel, Spinner, Table } from '@captaincore/ui';
import { call, csvCell, downloadText, resultLabel } from './remindTypes';
import './captainremind.css';

export const routePath = '/reminder-analytics';

type Row = {
  id: string;
  label: string;
  due: number;
  reached: number;
  confirmed: number;
  cancelled: number;
  with_outcome: number;
  success: number;
  reach_rate: number | null;
  confirmation_rate: number | null;
  success_rate: number | null;
};

type Report = {
  range: { from: string; to: string; timezone: string };
  truncated: boolean;
  kpis: {
    due: number;
    called: number;
    reach_rate: number | null;
    response_rate: number | null;
    confirmation_rate: number | null;
    cancelled: number;
    change_requested: number;
    opted_out: number;
    unreachable: number;
    success_rate: number | null;
    outcome_coverage: number | null;
    attempts: number;
    minutes: number;
    attempts_per_confirmation: number | null;
    speech_chars: number;
  };
  funnel: { step: string; value: number }[];
  success_by_response: { group: string; with_outcome: number; success: number; rate: number | null }[];
  trend: { day: string; due: number; confirmed: number; cancelled: number; other: number; no_reply: number; unreachable: number }[];
  by_type: Row[];
  by_provider: Row[];
  by_location: Row[];
  heatmap: { weekday: number; hour: number; calls: number; reached: number }[];
  failures: { result: string; count: number }[];
  types: { id: string; name: string }[];
  providers: string[];
  locations: string[];
};

type Preset = '7d' | '30d' | '90d' | 'month' | 'next7';
const SEGMENTS = ['confirmed', 'cancelled', 'other', 'no_reply', 'unreachable'] as const;
const HOURS = Array.from({ length: 14 }, (_, i) => i + 8);

function iso(d: Date): string {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function rangeFor(p: Preset): { from: string; to: string } {
  const now = new Date();
  const back = (days: number): Date => new Date(now.getFullYear(), now.getMonth(), now.getDate() - days);
  if (p === '7d') return { from: iso(back(6)), to: iso(now) };
  if (p === '90d') return { from: iso(back(89)), to: iso(now) };
  if (p === 'month') return { from: iso(new Date(now.getFullYear(), now.getMonth(), 1)), to: iso(now) };
  if (p === 'next7') return { from: iso(now), to: iso(back(-7)) };
  return { from: iso(back(29)), to: iso(now) };
}

const pct = (v: number | null | undefined): string => (v === null || v === undefined ? '—' : `${v}%`);

export function ReminderAnalyticsPage() {
  const t = useT('captainremind');
  const [preset, setPreset] = useState<Preset | ''>('30d');
  const [filters, setFilters] = useState({ ...rangeFor('30d'), type_id: '', provider: '', location: '' });
  const [report, setReport] = useState<Report | null>(null);
  const [busy, setBusy] = useState(true);
  const [error, setError] = useState('');

  const load = useCallback(async () => {
    setBusy(true);
    setError('');
    const q = new URLSearchParams(Object.entries(filters).filter(([, v]) => v !== '') as [string, string][]);
    try {
      setReport(await call<Report>('GET', `/api/v1/captainremind/analytics?${q}`));
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  }, [filters]);

  useEffect(() => {
    void load();
  }, [load]);

  function exportCsv(): void {
    if (!report) return;
    const head = ['Type', 'Due', 'Reached %', 'Confirmed %', 'Cancelled', 'Outcomes recorded', 'Success %'];
    const lines = report.by_type.map((r) => [r.label, String(r.due), pct(r.reach_rate), pct(r.confirmation_rate), String(r.cancelled), String(r.with_outcome), pct(r.success_rate)]);
    const trendHead = ['Day', 'Due', 'Confirmed', 'Cancelled', 'Other reply', 'No reply', 'Not reached'];
    const trend = report.trend.map((d) => [d.day, String(d.due), String(d.confirmed), String(d.cancelled), String(d.other), String(d.no_reply), String(d.unreachable)]);
    const body = [head, ...lines, [], trendHead, ...trend].map((l) => l.map(csvCell).join(',')).join('\n');
    downloadText(`reminder-analytics-${report.range.from}-${report.range.to}.csv`, body + '\n');
  }

  const k = report?.kpis;
  const maxTrend = Math.max(1, ...(report?.trend.map((d) => d.due) ?? [1]));
  const maxFunnel = Math.max(1, report?.funnel[0]?.value ?? 1);
  const heat = new Map<string, Report['heatmap'][number]>((report?.heatmap ?? []).map((h) => [`${h.weekday}-${h.hour}`, h] as [string, Report['heatmap'][number]]));

  const breakdown = (rows: Row[], title: string, help: string) => (
    <Panel title={title}>
      <p className="rm-muted">{help}</p>
      <Table
        empty={rows.length === 0 ? t('analytics.no_data') : undefined}
        columns={[
          { key: 'label', header: t('col.name') },
          { key: 'due', header: <ColHelp label={t('kpi.due')} help={t('help.kpi.due')} /> },
          { key: 'reach', header: <ColHelp label={t('kpi.reach_rate')} help={t('help.kpi.reach_rate')} /> },
          { key: 'confirm', header: <ColHelp label={t('kpi.confirmation_rate')} help={t('help.kpi.confirmation_rate')} /> },
          { key: 'cancelled', header: t('kpi.cancelled') },
          { key: 'success', header: <ColHelp label={t('kpi.success_rate')} help={t('help.kpi.success_rate')} /> },
        ]}
        rows={rows.map((r) => ({
          key: r.id,
          label: r.label,
          due: r.due,
          reach: pct(r.reach_rate),
          confirm: pct(r.confirmation_rate),
          cancelled: r.cancelled,
          success: `${pct(r.success_rate)} (${r.success}/${r.with_outcome})`,
        }))}
      />
    </Panel>
  );

  return (
    <Page
      className="rm-page"
      title={t('analytics.title')}
      lede={t('analytics.lede')}
      actions={
        <Button type="button" variant="secondary" viewOk disabled={busy || !report} onClick={exportCsv}>
          {t('action.export_csv')}
        </Button>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <div className="rm-toolbar">
        <div className="rm-industries" role="group" aria-label={t('filter.range')}>
          {(['7d', '30d', '90d', 'month', 'next7'] as Preset[]).map((p) => (
            <Button
              key={p}
              type="button"
              variant={preset === p ? 'primary' : 'pill'}
              viewOk
              onClick={() => {
                setPreset(p);
                setFilters({ ...filters, ...rangeFor(p) });
              }}
            >
              {t(`preset.${p}`)}
            </Button>
          ))}
        </div>
        <label>
          {t('filter.from')}
          <input
            type="date"
            value={filters.from}
            onChange={(e) => {
              setPreset('');
              setFilters({ ...filters, from: e.target.value });
            }}
          />
        </label>
        <label>
          {t('filter.to')}
          <input
            type="date"
            value={filters.to}
            onChange={(e) => {
              setPreset('');
              setFilters({ ...filters, to: e.target.value });
            }}
          />
        </label>
        <label>
          {t('filter.type')}
          <select value={filters.type_id} onChange={(e) => setFilters({ ...filters, type_id: e.target.value })}>
            <option value="">{t('filter.all')}</option>
            {(report?.types ?? []).map((x) => (
              <option key={x.id} value={x.id}>
                {x.name}
              </option>
            ))}
          </select>
        </label>
        {(report?.providers.length ?? 0) > 0 ? (
          <label>
            {t('filter.provider')}
            <select value={filters.provider} onChange={(e) => setFilters({ ...filters, provider: e.target.value })}>
              <option value="">{t('filter.all')}</option>
              {report?.providers.map((p) => (
                <option key={p} value={p}>
                  {p}
                </option>
              ))}
            </select>
          </label>
        ) : null}
        {(report?.locations.length ?? 0) > 0 ? (
          <label>
            {t('filter.location')}
            <select value={filters.location} onChange={(e) => setFilters({ ...filters, location: e.target.value })}>
              <option value="">{t('filter.all')}</option>
              {report?.locations.map((p) => (
                <option key={p} value={p}>
                  {p}
                </option>
              ))}
            </select>
          </label>
        ) : null}
      </div>

      {busy && !report ? <Spinner block /> : null}
      {report && k ? (
        k.due === 0 ? (
          <EmptyState title={t('analytics.empty')}>{t('analytics.empty_hint')}</EmptyState>
        ) : (
          <>
            {report.truncated ? <Alert tone="warning">{t('analytics.truncated')}</Alert> : null}
            <div className="rm-tiles">
              {(
                [
                  ['due', String(k.due)],
                  ['reach_rate', pct(k.reach_rate)],
                  ['confirmation_rate', pct(k.confirmation_rate)],
                  ['success_rate', pct(k.success_rate)],
                  ['outcome_coverage', pct(k.outcome_coverage)],
                  ['cancelled', String(k.cancelled)],
                  ['change_requested', String(k.change_requested)],
                  ['unreachable', String(k.unreachable)],
                  ['opted_out', String(k.opted_out)],
                  ['attempts', String(k.attempts)],
                  ['minutes', String(k.minutes)],
                  ['attempts_per_confirmation', k.attempts_per_confirmation === null ? '—' : String(k.attempts_per_confirmation)],
                ] as [string, string][]
              ).map(([key, value]) => (
                <div key={key} className={`rm-tile${key === 'outcome_coverage' && (k.outcome_coverage ?? 100) < 80 ? ' rm-tile--warn' : ''}`}>
                  <span className="rm-tile__label">
                    <ColHelp label={t(`kpi.${key}`)} help={t(`help.kpi.${key}`)} />
                  </span>
                  <span className="rm-tile__value">{value}</span>
                </div>
              ))}
            </div>
            {k.outcome_coverage !== null && k.outcome_coverage < 80 ? <Alert tone="info">{t('analytics.coverage_low')}</Alert> : null}

            <div className="rm-grid-2 rm-panel-gap">
              <Panel title={t('analytics.funnel')}>
                <div className="rm-bars">
                  {report.funnel.map((f) => (
                    <div key={f.step} className="rm-bar">
                      <span>{t(`funnel.${f.step}`)}</span>
                      <span className="rm-bar__track">
                        <span className="rm-bar__fill" style={{ display: 'block', width: `${(100 * f.value) / maxFunnel}%` }} />
                      </span>
                      <span className="rm-bar__value">{f.value}</span>
                    </div>
                  ))}
                </div>
              </Panel>
              <Panel title={t('analytics.success_by_response')}>
                <p className="rm-muted">{t('analytics.success_by_response_help')}</p>
                <div className="rm-bars">
                  {report.success_by_response.map((g) => (
                    <div key={g.group} className="rm-bar">
                      <span>{t(`group.${g.group}`)}</span>
                      <span className="rm-bar__track">
                        <span className="rm-bar__fill" style={{ display: 'block', width: `${g.rate ?? 0}%` }} />
                      </span>
                      <span className="rm-bar__value">{pct(g.rate)}</span>
                    </div>
                  ))}
                </div>
              </Panel>
            </div>

            <Panel title={t('analytics.trend')}>
              <div className="rm-legend">
                {SEGMENTS.map((s) => (
                  <span key={s}>
                    <i className={`rm-trend__seg--${s}`} />
                    {t(`segment.${s}`)}
                  </span>
                ))}
              </div>
              <div className="rm-trend" role="img" aria-label={t('analytics.trend')}>
                {report.trend.map((d) => (
                  <div key={d.day} className="rm-trend__col" title={`${d.day}: ${d.due}`}>
                    {SEGMENTS.map((s) =>
                      d[s] > 0 ? <div key={s} className={`rm-trend__seg--${s}`} style={{ height: `${(100 * d[s]) / maxTrend}%` }} /> : null,
                    )}
                  </div>
                ))}
              </div>
            </Panel>

            <div className="rm-grid-2 rm-panel-gap">
              <Panel title={t('analytics.heatmap')}>
                <p className="rm-muted">{t('analytics.heatmap_help')}</p>
                <div className="rm-heat">
                  <span />
                  {HOURS.map((h) => (
                    <span key={h} className="rm-heat__label">
                      {h}
                    </span>
                  ))}
                  {[1, 2, 3, 4, 5, 6, 7].map((d) => (
                    <div key={d} style={{ display: 'contents' }}>
                      <span className="rm-heat__label">{t(`day.${d}`)}</span>
                      {HOURS.map((h) => {
                        const cell = heat.get(`${d}-${h}`);
                        const rate = cell && cell.calls > 0 ? cell.reached / cell.calls : null;
                        return (
                          <span
                            key={h}
                            className="rm-heat__cell"
                            title={cell ? t('analytics.heat_cell', { calls: cell.calls, reached: cell.reached }) : ''}
                            style={{
                              background:
                                rate === null
                                  ? 'var(--captain-color-chip)'
                                  : `color-mix(in srgb, var(--captain-color-accent) ${Math.round(15 + rate * 85)}%, transparent)`,
                            }}
                          >
                            {rate === null ? '' : Math.round(rate * 100)}
                          </span>
                        );
                      })}
                    </div>
                  ))}
                </div>
              </Panel>
              <Panel title={t('analytics.failures')}>
                <p className="rm-muted">{t('analytics.failures_help')}</p>
                <Table
                  empty={report.failures.length === 0 ? t('analytics.no_failures') : undefined}
                  columns={[
                    { key: 'result', header: t('col.reason') },
                    { key: 'count', header: t('col.count') },
                  ]}
                  rows={report.failures.map((f) => ({ key: f.result, result: resultLabel(t, f.result), count: f.count }))}
                />
              </Panel>
            </div>

            {breakdown(report.by_type, t('analytics.by_type'), t('analytics.by_type_help'))}
            {report.by_provider.length ? breakdown(report.by_provider, t('analytics.by_provider'), t('analytics.by_provider_help')) : null}
            {report.by_location.length ? breakdown(report.by_location, t('analytics.by_location'), t('analytics.by_location_help')) : null}
          </>
        )
      ) : null}
    </Page>
  );
}
