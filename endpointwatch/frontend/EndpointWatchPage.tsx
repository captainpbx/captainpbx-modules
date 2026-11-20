import { Fragment, useCallback, useEffect, useRef, useState, type FormEvent, type PointerEvent as ReactPointerEvent } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, BootSplash, Button, Field, Fields, Modal, Page, Panel, RowExpandButton, Spinner, TabPanel, Tabs, Toggle, useViewOnly } from '@captaincore/ui';
import { GeoCell, type GeoInfo } from './geoDisplay';
import { RegHistoryModal } from './RegHistoryModal';
import { TrunkHistoryModal } from './TrunkHistoryModal';
import './endpointwatch.css';

export const routePath = '/endpointwatch';

/** Soft re-load while the page stays open. Manual Refresh forces a live collect. */
const POLL_MS = 60_000;

type RegHistorySummary = {
  last_reg_at?: string | null;
  last_device_ip?: string | null;
  last_network_ip?: string | null;
  drops_7d?: number;
  events_7d?: number;
  active_instances?: number;
  instances_7d?: number;
};

type ContactItem = {
  contact_key?: string | null;
  uri?: string | null;
  hash?: string | null;
  device_ip?: string | null;
  network_ip?: string | null;
  rtt_ms?: number | null;
  user_agent?: string | null;
  qualify_status?: string | null;
  status?: string | null;
  device_label?: string | null;
  endpoint?: string | null;
  degraded?: boolean;
  degrade_level?: string | null;
  geo?: GeoInfo | null;
};

type InstanceRow = {
  device_id?: string;
  label?: string;
  type?: string;
  endpoint?: string;
  status?: string;
  rtt_ms?: number | null;
  device_ip?: string | null;
  network_ip?: string | null;
  user_agent?: string | null;
  geo?: GeoInfo | null;
  contacts?: number;
  max_contacts?: number | null;
  contact_items?: ContactItem[];
};

type EndpointRow = {
  id?: string;
  extension_id?: string;
  number?: string;
  display_name?: string;
  label?: string;
  endpoint?: string;
  status?: string;
  rtt_ms?: number | null;
  device_ip?: string | null;
  network_ip?: string | null;
  geo?: GeoInfo | null;
  contact_items?: ContactItem[];
  instances?: InstanceRow[];
  contacts?: number;
  max_contacts?: number | null;
  device_count?: number;
  user_agent?: string | null;
  reg_history?: RegHistorySummary;
};

function formatIp(device?: string | null, network?: string | null): string {
  const d = (device || '').trim();
  const n = (network || '').trim();
  if (d && n && d !== n) return `${d} · ${n}`;
  return n || d || '—';
}

/** Prefer device instances; fall back to flat contact_items for older payloads. */
function extensionInstances(row: EndpointRow): InstanceRow[] {
  if (row.instances && row.instances.length > 0) {
    return row.instances;
  }
  const items = row.contact_items ?? [];
  if (items.length === 0) {
    return [];
  }
  return items.map((ci, idx) => {
    const qs = (ci.qualify_status || '').toLowerCase();
    let status = ci.status || row.status || 'online';
    if (qs === 'unavail' || qs === 'unreachable') status = 'offline';
    return {
      device_id: `${row.id || row.number || 'x'}-c-${idx}`,
      label: ci.device_label || row.label || '',
      endpoint: ci.endpoint || undefined,
      status,
      rtt_ms: ci.rtt_ms ?? null,
      device_ip: ci.device_ip ?? null,
      network_ip: ci.network_ip ?? ci.device_ip ?? null,
      user_agent: ci.user_agent ?? null,
      geo: ci.geo ?? null,
      contacts: 1,
      max_contacts: row.max_contacts,
      contact_items: [ci],
    };
  });
}

type TrunkRow = {
  id?: string;
  name?: string;
  status?: string;
  sends_register?: boolean;
  reg_status?: string | null;
  reg_updated_at?: string | null;
  rtt_ms?: number | null;
  direction?: string;
  calls?: number;
  inbound?: number;
  outbound?: number;
  max_channels?: number;
  utilization?: number | null;
};

type Snapshot = {
  generated_at?: string;
  cached?: boolean;
  total?: number;
  online?: number;
  offline?: number;
  flapping?: number;
  high_rtt?: number;
  endpoints?: EndpointRow[];
  trunks?: { items?: TrunkRow[]; overall?: { current?: number; inbound?: number; outbound?: number } };
  geoip?: { ready?: boolean; enabled?: boolean };
  maintenance?: { active?: boolean; message?: string };
};

type HistoryPoint = {
  sampled_at?: string;
  online?: number;
  offline?: number;
  total?: number;
  flapping?: number;
  high_rtt?: number;
  current?: number;
  inbound?: number;
  outbound?: number;
};

type ChartHover = {
  point: HistoryPoint;
  x: number;
  y: number;
};

function formatWhen(raw?: string): string {
  if (!raw) return '—';
  const d = new Date(raw.includes('T') ? raw : raw.replace(' ', 'T'));
  if (Number.isNaN(d.getTime())) return raw;
  return d.toLocaleString(undefined, {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

function trunkStatusKey(row: TrunkRow): string {
  if (row.sends_register) {
    return row.reg_status || 'unregistered';
  }
  return row.status || 'offline';
}

function trunkStatusClass(key: string): string {
  if (key === 'registered' || key === 'online') return 'is-online is-registered';
  if (key === 'trying') return 'is-trying';
  if (key === 'rejected') return 'is-rejected';
  if (key === 'unregistered') return 'is-offline is-unregistered';
  if (key === 'offline') return 'is-offline';
  return '';
}

type Settings = Record<string, unknown>;

const RULE_TABS = [
  { id: 'thresholds', labelKey: 'tab.thresholds' },
  { id: 'endpoints', labelKey: 'tab.endpoints' },
  { id: 'trunks', labelKey: 'tab.trunks' },
  { id: 'maintenance', labelKey: 'tab.maintenance' },
] as const;

export function EndpointWatchPage() {
  const t = useT('endpointwatch');
  const viewOnly = useViewOnly();
  const [snapshot, setSnapshot] = useState<Snapshot | null>(null);
  const [history, setHistory] = useState<HistoryPoint[]>([]);
  const [trunkHistory, setTrunkHistory] = useState<HistoryPoint[]>([]);
  const [range, setRange] = useState<'24h' | '7d' | '30d'>('24h');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [filterBusy, setFilterBusy] = useState(false);
  const [rulesOpen, setRulesOpen] = useState(false);
  const [ruleTab, setRuleTab] = useState<string>('thresholds');
  const [settings, setSettings] = useState<Settings | null>(null);
  const [saving, setSaving] = useState(false);
  const [regDetail, setRegDetail] = useState<{ id: string; title: string } | null>(null);
  const [trunkDetail, setTrunkDetail] = useState<{ id: string; title: string } | null>(null);
  const [monitorTab, setMonitorTab] = useState<'endpoints' | 'trunks'>(() =>
    new URLSearchParams(window.location.search).get('tab') === 'trunks' ? 'trunks' : 'endpoints',
  );
  const [expandedExt, setExpandedExt] = useState<string | null>(null);
  const [chartHover, setChartHover] = useState<ChartHover | null>(null);
  const chartRef = useRef<HTMLDivElement | null>(null);
  const rangeRef = useRef(range);
  const rangeBoot = useRef(true);
  const deepTrunk = useRef(new URLSearchParams(window.location.search).get('trunk'));
  rangeRef.current = range;

  const applyPayload = useCallback((snap: Snapshot | null, hist: HistoryPoint[], trunks: HistoryPoint[] = []) => {
    setSnapshot(snap);
    setHistory(hist);
    setTrunkHistory(trunks);
    setError(null);
  }, []);

  /** Soft read: live snapshot + history (cache-busted). */
  const loadSoft = useCallback(async () => {
    const bust = `t=${Date.now()}`;
    const r = rangeRef.current;
    const [snapRes, histRes] = await Promise.all([
      api('GET', `/api/v1/endpointwatch/monitor/snapshot?${bust}`),
      api('GET', `/api/v1/endpointwatch/monitor/history?range=${r}&${bust}`),
    ]);
    if (!snapRes.ok || !histRes.ok) {
      const detail =
        (typeof snapRes.data.message === 'string' && snapRes.data.message) ||
        (typeof histRes.data.message === 'string' && histRes.data.message) ||
        '';
      setError(detail !== '' ? detail : 'Failed to load EndpointWatch');
      return;
    }
    applyPayload(
      (snapRes.data.snapshot as Snapshot | undefined) ?? null,
      (histRes.data.history as HistoryPoint[] | undefined) ?? [],
      (histRes.data.trunks as HistoryPoint[] | undefined) ?? [],
    );
  }, [applyPayload]);

  /**
   * Force collect via AMI (persist sample + evaluate alerts server-side), then apply
   * snapshot + history from the response so KPI counts update immediately.
   */
  const loadForce = useCallback(async () => {
    const r = rangeRef.current;
    const res = await api('POST', '/api/v1/endpointwatch/refresh', { range: r });
    if (res.ok) {
      applyPayload(
        (res.data.snapshot as Snapshot | undefined) ?? null,
        (res.data.history as HistoryPoint[] | undefined) ?? [],
        (res.data.trunks as HistoryPoint[] | undefined) ?? [],
      );
      return;
    }
    // Read-only operators still get a soft reload.
    if (res.status === 403) {
      await loadSoft();
      return;
    }
    const detail =
      (typeof res.data.message === 'string' && res.data.message) ||
      (typeof res.data.error === 'string' && res.data.error) ||
      '';
    setError(detail !== '' ? detail : 'Refresh failed');
    await loadSoft();
  }, [applyPayload, loadSoft]);

  useEffect(() => {
    let cancelled = false;
    void (async () => {
      try {
        await loadSoft();
      } catch (e) {
        if (!cancelled) {
          setError(e instanceof Error ? e.message : 'Failed to load EndpointWatch');
        }
      }
    })();
    const id = window.setInterval(() => {
      if (document.visibilityState === 'hidden') {
        return;
      }
      void loadSoft().catch(() => {
        /* keep last good snapshot */
      });
    }, POLL_MS);
    return () => {
      cancelled = true;
      window.clearInterval(id);
    };
  }, [loadSoft]);

  // Range change only needs history (and a soft snapshot); avoid an extra AMI collect.
  useEffect(() => {
    if (rangeBoot.current) {
      rangeBoot.current = false;
      return;
    }
    setFilterBusy(true);
    void loadSoft()
      .catch(() => {
        /* ignore */
      })
      .finally(() => setFilterBusy(false));
  }, [range, loadSoft]);

  useEffect(() => {
    const id = deepTrunk.current;
    if (!id || !snapshot) {
      return;
    }
    const row = (snapshot.trunks?.items ?? []).find((t) => t.id === id);
    if (row) {
      setTrunkDetail({ id, title: row.name || id });
      setMonitorTab('trunks');
    }
    deepTrunk.current = null;
  }, [snapshot]);

  async function refresh(): Promise<void> {
    setBusy(true);
    setError(null);
    try {
      await loadForce();
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Refresh failed');
    } finally {
      setBusy(false);
    }
  }

  async function openRules() {
    setRulesOpen(true);
    const res = await api('GET', '/api/v1/endpointwatch/alert-settings');
    if (!res.ok) {
      setError('Could not load alert rules');
      return;
    }
    setSettings((res.data.settings as Settings | undefined) ?? {});
  }

  async function saveRules(ev: FormEvent) {
    ev.preventDefault();
    if (viewOnly || !settings) return;
    setSaving(true);
    try {
      const payload = { ...settings };
      const res = await api('PUT', '/api/v1/endpointwatch/alert-settings', { settings: payload });
      if (!res.ok) {
        setError('Could not save alert rules');
        return;
      }
      setSettings((res.data.settings as Settings | undefined) ?? payload);
      setRulesOpen(false);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Could not save alert rules');
    } finally {
      setSaving(false);
    }
  }

  function setSetting(key: string, value: unknown) {
    setSettings((prev) => (prev ? { ...prev, [key]: value } : { [key]: value }));
  }

  function updateChartHover(pt: HistoryPoint, clientX: number, clientY: number): void {
    const box = chartRef.current?.getBoundingClientRect();
    if (!box) {
      return;
    }
    setChartHover({
      point: pt,
      x: Math.min(box.width - 12, Math.max(12, clientX - box.left)),
      y: Math.max(8, clientY - box.top - 8),
    });
  }

  function onBarPointer(pt: HistoryPoint, e: ReactPointerEvent<HTMLDivElement>): void {
    updateChartHover(pt, e.clientX, e.clientY);
  }

  const endpoints = snapshot?.endpoints ?? [];
  const trunks = snapshot?.trunks?.items ?? [];
  const trunkOverall = snapshot?.trunks?.overall ?? {};
  const showTrunks = monitorTab === 'trunks';
  const chartSeries = showTrunks ? trunkHistory : history;
  const maxOnline = Math.max(1, ...history.map((h) => Number(h.online ?? 0)), Number(snapshot?.online ?? 0));
  const maxTrunk = Math.max(1, ...trunkHistory.map((h) => Number(h.current ?? 0)), Number(trunkOverall.current ?? 0));
  const trunkPeak = trunkHistory.reduce((m, p) => Math.max(m, Number(p.current ?? 0)), 0);

  return (
    <Page title={t('page.title')} lede={t('page.lede')}>
      <div className="ew-shell">
        {error ? <Alert tone="danger">{error}</Alert> : null}
        {!snapshot && !error ? <BootSplash embed /> : null}
        {snapshot?.maintenance?.active ? (
          <Alert tone="warning">{snapshot.maintenance.message || 'Maintenance — alerts muted'}</Alert>
        ) : null}

        {snapshot ? (
          <>
        <div className="ew-toolbar">
          <Button type="button" viewOk onClick={() => void refresh()} disabled={busy}>
            {busy ? t('action.refreshing') : t('action.refresh')}
          </Button>
          <Button type="button" variant="secondary" viewOk onClick={() => void openRules()}>
            {t('action.open_rules')}
          </Button>
          {snapshot.generated_at ? (
            <span className="ew-updated">
              {t(snapshot.cached ? 'updated.cached' : 'updated', { when: snapshot.generated_at })}
            </span>
          ) : null}
        </div>

        <Tabs
          aria-label={t('page.title')}
          tabs={[
            { id: 'endpoints', label: t('tab.monitor_endpoints'), badge: endpoints.length },
            { id: 'trunks', label: t('tab.monitor_trunks'), badge: trunks.length },
          ]}
          current={monitorTab}
          onChange={(id) => {
            setMonitorTab(id === 'trunks' ? 'trunks' : 'endpoints');
            setChartHover(null);
          }}
        />

        <div className="ew-kpis" aria-label="KPIs">
          {showTrunks ? (
            <>
              <div className="ew-kpi is-ok"><span className="ew-kpi-label">{t('kpi.trunk_now')}</span><strong>{trunkOverall.current ?? 0}</strong></div>
              <div className="ew-kpi"><span className="ew-kpi-label">{t('kpi.trunk_in')}</span><strong>{trunkOverall.inbound ?? 0}</strong></div>
              <div className="ew-kpi"><span className="ew-kpi-label">{t('kpi.trunk_out')}</span><strong>{trunkOverall.outbound ?? 0}</strong></div>
              <div className="ew-kpi is-warn"><span className="ew-kpi-label">{t('kpi.trunk_peak')}</span><strong>{trunkPeak}</strong></div>
              <div className="ew-kpi"><span className="ew-kpi-label">{t('kpi.trunks')}</span><strong>{trunks.length}</strong></div>
            </>
          ) : (
            <>
              <div className="ew-kpi"><span className="ew-kpi-label">{t('kpi.total')}</span><strong>{snapshot.total ?? '—'}</strong></div>
              <div className="ew-kpi is-ok"><span className="ew-kpi-label">{t('kpi.online')}</span><strong>{snapshot.online ?? '—'}</strong></div>
              <div className="ew-kpi is-bad"><span className="ew-kpi-label">{t('kpi.offline')}</span><strong>{snapshot.offline ?? '—'}</strong></div>
              <div className="ew-kpi is-warn"><span className="ew-kpi-label">{t('kpi.flapping')}</span><strong>{snapshot.flapping ?? '—'}</strong></div>
              <div className="ew-kpi is-warn"><span className="ew-kpi-label">{t('kpi.high_rtt')}</span><strong>{snapshot.high_rtt ?? '—'}</strong></div>
            </>
          )}
        </div>

        <Panel title={showTrunks ? t('section.trunk_call_history') : t('section.history')}>
          <div className="ew-range" role="group" aria-label={t('section.history')}>
            {(['24h', '7d', '30d'] as const).map((r) => (
              <button
                key={r}
                type="button"
                className={range === r ? 'is-active ax-view-ok' : 'ax-view-ok'}
                disabled={filterBusy}
                onClick={() => setRange(r)}
              >
                {t(`range.${r}`)}
              </button>
            ))}
            {filterBusy ? (
              <span className="ew-range-busy" role="status" aria-live="polite">
                <Spinner />
                {t('filter.applying')}
              </span>
            ) : null}
          </div>
          <div
            ref={chartRef}
            className={`ew-chart${filterBusy ? ' is-busy' : ''}`}
            role="img"
            aria-busy={filterBusy}
            aria-label={t('section.history')}
            onPointerLeave={() => setChartHover(null)}
          >
            {chartSeries.length === 0 ? (
              <p className="ew-muted">{showTrunks ? t('empty.no_trunk_traffic') : t('empty.loading')}</p>
            ) : (
              chartSeries.map((pt, i) => {
                const value = showTrunks ? Number(pt.current ?? 0) : Number(pt.online ?? 0);
                const max = showTrunks ? maxTrunk : maxOnline;
                const h = Math.max(4, Math.round((value / max) * 100));
                return (
                  <div
                    key={`${pt.sampled_at}-${i}`}
                    className="ew-bar"
                    style={{ height: `${h}%` }}
                    onPointerEnter={(e) => onBarPointer(pt, e)}
                    onPointerMove={(e) => onBarPointer(pt, e)}
                  />
                );
              })
            )}
            {chartHover ? (
              <div
                className="ew-chart-tip"
                style={{ left: chartHover.x, top: chartHover.y }}
                role="tooltip"
              >
                <div className="ew-chart-tip-when">{formatWhen(chartHover.point.sampled_at)}</div>
                {showTrunks ? (
                  <>
                    <div>{t('kpi.trunk_now')}: <strong>{chartHover.point.current ?? 0}</strong></div>
                    <div>{t('kpi.trunk_in')}: <strong>{chartHover.point.inbound ?? 0}</strong></div>
                    <div>{t('kpi.trunk_out')}: <strong>{chartHover.point.outbound ?? 0}</strong></div>
                  </>
                ) : (
                  <>
                    <div>{t('kpi.online')}: <strong>{chartHover.point.online ?? 0}</strong></div>
                    <div>{t('kpi.offline')}: <strong>{chartHover.point.offline ?? 0}</strong></div>
                    <div>{t('kpi.total')}: <strong>{chartHover.point.total ?? 0}</strong></div>
                    <div>{t('kpi.flapping')}: <strong>{chartHover.point.flapping ?? 0}</strong></div>
                    <div>{t('kpi.high_rtt')}: <strong>{chartHover.point.high_rtt ?? 0}</strong></div>
                  </>
                )}
              </div>
            ) : null}
            {filterBusy ? (
              <div className="ew-chart-busy" role="status" aria-live="polite">
                <Spinner />
                {t('filter.applying')}
              </div>
            ) : null}
          </div>
        </Panel>

        <div className="ew-monitor">
          <TabPanel id="endpoints" current={monitorTab} className="ew-monitor-panel">
            <Panel title={t('section.endpoints')}>
              {endpoints.length === 0 ? (
                <p className="ew-muted">{t('empty.no_endpoints')}</p>
              ) : (
                <div className="ew-table-scroll">
                  <table className="ew-table ew-table--endpoints">
                    <thead>
                      <tr>
                        <th className="ax-col-expand" />
                        <th>{t('col.extension')}</th>
                        <th>{t('col.device')}</th>
                        <th>{t('col.status')}</th>
                        <th>{t('col.instances')}</th>
                        <th>{t('col.rtt')}</th>
                        <th>{t('col.ip')}</th>
                        <th>{t('col.geo')}</th>
                        <th>{t('col.history')}</th>
                      </tr>
                    </thead>
                    <tbody>
                      {endpoints.map((ep) => {
                        const rowKey = ep.id || ep.extension_id || ep.number || '';
                        const instances = extensionInstances(ep);
                        const nestedContacts = instances.reduce((n, i) => n + (i.contact_items?.length ?? 0), 0);
                        const canExpand = instances.length > 1 || nestedContacts > 1;
                        const isOpen = expandedExt === rowKey;
                        const rh = ep.reg_history;
                        const histTitle = ep.number
                          ? `${ep.number}${ep.display_name ? ` · ${ep.display_name}` : ''}`
                          : (ep.label || ep.id || '—');
                        const contactCount = ep.contacts ?? instances.reduce((n, i) => n + (i.contacts ?? 0), 0);
                        const instanceCount = instances.length || (ep.device_count ?? 0);
                        const contactsLabel = ep.max_contacts != null
                          ? `${contactCount || (ep.status === 'online' ? 1 : 0)} / ${ep.max_contacts}`
                          : `${instanceCount}${contactCount > instanceCount ? ` · ${contactCount}` : ''}`;
                        const historyId = ep.extension_id || ep.id;
                        return (
                          <Fragment key={rowKey || histTitle}>
                            <tr className={isOpen ? 'is-open' : undefined}>
                              <td className="ax-col-expand">
                                {canExpand ? (
                                  <RowExpandButton
                                    open={isOpen}
                                    onClick={() => setExpandedExt(isOpen ? null : rowKey)}
                                    label={t('aria.toggle_instances')}
                                  />
                                ) : (
                                  <span className="ax-row-expand-spacer" />
                                )}
                              </td>
                              <td>
                                {ep.number || '—'}
                                {ep.display_name ? ` · ${ep.display_name}` : ''}
                              </td>
                              <td>
                                {ep.label || '—'}
                              </td>
                              <td><span className={`ew-status is-${ep.status || 'muted'}`}>{ep.status || '—'}</span></td>
                              <td>
                                <span className="ew-contacts-count">{contactsLabel}</span>
                                {!canExpand && ep.user_agent ? (
                                  <div className="ew-muted ew-contact-ua">{ep.user_agent}</div>
                                ) : null}
                              </td>
                              <td>{ep.rtt_ms != null ? `${ep.rtt_ms} ms` : '—'}</td>
                              <td><code>{formatIp(ep.device_ip, ep.network_ip)}</code></td>
                              <td><GeoCell geo={ep.geo} /></td>
                              <td>
                                {historyId ? (
                                  <div className="ew-reg-cell">
                                    {rh?.last_reg_at ? (
                                      <div className="ew-reg-cell-line">
                                        <span className="ew-reg-cell-label">{t('reg.cell.last')}</span>{' '}
                                        {rh.last_reg_at}
                                      </div>
                                    ) : (
                                      <div className="ew-reg-cell-line ew-muted">{t('reg.cell.none')}</div>
                                    )}
                                    {(rh?.last_network_ip || rh?.last_device_ip) ? (
                                      <div className="ew-reg-cell-line">
                                        <span className="ew-reg-cell-label">{t('reg.cell.ip')}</span>{' '}
                                        {rh.last_network_ip || rh.last_device_ip}
                                      </div>
                                    ) : null}
                                    {(rh?.drops_7d ?? 0) > 0 ? (
                                      <div className="ew-reg-cell-line ew-muted">
                                        {t('reg.cell.drops', { count: String(rh?.drops_7d ?? 0) })}
                                      </div>
                                    ) : null}
                                    <Button
                                      type="button"
                                      variant="secondary"
                                      onClick={() => setRegDetail({ id: historyId, title: histTitle })}
                                    >
                                      {t('reg.view_history')}
                                    </Button>
                                  </div>
                                ) : (
                                  <span className="ew-muted">—</span>
                                )}
                              </td>
                            </tr>
                            {isOpen ? (
                              <tr className="ew-instances-row">
                                <td colSpan={9}>
                                  <div className="ew-instances">
                                    <header>
                                      <strong>{t('instances.title')}</strong>
                                      <span className="ew-muted">
                                        {t('instances.subtitle', {
                                          count: String(instances.length),
                                          extension: ep.number || histTitle,
                                        })}
                                      </span>
                                    </header>
                                    {instances.length === 0 ? (
                                      <p className="ew-muted">{t('instances.empty')}</p>
                                    ) : (
                                      <table className="ew-table ew-table--instances">
                                        <thead>
                                          <tr>
                                            <th>{t('col.device')}</th>
                                            <th>{t('col.status')}</th>
                                            <th>{t('col.instances')}</th>
                                            <th>{t('col.rtt')}</th>
                                            <th>{t('col.ip')}</th>
                                            <th>{t('col.geo')}</th>
                                            <th>{t('col.ua')}</th>
                                          </tr>
                                        </thead>
                                        <tbody>
                                          {instances.map((inst, idx) => {
                                            const nested = inst.contact_items ?? [];
                                            const showNested = nested.length > 1;
                                            return (
                                              <Fragment key={inst.device_id || `${rowKey}-i-${idx}`}>
                                                <tr>
                                                  <td>
                                                    {inst.label || inst.type || t('col.instance_child')}
                                                    {inst.endpoint ? (
                                                      <div className="ew-muted ew-contact-ua"><code>{inst.endpoint}</code></div>
                                                    ) : null}
                                                  </td>
                                                  <td>
                                                    <span className={`ew-status is-${inst.status || 'muted'}`}>
                                                      {inst.status || '—'}
                                                    </span>
                                                  </td>
                                                  <td>
                                                    <span className="ew-contacts-count">
                                                      {inst.max_contacts != null
                                                        ? `${inst.contacts ?? 0} / ${inst.max_contacts}`
                                                        : String(inst.contacts ?? (nested.length || 0))}
                                                    </span>
                                                  </td>
                                                  <td>{inst.rtt_ms != null ? `${inst.rtt_ms} ms` : '—'}</td>
                                                  <td><code>{formatIp(inst.device_ip, inst.network_ip)}</code></td>
                                                  <td><GeoCell geo={inst.geo} /></td>
                                                  <td>
                                                    <span className="ew-contact-ua">{inst.user_agent || '—'}</span>
                                                  </td>
                                                </tr>
                                                {showNested
                                                  ? nested.map((ci, cidx) => {
                                                      const qs = (ci.qualify_status || '').toLowerCase();
                                                      let childStatus = ci.status || inst.status || 'online';
                                                      if (qs === 'unavail' || qs === 'unreachable') childStatus = 'offline';
                                                      return (
                                                        <tr
                                                          key={ci.contact_key || `${inst.device_id}-c-${cidx}`}
                                                          className="ew-row-contact"
                                                        >
                                                          <td>
                                                            <span className="ew-contact-indent">
                                                              {t('col.instance_child')} #{cidx + 1}
                                                            </span>
                                                          </td>
                                                          <td>
                                                            <span className={`ew-status is-${childStatus}`}>
                                                              {childStatus}
                                                            </span>
                                                          </td>
                                                          <td>—</td>
                                                          <td>{ci.rtt_ms != null ? `${ci.rtt_ms} ms` : '—'}</td>
                                                          <td><code>{formatIp(ci.device_ip, ci.network_ip)}</code></td>
                                                          <td><GeoCell geo={ci.geo} /></td>
                                                          <td>
                                                            <span className="ew-contact-ua">{ci.user_agent || '—'}</span>
                                                          </td>
                                                        </tr>
                                                      );
                                                    })
                                                  : null}
                                              </Fragment>
                                            );
                                          })}
                                        </tbody>
                                      </table>
                                    )}
                                  </div>
                                </td>
                              </tr>
                            ) : null}
                          </Fragment>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              )}
            </Panel>
          </TabPanel>

          <TabPanel id="trunks" current={monitorTab} className="ew-monitor-panel">
            <Panel title={t('section.trunks')}>
              {trunks.length === 0 ? (
                <p className="ew-muted">{t('empty.no_trunks')}</p>
              ) : (
                <div className="ew-table-scroll">
                  <table className="ew-table">
                    <thead>
                      <tr>
                        <th>{t('col.trunk')}</th>
                        <th>{t('col.status')}</th>
                        <th>{t('col.on_a_call')}</th>
                        <th>{t('col.in_out')}</th>
                        <th>{t('col.how_full')}</th>
                        <th>{t('col.rtt')}</th>
                        <th />
                      </tr>
                    </thead>
                    <tbody>
                      {trunks.map((tr) => (
                        <tr key={tr.id}>
                          <td>{tr.name || tr.id}{tr.direction ? ` (${tr.direction})` : ''}</td>
                          <td>
                            <span className={`ew-status ${trunkStatusClass(trunkStatusKey(tr))}`}>
                              {tr.sends_register
                                ? t(`trunk.reg.${trunkStatusKey(tr)}`)
                                : (tr.status || '—')}
                            </span>
                            {tr.sends_register && tr.reg_updated_at ? (
                              <span className="ew-status-sub">{formatWhen(tr.reg_updated_at)}</span>
                            ) : null}
                          </td>
                          <td>{tr.calls ?? 0}</td>
                          <td>{tr.inbound ?? 0} / {tr.outbound ?? 0}</td>
                          <td>{tr.utilization != null ? `${tr.utilization}%` : t('trunk.unlimited')}</td>
                          <td>{tr.rtt_ms != null ? `${tr.rtt_ms} ms` : '—'}</td>
                          <td>
                            {tr.id ? (
                              <button
                                type="button"
                                className="ew-link"
                                onClick={() => setTrunkDetail({ id: tr.id as string, title: tr.name || tr.id })}
                              >
                                {t('reg.view_history')}
                              </button>
                            ) : null}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </Panel>
          </TabPanel>
        </div>

        <p className="ew-geoip-credit">
          <a href="https://db-ip.com" target="_blank" rel="noopener noreferrer">
            {t('geoip.attribution')}
          </a>
          <span className="ew-geoip-credit-hint">{t('geoip.attribution_hint')}</span>
        </p>
          </>
        ) : null}
      </div>

      {rulesOpen ? (
        <Modal title={t('action.open_rules')} onClose={() => setRulesOpen(false)} size="lg">
          {settings ? (
            <form className="ew-rules-form" onSubmit={(e) => void saveRules(e)}>
              <Tabs
                tabs={RULE_TABS.map((tab) => ({ id: tab.id, label: t(tab.labelKey) }))}
                current={ruleTab}
                onChange={setRuleTab}
              />
              <div className="ew-modal-body">
                {ruleTab === 'thresholds' ? (
                  <Fields>
                    <Field name="alert_grace_period" label="Alert grace (seconds)">
                      <input type="number" value={Number(settings.alert_grace_period ?? 60)} onChange={(e) => setSetting('alert_grace_period', Number(e.target.value))} />
                    </Field>
                    <Field name="alert_cooldown_period" label="Cooldownoldown (seconds)">
                      <input type="number" value={Number(settings.alert_cooldown_period ?? 900)} onChange={(e) => setSetting('alert_cooldown_period', Number(e.target.value))} />
                    </Field>
                    <Field name="rtt_warn_ms" label="RTT warn (ms)">
                      <input type="number" value={Number(settings.rtt_warn_ms ?? 500)} onChange={(e) => setSetting('rtt_warn_ms', Number(e.target.value))} />
                    </Field>
                    <Field name="rtt_critical_ms" label="RTT critical (ms)">
                      <input type="number" value={Number(settings.rtt_critical_ms ?? 700)} onChange={(e) => setSetting('rtt_critical_ms', Number(e.target.value))} />
                    </Field>
                    <Field name="flap_window_minutes" label="Flap window (minutes)">
                      <input type="number" value={Number(settings.flap_window_minutes ?? 30)} onChange={(e) => setSetting('flap_window_minutes', Number(e.target.value))} />
                    </Field>
                    <Field name="flap_threshold" label="Flap threshold">
                      <input type="number" value={Number(settings.flap_threshold ?? 8)} onChange={(e) => setSetting('flap_threshold', Number(e.target.value))} />
                    </Field>
                  </Fields>
                ) : null}
                {ruleTab === 'endpoints' ? (
                  <Fields>
                    <Field name="reg_drop_enabled" label="Registration drop alerts">
                      <Toggle
                        checked={Boolean(settings.reg_drop_enabled)}
                        onChange={(next) => setSetting('reg_drop_enabled', next)}
                      />
                    </Field>
                    <Field name="reg_drop_percent" label="Drop percent">
                      <input type="number" value={Number(settings.reg_drop_percent ?? 20)} onChange={(e) => setSetting('reg_drop_percent', Number(e.target.value))} />
                    </Field>
                    <Field name="flap_alert_enabled" label="Flapping alerts">
                      <Toggle
                        checked={Boolean(settings.flap_alert_enabled)}
                        onChange={(next) => setSetting('flap_alert_enabled', next)}
                      />
                    </Field>
                  </Fields>
                ) : null}
                {ruleTab === 'trunks' ? (
                  <Fields>
                    <Field name="trunk_status_enabled" label="Trunk status alerts">
                      <Toggle
                        checked={Boolean(settings.trunk_status_enabled)}
                        onChange={(next) => setSetting('trunk_status_enabled', next)}
                      />
                    </Field>
                    <Field name="trunk_alert_down" label="Alert on trunk down">
                      <Toggle
                        checked={Boolean(settings.trunk_alert_down)}
                        onChange={(next) => setSetting('trunk_alert_down', next)}
                      />
                    </Field>
                    <Field name="trunk_alert_up" label="Alert on trunk up">
                      <Toggle
                        checked={Boolean(settings.trunk_alert_up)}
                        onChange={(next) => setSetting('trunk_alert_up', next)}
                      />
                    </Field>
                    <Field name="trunk_alert_degrade" label="Alert on trunk degrade">
                      <Toggle
                        checked={Boolean(settings.trunk_alert_degrade)}
                        onChange={(next) => setSetting('trunk_alert_degrade', next)}
                      />
                    </Field>
                    <Field name="call_spike_enabled" label="Call volume spike alerts">
                      <Toggle
                        checked={Boolean(settings.call_spike_enabled)}
                        onChange={(next) => setSetting('call_spike_enabled', next)}
                      />
                    </Field>
                    <Field name="trunk_util_enabled" label={t('label.trunk_util_enabled')} help={t('help.trunk_util_enabled')}>
                      <Toggle
                        checked={Boolean(settings.trunk_util_enabled)}
                        onChange={(next) => setSetting('trunk_util_enabled', next)}
                      />
                    </Field>
                    <Field name="trunk_util_warn" label={t('label.trunk_util_warn')}>
                      <input type="number" value={Number(settings.trunk_util_warn ?? 80)} onChange={(e) => setSetting('trunk_util_warn', Number(e.target.value))} />
                    </Field>
                  </Fields>
                ) : null}
                {ruleTab === 'maintenance' ? (
                  <Fields>
                    <Field name="maintenance_mode" label="Maintenance mode" help="Mute all alerts while maintenance is on.">
                      <Toggle
                        checked={Boolean(settings.maintenance_mode)}
                        onChange={(next) => setSetting('maintenance_mode', next)}
                      />
                    </Field>
                    <Field name="maintenance_schedule_enabled" label="Scheduled maintenance">
                      <Toggle
                        checked={Boolean(settings.maintenance_schedule_enabled)}
                        onChange={(next) => setSetting('maintenance_schedule_enabled', next)}
                      />
                    </Field>
                    <Field name="maintenance_start" label="Start (HH:MM)">
                      <input type="text" value={String(settings.maintenance_start ?? '22:00')} onChange={(e) => setSetting('maintenance_start', e.target.value)} />
                    </Field>
                    <Field name="maintenance_end" label="End (HH:MM)">
                      <input type="text" value={String(settings.maintenance_end ?? '06:00')} onChange={(e) => setSetting('maintenance_end', e.target.value)} />
                    </Field>
                  </Fields>
                ) : null}
              </div>
              <div className="ew-toolbar">
                <Button type="submit" disabled={saving || viewOnly}>{saving ? 'Saving…' : t('action.save_rules')}</Button>
              </div>
            </form>
          ) : (
            <p className="ew-muted">{t('empty.loading')}</p>
          )}
        </Modal>
      ) : null}
      {regDetail ? (
        <RegHistoryModal
          extensionId={regDetail.id}
          title={regDetail.title}
          onClose={() => setRegDetail(null)}
        />
      ) : null}
      {trunkDetail ? (
        <TrunkHistoryModal
          trunkId={trunkDetail.id}
          title={trunkDetail.title}
          onClose={() => setTrunkDetail(null)}
        />
      ) : null}
    </Page>
  );
}
