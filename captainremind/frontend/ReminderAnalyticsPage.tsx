import { useCallback, useEffect, useState } from 'react';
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
  HelpTip,
  Legend,
  Metric,
  Page,
  RangeBar,
  Ranking,
  ReportCard,
  ReportFrame,
  Spinner,
  type ChartSeries,
  type ChartTone,
} from '@captaincore/ui';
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
const SEGMENT_TONE: Record<(typeof SEGMENTS)[number], ChartTone> = { confirmed: 'good', cancelled: 'bad', other: 'a', no_reply: 'off', unreachable: 'warn' };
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
  const heat = new Map<string, Report['heatmap'][number]>((report?.heatmap ?? []).map((item) => [`${item.weekday}-${item.hour}`, item]));
  const days = (report?.trend ?? []).map((item) => item.day);
  const trend: ChartSeries[] = SEGMENTS.map((key) => ({
    key,
    label: t(`segment.${key}`),
    tone: SEGMENT_TONE[key],
    values: Object.fromEntries((report?.trend ?? []).map((item) => [item.day, item[key]])),
  }));
  const metrics: Array<[string, string]> = k
    ? [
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
      ]
    : [];
  const names = (values: string[]) => [{ value: '', label: t('filter.all') }, ...values.map((value) => ({ value, label: value }))];

  const breakdown = (rows: Row[], title: string, help: string) => (
    <DataTable
      title={
        <>
          {title} <HelpTip label={title} help={help} />
        </>
      }
      label={title}
      rows={rows}
      rowKey={(row) => row.id}
      empty={<EmptyState title={t('analytics.no_data')} />}
      columns={[
        { key: 'label', label: t('col.name'), render: (row) => row.label },
        { key: 'due', label: t('kpi.due'), help: t('help.kpi.due'), align: 'end', render: (row) => row.due },
        { key: 'reach', label: t('kpi.reach_rate'), help: t('help.kpi.reach_rate'), align: 'end', render: (row) => pct(row.reach_rate) },
        { key: 'confirm', label: t('kpi.confirmation_rate'), help: t('help.kpi.confirmation_rate'), align: 'end', render: (row) => pct(row.confirmation_rate) },
        { key: 'cancelled', label: t('kpi.cancelled'), align: 'end', render: (row) => row.cancelled },
        { key: 'success', label: t('kpi.success_rate'), help: t('help.kpi.success_rate'), align: 'end', render: (row) => `${pct(row.success_rate)} (${row.success}/${row.with_outcome})` },
      ]}
    />
  );

  return (
    <Page
      title={t('analytics.title')}
      lede={t('analytics.lede')}
      actions={
        <Button viewOk disabled={busy || !report} onClick={exportCsv}>
          {t('action.export_csv')}
        </Button>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <ReportFrame
        busy={busy}
        range={
          <RangeBar
            presets={(['7d', '30d', '90d', 'month', 'next7'] as Preset[]).map((key) => ({ key, label: t(`preset.${key}`) }))}
            value={preset}
            onPick={(key) => {
              setPreset(key as Preset);
              setFilters({ ...filters, ...rangeFor(key as Preset) });
            }}
            from={filters.from}
            to={filters.to}
            onDates={(field, value) => {
              setPreset('');
              setFilters({ ...filters, [field]: value });
            }}
          />
        }
        filters={
          <FilterBar>
            <FilterSelect
              label={t('filter.type')}
              value={filters.type_id}
              onChange={(type_id) => setFilters({ ...filters, type_id })}
              options={[{ value: '', label: t('filter.all') }, ...(report?.types ?? []).map((item) => ({ value: item.id, label: item.name }))]}
            />
            {report?.providers.length ? (
              <FilterSelect label={t('filter.provider')} value={filters.provider} onChange={(provider) => setFilters({ ...filters, provider })} options={names(report.providers)} />
            ) : null}
            {report?.locations.length ? (
              <FilterSelect label={t('filter.location')} value={filters.location} onChange={(location) => setFilters({ ...filters, location })} options={names(report.locations)} />
            ) : null}
          </FilterBar>
        }
        metrics={
          k && k.due > 0
            ? metrics.map(([key, value]) => (
                <Metric
                  key={key}
                  label={t(`kpi.${key}`)}
                  help={t(`help.kpi.${key}`)}
                  value={value}
                  tone={key === 'outcome_coverage' && (k.outcome_coverage ?? 100) < 80 ? 'warning' : 'neutral'}
                />
              ))
            : undefined
        }
        picture={
          report && k && k.due > 0 ? (
            <>
              <ReportCard wide title={t('analytics.trend')} action={<Legend items={trend} />}>
                <Chart label={t('analytics.trend')} days={days} series={trend} />
              </ReportCard>
              <ReportCard title={t('analytics.funnel')}>
                <Ranking empty={t('analytics.no_data')} items={report.funnel.map((item) => ({ key: item.step, label: t(`funnel.${item.step}`), value: item.value }))} />
              </ReportCard>
              <ReportCard title={t('analytics.success_by_response')} help={t('analytics.success_by_response_help')}>
                <Ranking
                  empty={t('analytics.no_data')}
                  items={report.success_by_response.map((item) => ({ key: item.group, label: t(`group.${item.group}`), value: item.rate ?? 0, text: pct(item.rate) }))}
                />
              </ReportCard>
              <ReportCard title={t('analytics.heatmap')} help={t('analytics.heatmap_help')}>
                <Heatmap
                  label={t('analytics.heatmap')}
                  hours={HOURS}
                  rows={[1, 2, 3, 4, 5, 6, 7].map((day) => ({ key: String(day), label: t(`day.${day}`) }))}
                  cell={(day, hour) => {
                    const item = heat.get(`${day}-${hour}`);
                    return item && item.calls > 0
                      ? { share: item.reached / item.calls, title: t('analytics.heat_cell', { calls: item.calls, reached: item.reached }) }
                      : { share: null };
                  }}
                />
              </ReportCard>
              <ReportCard title={t('analytics.failures')} help={t('analytics.failures_help')}>
                <Ranking tone="bad" empty={t('analytics.no_failures')} items={report.failures.map((item) => ({ key: item.result, label: resultLabel(t, item.result), value: item.count }))} />
              </ReportCard>
            </>
          ) : undefined
        }
      >
        {busy && !report ? <Spinner block /> : null}
        {report && k ? (
          k.due === 0 ? (
            <EmptyState title={t('analytics.empty')}>{t('analytics.empty_hint')}</EmptyState>
          ) : (
            <>
              {report.truncated ? <Alert tone="warning">{t('analytics.truncated')}</Alert> : null}
              {k.outcome_coverage !== null && k.outcome_coverage < 80 ? <Alert tone="info">{t('analytics.coverage_low')}</Alert> : null}
              {breakdown(report.by_type, t('analytics.by_type'), t('analytics.by_type_help'))}
              {report.by_provider.length ? breakdown(report.by_provider, t('analytics.by_provider'), t('analytics.by_provider_help')) : null}
              {report.by_location.length ? breakdown(report.by_location, t('analytics.by_location'), t('analytics.by_location_help')) : null}
            </>
          )
        ) : null}
      </ReportFrame>
    </Page>
  );
}
