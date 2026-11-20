import { useCallback, useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, ColHelp, EmptyState, HelpTip, Page, Table, usePageLoading } from '@captaincore/ui';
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
  const [draft, setDraft] = useState<Filters>(initial);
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
    const next = { ...draft, ...partial };
    setDraft(next);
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
    <Page title={t('usage.title')} loading={pageLoading}>
      <p className="cp-lede">{t('usage.lede')}</p>
      {error ? <Alert tone="danger">{error}</Alert> : null}

      <section className={`cp-reports${busy ? ' is-loading' : ''}`}>
        <div className="cp-reports__toolbar" role="search">
          <div className="cp-reports__top">
            <div className="cp-reports__presets" role="group" aria-label={t('aria.date_range')}>
              {PRESETS.map((p) => (
                <button
                  key={p.key}
                  type="button"
                  className={`cp-chip${preset === p.key ? ' is-active' : ''}`}
                  onClick={() => onPreset(p.key)}
                >
                  {t(p.labelKey)}
                </button>
              ))}
            </div>
            <div className="cp-reports__actions">
              <Button type="button" onClick={() => applyFilters({}, '')}>
                {t('action.apply')}
              </Button>
              <Button
                type="button"
                variant="ghost"
                onClick={() => {
                  const next = defaultFilters();
                  setDraft(next);
                  applyFilters(next, '7d');
                }}
              >
                {t('action.reset')}
              </Button>
              <Button type="button" variant="secondary" onClick={exportCsv}>
                {t('action.download_csv')}
              </Button>
            </div>
          </div>

          <div className="cp-reports__fields">
            <label>
              <span>{t('label.from')}</span>
              <input
                type="datetime-local"
                value={draft.from}
                onChange={(e) => {
                  setDraft({ ...draft, from: e.target.value });
                  setPreset('');
                }}
              />
            </label>
            <label>
              <span>{t('label.to')}</span>
              <input
                type="datetime-local"
                value={draft.to}
                onChange={(e) => {
                  setDraft({ ...draft, to: e.target.value });
                  setPreset('');
                }}
              />
            </label>
            <label>
              <span>{t('label.policy_filter')}</span>
              <select
                value={draft.policy_id}
                onChange={(e) => setDraft({ ...draft, policy_id: e.target.value })}
                title={t('usage.policy_help')}
              >
                <option value="">{t('option.all_policies')}</option>
                {policies.map((p) => (
                  <option key={p.id} value={p.id}>{p.name}</option>
                ))}
              </select>
            </label>
          </div>
        </div>

        {s ? (
          <div className="cp-reports__kpis" aria-label={t('usage.summary_aria')}>
            {KPI_TILES.map((tile) => (
              <div
                key={tile.summaryKey}
                className={`cp-kpi${applied.event_type === tile.key ? ' is-active' : ''}${tile.warn ? ' is-warn' : ''}`}
              >
                <div className="cp-kpi__head">
                  <button
                    type="button"
                    className="cp-kpi__hit"
                    onClick={() => onEventFilter(tile.key)}
                  >
                    <span className="cp-kpi__label">{t(tile.labelKey)}</span>
                    <strong className="cp-kpi__value">{s[tile.summaryKey] ?? 0}</strong>
                  </button>
                  <span className="cp-help">
                    <HelpTip float label={t(tile.labelKey)} help={t(tile.helpKey)} />
                  </span>
                </div>
              </div>
            ))}
          </div>
        ) : null}

        {report && (report.by_policy.length > 0 || report.top_dialed.length > 0) ? (
          <div className="cp-side-tables">
            {report.by_policy.length > 0 ? (
              <div>
                <h3 className="cp-section-title">{t('usage.by_policy')}</h3>
                <Table>
                  <thead>
                    <tr>
                      <th><ColHelp label={t('col.policy')} help={t('help.col.policy')} /></th>
                      <th><ColHelp label={t('col.count')} help={t('help.col.count')} /></th>
                    </tr>
                  </thead>
                  <tbody>
                    {report.by_policy.map((p) => (
                      <tr key={p.policy_id}>
                        <td>
                          <button
                            type="button"
                            className="cp-linkish"
                            onClick={() => applyFilters({ policy_id: p.policy_id }, preset)}
                          >
                            {p.name}
                          </button>
                        </td>
                        <td>{p.count}</td>
                      </tr>
                    ))}
                  </tbody>
                </Table>
              </div>
            ) : null}
            {report.top_dialed.length > 0 ? (
              <div>
                <h3 className="cp-section-title">{t('usage.top_dialed')}</h3>
                <Table>
                  <thead>
                    <tr>
                      <th><ColHelp label={t('col.number_or_peer')} help={t('help.col.number_or_peer')} /></th>
                      <th><ColHelp label={t('col.count')} help={t('help.col.count')} /></th>
                    </tr>
                  </thead>
                  <tbody>
                    {report.top_dialed.map((d) => (
                      <tr key={d.dialed}>
                        <td>{d.dialed}</td>
                        <td>{d.count}</td>
                      </tr>
                    ))}
                  </tbody>
                </Table>
              </div>
            ) : null}
          </div>
        ) : null}

        <div className="cp-list-head">
          <h2>{t('usage.events_title')}</h2>
        </div>
        {!report || report.events.length === 0 ? (
          <EmptyState title={t('usage.empty_title')}>{t('usage.empty_body')}</EmptyState>
        ) : (
          <Table>
            <thead>
              <tr>
                <th><ColHelp label={t('col.when')} help={t('help.col.when')} /></th>
                <th><ColHelp label={t('col.what')} help={t('help.col.what')} /></th>
                <th><ColHelp label={t('col.who_called')} help={t('help.col.who_called')} /></th>
                <th><ColHelp label={t('col.number_or_peer')} help={t('help.col.number_or_peer')} /></th>
                <th><ColHelp label={t('col.policy')} help={t('help.col.policy')} /></th>
              </tr>
            </thead>
            <tbody>
              {report.events.map((e) => (
                <tr key={e.id}>
                  <td>{e.occurred_at.replace('T', ' ').slice(0, 19)}</td>
                  <td>{e.event_label}</td>
                  <td>{e.caller_ext || '—'}</td>
                  <td>{e.peer_or_dialed || '—'}</td>
                  <td>{e.policy_name || '—'}</td>
                </tr>
              ))}
            </tbody>
          </Table>
        )}
      </section>
    </Page>
  );
}
