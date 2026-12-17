import { useCallback, useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Button,
  DataTable,
  EmptyState,
  FilterBar,
  FilterSelect,
  Metric,
  Page,
  RangeBar,
  Ranking,
  ReportCard,
  ReportFrame,
  usePageLoading,
} from '@captaincore/ui';
import './callingpolicy.css';

export const routePath = '/calling-policy-analytics';

type PresetKey = 'today' | 'yesterday' | '7d' | '30d' | 'month';

type Filters = {
  from: string;
  to: string;
  event_type: string;
  policy_id: string;
};

type Report = {
  summary: Record<string, number>;
  by_policy: Array<{ policy_id: string; name: string; count: number }>;
  top_dialed: Array<{ dialed: string; count: number }>;
  events: Array<{
    id: string;
    event_label: string;
    caller_ext: string;
    peer_or_dialed: string;
    policy_id: string;
    policy_name: string;
    occurred_at: string;
    detail: string;
  }>;
};

const PRESETS: Array<{ key: PresetKey; labelKey: string }> = [
  { key: 'today', labelKey: 'preset.today' },
  { key: 'yesterday', labelKey: 'preset.yesterday' },
  { key: '7d', labelKey: 'preset.7d' },
  { key: '30d', labelKey: 'preset.30d' },
  { key: 'month', labelKey: 'preset.month' },
];

const KPI_TILES: Array<{ key: string; labelKey: string; helpKey: string; warn?: boolean; summaryKey: string }> = [
  { key: '', labelKey: 'kpi.total', helpKey: 'chip.all_help', summaryKey: 'total' },
  { key: 'policy_deny_outbound', labelKey: 'kpi.blocked_outside', helpKey: 'chip.blocked_outside_help', warn: true, summaryKey: 'blocked_outside' },
  { key: 'policy_deny_internal', labelKey: 'kpi.blocked_internal', helpKey: 'chip.blocked_inside_help', warn: true, summaryKey: 'blocked_internal' },
  { key: 'policy_deny_pattern', labelKey: 'kpi.blocked_pattern', helpKey: 'chip.blocked_pattern_help', warn: true, summaryKey: 'blocked_pattern' },
  { key: 'pin_success', labelKey: 'kpi.pin_ok', helpKey: 'chip.pin_ok_help', summaryKey: 'pin_ok' },
  { key: 'pin_failure', labelKey: 'kpi.pin_fail', helpKey: 'chip.pin_fail_help', warn: true, summaryKey: 'pin_fail' },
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

function defaultFilters(): Filters {
  const range = presetRange('7d');
  return { from: range.from, to: range.to, event_type: '', policy_id: '' };
}

export function CallingPolicyUsagePage() {
  const t = useT('callingpolicy');
  const [pageLoading, finishLoading] = usePageLoading();
  const initial = defaultFilters();
  const [applied, setApplied] = useState<Filters>(initial);
  const [preset, setPreset] = useState<PresetKey | ''>('7d');
  const [error, setError] = useState('');
  const [report, setReport] = useState<Report | null>(null);
  const [policies, setPolicies] = useState<Array<{ id: string; name: string }>>([]);
  const [busy, setBusy] = useState(false);

  const loadPolicies = useCallback(async () => {
    const res = await api('GET', '/api/v1/calling-policy');
    if (res.ok && Array.isArray(res.data.policies)) {
      setPolicies(
        (res.data.policies as Array<{ id: string; name: string }>).map((p) => ({ id: p.id, name: p.name })),
      );
    }
  }, []);

  const load = useCallback(async (filters: Filters) => {
    setBusy(true);
    setError('');
    try {
      const q = new URLSearchParams({
        from: toApiTs(filters.from),
        to: toApiTs(filters.to),
        limit: '200',
      });
      if (filters.event_type) q.set('event_type', filters.event_type);
      const res = await api('GET', `/api/v1/calling-policy-analytics?${q}`);
      if (!res.ok) {
        setError(t('error.load_usage'));
        return;
      }
      let next = res.data.report as Report;
      if (filters.policy_id) {
        next = {
          ...next,
          events: next.events.filter((e) => e.policy_id === filters.policy_id),
        };
      }
      setReport(next);
    } finally {
      setBusy(false);
      finishLoading();
    }
  }, [finishLoading, t]);

  useEffect(() => {
    void loadPolicies();
  }, [loadPolicies]);

  useEffect(() => {
    void load(applied);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  function applyFilters(partial: Partial<Filters>, nextPreset: PresetKey | '' = '') {
    const next = { ...applied, ...partial };
    setApplied(next);
    setPreset(nextPreset);
    void load(next);
  }

  function onPreset(key: PresetKey) {
    applyFilters(presetRange(key), key);
  }

  function onEventFilter(key: string) {
    applyFilters({ event_type: key }, preset);
  }

  function exportCsv() {
    const q = new URLSearchParams({
      from: toApiTs(applied.from),
      to: toApiTs(applied.to),
    });
    if (applied.event_type) q.set('event_type', applied.event_type);
    window.location.href = `/api/v1/calling-policy-analytics/export?${q}`;
  }

  const s = report?.summary;

  return (
    <Page
      title={t('usage.title')}
      lede={t('usage.lede')}
      loading={pageLoading}
      actions={
        <Button viewOk onClick={exportCsv}>
          {t('action.download_csv')}
        </Button>
      }
    >
      <ReportFrame
        busy={busy}
        range={
          <RangeBar
            presets={PRESETS.map((item) => ({ key: item.key, label: t(item.labelKey) }))}
            value={preset}
            onPick={(key) => onPreset(key as PresetKey)}
            type="datetime-local"
            from={applied.from}
            to={applied.to}
            onDates={(field, value) => applyFilters({ [field]: value }, '')}
          />
        }
        filters={
          <FilterBar
            chips={
              applied.event_type
                ? [
                    {
                      key: 'event',
                      label: t(KPI_TILES.find((tile) => tile.key === applied.event_type)?.labelKey ?? 'usage.events_title'),
                      onClear: () => onEventFilter(''),
                    },
                  ]
                : []
            }
          >
            <FilterSelect
              label={t('label.policy_filter')}
              value={applied.policy_id}
              onChange={(policy_id) => applyFilters({ policy_id }, preset)}
              options={[{ value: '', label: t('option.all_policies') }, ...policies.map((item) => ({ value: item.id, label: item.name }))]}
            />
          </FilterBar>
        }
        metrics={
          s
            ? KPI_TILES.map((tile) => (
                <Metric
                  key={tile.summaryKey}
                  label={t(tile.labelKey)}
                  help={t(tile.helpKey)}
                  value={s[tile.summaryKey] ?? 0}
                  tone={tile.warn && (s[tile.summaryKey] ?? 0) > 0 ? 'danger' : 'neutral'}
                  pressed={applied.event_type !== '' && applied.event_type === tile.key}
                  onClick={() => onEventFilter(tile.key)}
                />
              ))
            : undefined
        }
        picture={
          report && (report.by_policy.length > 0 || report.top_dialed.length > 0) ? (
            <>
              <ReportCard title={t('usage.by_policy')}>
                <Ranking
                  empty={t('usage.empty_title')}
                  items={report.by_policy.map((item) => ({ key: item.policy_id, label: item.name, value: item.count }))}
                  onOpen={(policy_id) => applyFilters({ policy_id }, preset)}
                />
              </ReportCard>
              <ReportCard title={t('usage.top_dialed')}>
                <Ranking
                  empty={t('usage.empty_title')}
                  items={report.top_dialed.map((item) => ({ key: item.dialed, label: item.dialed, value: item.count }))}
                />
              </ReportCard>
            </>
          ) : undefined
        }
      >
        <DataTable
          title={t('usage.events_title')}
          label={t('usage.events_title')}
          loading={busy}
          error={error || undefined}
          onRetry={() => void load(applied)}
          rows={report?.events ?? []}
          rowKey={(row) => row.id}
          empty={<EmptyState title={t('usage.empty_title')}>{t('usage.empty_body')}</EmptyState>}
          columns={[
            { key: 'when', label: t('col.when'), help: t('help.col.when'), render: (row) => row.occurred_at.replace('T', ' ').slice(0, 19) },
            { key: 'what', label: t('col.what'), help: t('help.col.what'), render: (row) => row.event_label },
            { key: 'who', label: t('col.who_called'), help: t('help.col.who_called'), render: (row) => row.caller_ext || '—' },
            { key: 'number', label: t('col.number_or_peer'), help: t('help.col.number_or_peer'), render: (row) => row.peer_or_dialed || '—' },
            { key: 'policy', label: t('col.policy'), help: t('help.col.policy'), render: (row) => row.policy_name || '—' },
          ]}
        />
      </ReportFrame>
    </Page>
  );
}
