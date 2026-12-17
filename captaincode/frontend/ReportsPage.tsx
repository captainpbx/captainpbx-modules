import { useEffect, useRef, useState } from 'react';
import { axFetch } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  Button,
  Chart,
  DataTable,
  EmptyState,
  FilterBar,
  FilterInput,
  FilterSelect,
  Heatmap,
  Legend,
  Metric,
  Page,
  RangeBar,
  Ranking,
  ReportCard,
  ReportFrame,
  SearchBox,
  Spinner,
  type ChartSeries,
  type ChartTone,
  type FilterChip,
} from '@captaincore/ui';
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
const SEGMENT_TONE: Record<(typeof SEGMENTS)[number], ChartTone> = { resolved: 'good', false_alarm: 'off', open: 'bad' };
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

  const days = (summary?.by_day ?? []).map((item) => item.day);
  const trend: ChartSeries[] = SEGMENTS.map((key) => ({
    key,
    label: t(`segment.${key}`),
    tone: SEGMENT_TONE[key],
    values: Object.fromEntries((summary?.by_day ?? []).map((item) => [item.day, item[key]])),
  }));
  const chips: FilterChip[] = (
    [
      ['extension', t('field.extension')],
      ['location', t('field.location')],
      ['department', t('field.department')],
    ] as Array<['extension' | 'location' | 'department', string]>
  )
    .filter(([key]) => filters[key] !== '')
    .map(([key, label]) => ({ key, label: `${label}: ${filters[key]}`, onClear: () => set({ [key]: '' }) }));

  return (
    <Page
      title={t('reports.title')}
      lede={t('reports.lede')}
      actions={(['csv', 'pdf', 'json'] as const).map((format) => (
        <Button key={format} viewOk disabled={busy || !summary} onClick={() => void download(format)}>
          {t(`action.export_${format}`)}
        </Button>
      ))}
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <ReportFrame
        busy={busy}
        range={
          <RangeBar
            presets={(['today', '7d', '30d', '90d', 'month'] as Preset[]).map((key) => ({ key, label: t(`preset.${key}`) }))}
            value={preset}
            onPick={(key) => {
              setPreset(key as Preset);
              set(rangeFor(key as Preset));
            }}
            from={filters.from}
            to={filters.to}
            onDates={(field, value) => {
              setPreset('');
              set({ [field]: value });
            }}
          />
        }
        filters={
          <FilterBar
            search={<SearchBox live label={t('field.search')} placeholder={t('help.search')} value={filters.q} onSearch={(q) => set({ q })} />}
            chips={chips}
            onReset={() => set({ extension: '', location: '', department: '' })}
          >
            <FilterSelect
              label={t('field.code')}
              value={filters.code_id}
              onChange={(code_id) => set({ code_id })}
              options={[{ value: '', label: t('reports.all') }, ...codes.map((code) => ({ value: code.id, label: code.name }))]}
            />
            <FilterSelect
              label={t('field.status')}
              value={filters.status}
              onChange={(status) => set({ status })}
              options={[{ value: '', label: t('reports.all') }, ...['open', 'resolved', 'false_alarm'].map((value) => ({ value, label: t(`status.${value}`) }))]}
            />
            <FilterInput numeric label={t('field.extension')} value={filters.extension} onChange={(extension) => set({ extension })} />
            <FilterInput numeric label={t('field.location')} value={filters.location} onChange={(location) => set({ location })} />
            <FilterInput label={t('field.department')} value={filters.department} onChange={(department) => set({ department })} />
            <label className="ax-filtercheck">
              <input type="checkbox" className="ax-view-ok" checked={filters.tests === '1'} onChange={(event) => set({ tests: event.target.checked ? '1' : '' })} />
              {t('field.include_tests')}
            </label>
          </FilterBar>
        }
        metrics={
          k && k.incidents > 0
            ? tiles.map(([key, value]) => (
                <Metric
                  key={key}
                  label={t(`kpi.${key}`)}
                  help={t(`help.kpi.${key}`)}
                  value={value}
                  tone={(key === 'open' && k.open > 0) || (key === 'failed_alerts' && k.failed_alerts > 0) ? 'danger' : 'neutral'}
                />
              ))
            : undefined
        }
        picture={
          summary && k && k.incidents > 0 ? (
            <>
              <ReportCard wide title={t('reports.trend')} action={<Legend items={trend} />}>
                <Chart label={t('reports.trend')} days={days} series={trend} />
              </ReportCard>
              <ReportCard title={t('reports.by_code')}>
                <Ranking empty={t('reports.empty_title')} items={summary.by_code.map((code) => ({ key: code.name, label: <CodeChip code={code} />, value: code.count }))} />
              </ReportCard>
              <ReportCard title={t('reports.by_channel')}>
                <Ranking
                  empty={t('reports.no_answers')}
                  items={summary.responses_by_channel.map((item) => ({ key: item.channel + item.kind, label: `${t(`channel.${item.channel}`)} · ${t(`response.${item.kind}`)}`, value: item.count }))}
                />
              </ReportCard>
              <ReportCard title={t('reports.heatmap')} help={t('reports.heatmap_help', { tz: TZ })}>
                <Heatmap
                  label={t('reports.heatmap')}
                  hours={HOURS}
                  rows={[1, 2, 3, 4, 5, 6, 7].map((day) => ({ key: String(day), label: t(`day.${day}`) }))}
                  cell={(day, hour) => {
                    const count = heat.get(`${day}-${hour}`) ?? 0;
                    return { share: count === 0 ? null : count / maxHeat, title: `${t(`day.${day}`)} ${hour}:00 · ${count}` };
                  }}
                />
              </ReportCard>
              <ReportCard title={t('reports.by_location')}>
                <Ranking empty={t('reports.empty_title')} items={summary.by_location.map((item) => ({ key: item.name, label: item.name, value: item.count }))} />
              </ReportCard>
            </>
          ) : undefined
        }
      >
        {busy && !summary ? <Spinner block /> : null}
        {summary && k ? (
          k.incidents === 0 ? (
            <EmptyState title={t('reports.empty_title')}>{t('reports.empty_body')}</EmptyState>
          ) : (
            <DataTable
              title={t('reports.incidents')}
              label={t('reports.incidents')}
              loading={busy}
              rows={rows}
              rowKey={(row) => row.id}
              onRow={(row) => setOpen(row.id)}
              page={page}
              total={total}
              perPage={PER_PAGE}
              pageCount={Math.max(1, Math.ceil(total / PER_PAGE))}
              onPage={setPage}
              columns={[
                {
                  key: 'number',
                  label: t('col.incident'),
                  render: (row) => (
                    <button type="button" className="ax-linkbtn ax-view-ok" onClick={() => setOpen(row.id)}>
                      {row.number + (row.is_test ? ` (${t('incident.test')})` : '')}
                    </button>
                  ),
                },
                { key: 'code', label: t('col.code'), render: (row) => <CodeChip code={row.code} /> },
                { key: 'when', label: t('col.activated'), render: (row) => when(row.activated_at) },
                { key: 'where', label: t('col.location'), render: (row) => [row.location_name, row.department].filter(Boolean).join(' · ') || '—' },
                { key: 'who', label: t('col.called_by'), render: (row) => row.trigger_user || row.trigger_extension || t(`method.${row.trigger_method}`) },
                { key: 'status', label: t('col.status'), render: (row) => <StatusBadge status={row.status} /> },
                {
                  key: 'first',
                  label: t('col.first_response'),
                  help: t('help.kpi.first_response'),
                  align: 'end',
                  render: (row) =>
                    row.first_response_at
                      ? duration(Math.max(0, Math.round((Date.parse(row.first_response_at.replace(' ', 'T') + 'Z') - Date.parse(row.activated_at.replace(' ', 'T') + 'Z')) / 1000)))
                      : '—',
                },
                { key: 'duration', label: t('col.duration'), align: 'end', render: (row) => (['active', 'acknowledged'].includes(row.status) ? t('reports.ongoing') : duration(row.duration_seconds)) },
              ]}
            />
          )
        ) : null}
      </ReportFrame>
      {open && options ? <IncidentDialog id={open} options={options} onClose={() => setOpen(null)} /> : null}
    </Page>
  );
}
