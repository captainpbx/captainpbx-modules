import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  BootSplash,
  Button,
  CellSub,
  CellTitle,
  Chart,
  DataTable,
  Field,
  Fields,
  Legend,
  Metric,
  Modal,
  Page,
  RangeBar,
  ReportCard,
  ReportFrame,
  RowExpandButton,
  Tabs,
  Toggle,
  useViewOnly,
  type ChartSeries,
} from '@captaincore/ui';
import { chartTime, GeoCell, GeoCredit, type GeoInfo } from './geoDisplay';
import { RegHistoryModal } from './RegHistoryModal';
import { TrunkChart, TrunkHistoryModal } from './TrunkHistoryModal';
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

function formatWhen(raw?: string): string {
  if (!raw) return '—';
  const d = new Date(raw.includes('T') ? raw : raw.replace(' ', 'T'));
  if (Number.isNaN(d.getTime())) return raw;
  return d.toLocaleString(undefined, {
    day: 'numeric',
    month: 'short',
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

type Settings = Record<string, unknown>;

const RULE_TABS = [
  { id: 'thresholds', labelKey: 'tab.thresholds' },
  { id: 'endpoints', labelKey: 'tab.endpoints' },
  { id: 'trunks', labelKey: 'tab.trunks' },
  { id: 'maintenance', labelKey: 'tab.maintenance' },
] as const;

type Range = '24h' | '7d' | '30d';
const RANGES: Range[] = ['24h', '7d', '30d'];

type Rule = [name: string, kind: 'number' | 'switch' | 'time', start?: number | string];
const RULES: Record<string, Rule[]> = {
  thresholds: [
    ['alert_grace_period', 'number', 60],
    ['alert_cooldown_period', 'number', 900],
    ['rtt_warn_ms', 'number', 500],
    ['rtt_critical_ms', 'number', 700],
    ['flap_window_minutes', 'number', 30],
    ['flap_threshold', 'number', 8],
  ],
  endpoints: [
    ['reg_drop_enabled', 'switch'],
    ['reg_drop_percent', 'number', 20],
    ['flap_alert_enabled', 'switch'],
  ],
  trunks: [
    ['trunk_status_enabled', 'switch'],
    ['trunk_alert_down', 'switch'],
    ['trunk_alert_up', 'switch'],
    ['trunk_alert_degrade', 'switch'],
    ['call_spike_enabled', 'switch'],
    ['trunk_util_enabled', 'switch'],
    ['trunk_util_warn', 'number', 80],
  ],
  maintenance: [
    ['maintenance_mode', 'switch'],
    ['maintenance_schedule_enabled', 'switch'],
    ['maintenance_start', 'time', '22:00'],
    ['maintenance_end', 'time', '06:00'],
  ],
};
const UNITS: Record<string, string> = {
  alert_grace_period: 'seconds',
  alert_cooldown_period: 'seconds',
  rtt_warn_ms: 'ms',
  rtt_critical_ms: 'ms',
  flap_window_minutes: 'minutes',
};

type Translate = ReturnType<typeof useT>;

const ms = (n?: number | null): string => (n != null ? `${n} ms` : '—');
const endpointKey = (row: EndpointRow): string => row.id || row.extension_id || row.number || '';

/** A known word in the page language, or the word itself when the server sends a new one. */
function word(t: Translate, group: 'status' | 'direction', value?: string | null): string {
  if (!value) {
    return '—';
  }
  const key = `${group}.${value}`;
  const text = t(key);
  return text === key || text.endsWith(key) ? value : text;
}

function contactCount(row: EndpointRow): number {
  return extensionInstances(row).reduce((n, i) => n + (i.contact_items?.length ?? 0), 0);
}

function canExpand(row: EndpointRow): boolean {
  return extensionInstances(row).length > 1 || contactCount(row) > 1;
}

function contactsLabel(row: EndpointRow): string {
  const devices = extensionInstances(row);
  const contacts = row.contacts ?? devices.reduce((n, i) => n + (i.contacts ?? 0), 0);
  const count = devices.length || (row.device_count ?? 0);
  if (row.max_contacts != null) {
    return `${contacts || (row.status === 'online' ? 1 : 0)} / ${row.max_contacts}`;
  }
  return `${count}${contacts > count ? ` (${contacts})` : ''}`;
}

function Status({ status, label }: { status?: string; label: string }) {
  const tone =
    status === 'online' || status === 'registered'
      ? 'is-ok'
      : status === 'trying' || status === 'flapping' || status === 'degraded'
        ? 'is-warn'
        : status === 'rejected'
          ? 'is-bad'
          : 'is-off';
  return <span className={`ax-status ${tone}`}>{label}</span>;
}

function series(points: HistoryPoint[], field: 'online' | 'offline' | 'total' | 'flapping' | 'high_rtt' | 'current' | 'inbound' | 'outbound') {
  return Object.fromEntries(points.map((p) => [chartTime(p.sampled_at), Number(p[field] ?? 0)]));
}

function OnlineChart({ points }: { points: HistoryPoint[] }) {
  const t = useT('endpointwatch');
  const drawn: ChartSeries[] = [
    { key: 'online', label: t('kpi.online'), tone: 'a', values: series(points, 'online') },
    { key: 'offline', label: t('kpi.offline'), tone: 'off', values: series(points, 'offline') },
  ];
  if (points.length === 0) {
    return <p className="ax-muted">{t('empty.no_history')}</p>;
  }
  return (
    <>
      <Legend items={drawn} />
      <Chart
        label={t('section.history')}
        days={points.map((p) => chartTime(p.sampled_at))}
        series={drawn}
        also={[
          { key: 'total', label: t('kpi.total'), tone: 'off', values: series(points, 'total') },
          { key: 'flapping', label: t('kpi.flapping'), tone: 'warn', values: series(points, 'flapping') },
          { key: 'high_rtt', label: t('kpi.high_rtt'), tone: 'warn', values: series(points, 'high_rtt') },
        ]}
      />
    </>
  );
}

/** Every device of one extension, and each contact when a device has several. */
function Devices({ row }: { row: EndpointRow }) {
  const t = useT('endpointwatch');
  const devices = extensionInstances(row);
  if (devices.length === 0) {
    return <p className="ax-muted">{t('instances.empty')}</p>;
  }
  type Line = { key: string; name: string; sub?: string; status?: string; contacts: string; from: InstanceRow | ContactItem };
  const lines: Line[] = devices.flatMap((inst, i) => {
    const items = inst.contact_items ?? [];
    const head: Line = {
      key: inst.device_id || String(i),
      name: inst.label || inst.type || t('col.device'),
      sub: inst.endpoint,
      status: inst.status,
      contacts: inst.max_contacts != null ? `${inst.contacts ?? 0} / ${inst.max_contacts}` : String(inst.contacts ?? items.length),
      from: inst,
    };
    const below = items.length > 1 ? items : [];
    return [
      head,
      ...below.map((ci, n): Line => {
        const check = (ci.qualify_status || '').toLowerCase();
        return {
          key: ci.contact_key || `${head.key}-${n}`,
          name: `${t('col.instance_child')} #${n + 1}`,
          status: check === 'unavail' || check === 'unreachable' ? 'offline' : ci.status || inst.status || 'online',
          contacts: '—',
          from: ci,
        };
      }),
    ];
  });
  return (
    <DataTable
      title={t('instances.title')}
      label={t('instances.title')}
      rows={lines}
      rowKey={(line) => line.key}
      columns={[
        {
          key: 'device',
          label: t('col.device'),
          render: (line) => (
            <>
              <CellTitle>{line.name}</CellTitle>
              {line.sub ? <CellSub>{line.sub}</CellSub> : null}
            </>
          ),
        },
        { key: 'status', label: t('col.status'), render: (line) => <Status status={line.status} label={word(t, 'status', line.status)} /> },
        { key: 'contacts', label: t('col.instances'), render: (line) => line.contacts },
        { key: 'rtt', label: t('col.rtt'), align: 'end', render: (line) => ms(line.from.rtt_ms) },
        { key: 'ip', label: t('col.ip'), render: (line) => formatIp(line.from.device_ip, line.from.network_ip) },
        { key: 'geo', label: t('col.geo'), render: (line) => <GeoCell geo={line.from.geo} /> },
        { key: 'ua', label: t('col.ua'), render: (line) => line.from.user_agent || '—' },
      ]}
    />
  );
}

export function EndpointWatchPage() {
  const t = useT('endpointwatch');
  const viewOnly = useViewOnly();
  const [snapshot, setSnapshot] = useState<Snapshot | null>(null);
  const [history, setHistory] = useState<HistoryPoint[]>([]);
  const [trunkHistory, setTrunkHistory] = useState<HistoryPoint[]>([]);
  const [range, setRange] = useState<Range>('24h');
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
      setError(detail !== '' ? detail : t('error.load'));
      return;
    }
    applyPayload(
      (snapRes.data.snapshot as Snapshot | undefined) ?? null,
      (histRes.data.history as HistoryPoint[] | undefined) ?? [],
      (histRes.data.trunks as HistoryPoint[] | undefined) ?? [],
    );
  }, [applyPayload, t]);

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
    setError(detail !== '' ? detail : t('error.refresh'));
    await loadSoft();
  }, [applyPayload, loadSoft, t]);

  useEffect(() => {
    let cancelled = false;
    void (async () => {
      try {
        await loadSoft();
      } catch (e) {
        if (!cancelled) {
          setError(e instanceof Error ? e.message : t('error.load'));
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
  }, [loadSoft, t]);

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
      setError(e instanceof Error ? e.message : t('error.refresh'));
    } finally {
      setBusy(false);
    }
  }

  async function openRules() {
    setRulesOpen(true);
    const res = await api('GET', '/api/v1/endpointwatch/alert-settings');
    if (!res.ok) {
      setError(t('error.rules_load'));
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
        setError(t('error.rules_save'));
        return;
      }
      setSettings((res.data.settings as Settings | undefined) ?? payload);
      setRulesOpen(false);
    } catch (e) {
      setError(e instanceof Error ? e.message : t('error.rules_save'));
    } finally {
      setSaving(false);
    }
  }

  function setSetting(key: string, value: unknown) {
    setSettings((prev) => (prev ? { ...prev, [key]: value } : { [key]: value }));
  }

  const endpoints = snapshot?.endpoints ?? [];
  const trunks = snapshot?.trunks?.items ?? [];
  const trunkOverall = snapshot?.trunks?.overall ?? {};
  const showTrunks = monitorTab === 'trunks';
  const trunkPeak = trunkHistory.reduce((m, p) => Math.max(m, Number(p.current ?? 0)), 0);

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      meta={
        snapshot?.generated_at ? (
          <small>{t(snapshot.cached ? 'updated.cached' : 'updated', { when: formatWhen(snapshot.generated_at) })}</small>
        ) : null
      }
      actions={
        <>
          <Button variant="secondary" viewOk onClick={() => void openRules()}>
            {t('action.open_rules')}
          </Button>
          <Button variant="secondary" viewOk busy={busy} onClick={() => void refresh()}>
            {busy ? t('action.refreshing') : t('action.refresh')}
          </Button>
        </>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {!snapshot && !error ? <BootSplash embed /> : null}
      {snapshot?.maintenance?.active ? (
        <Alert tone="warning">{snapshot.maintenance.message || t('maintenance.active')}</Alert>
      ) : null}
      {snapshot ? (
        <>
          <Tabs
            aria-label={t('page.title')}
            tabs={[
              { id: 'endpoints', label: t('tab.monitor_endpoints'), badge: endpoints.length },
              { id: 'trunks', label: t('tab.monitor_trunks'), badge: trunks.length },
            ]}
            current={monitorTab}
            onChange={(id) => setMonitorTab(id === 'trunks' ? 'trunks' : 'endpoints')}
          />
          <ReportFrame
            busy={filterBusy}
            metrics={
              showTrunks ? (
                <>
                  <Metric label={t('kpi.trunk_now')} value={trunkOverall.current ?? 0} />
                  <Metric label={t('kpi.trunk_in')} value={trunkOverall.inbound ?? 0} />
                  <Metric label={t('kpi.trunk_out')} value={trunkOverall.outbound ?? 0} />
                  <Metric label={t('kpi.trunk_peak')} value={trunkPeak} />
                  <Metric label={t('kpi.trunks')} value={trunks.length} />
                </>
              ) : (
                <>
                  <Metric label={t('kpi.total')} value={snapshot.total ?? '—'} />
                  <Metric label={t('kpi.online')} value={snapshot.online ?? '—'} />
                  <Metric label={t('kpi.offline')} value={snapshot.offline ?? '—'} tone={(snapshot.offline ?? 0) > 0 ? 'danger' : 'neutral'} />
                  <Metric
                    label={t('kpi.flapping')}
                    help={t('kpi.help.flapping')}
                    value={snapshot.flapping ?? '—'}
                    tone={(snapshot.flapping ?? 0) > 0 ? 'warning' : 'neutral'}
                  />
                  <Metric
                    label={t('kpi.high_rtt')}
                    help={t('kpi.help.high_rtt')}
                    value={snapshot.high_rtt ?? '—'}
                    tone={(snapshot.high_rtt ?? 0) > 0 ? 'warning' : 'neutral'}
                  />
                </>
              )
            }
            picture={
              <ReportCard
                wide
                title={showTrunks ? t('section.trunk_call_history') : t('section.history')}
                action={
                  <RangeBar
                    presets={RANGES.map((key) => ({ key, label: t(`range.${key}`) }))}
                    value={range}
                    onPick={(key) => setRange(key as Range)}
                  />
                }
              >
                {showTrunks ? <TrunkChart points={trunkHistory} /> : <OnlineChart points={history} />}
              </ReportCard>
            }
          >
            {showTrunks ? (
              <DataTable
                label={t('section.trunks')}
                rows={trunks}
                rowKey={(tr) => String(tr.id ?? tr.name)}
                onRow={(tr) => tr.id && setTrunkDetail({ id: tr.id, title: tr.name || tr.id })}
                empty={<p>{t('empty.no_trunks')}</p>}
                columns={[
                  {
                    key: 'trunk',
                    label: t('col.trunk'),
                    render: (tr) => (
                      <>
                        <CellTitle>{tr.name || tr.id}</CellTitle>
                        {tr.direction ? <CellSub>{word(t, 'direction', tr.direction)}</CellSub> : null}
                      </>
                    ),
                  },
                  {
                    key: 'status',
                    label: t('col.status'),
                    render: (tr) => (
                      <>
                        <Status
                          status={trunkStatusKey(tr)}
                          label={tr.sends_register ? t(`trunk.reg.${trunkStatusKey(tr)}`) : word(t, 'status', tr.status)}
                        />
                        {tr.sends_register && tr.reg_updated_at ? <CellSub>{formatWhen(tr.reg_updated_at)}</CellSub> : null}
                      </>
                    ),
                  },
                  { key: 'calls', label: t('col.on_a_call'), align: 'end', render: (tr) => tr.calls ?? 0 },
                  { key: 'inout', label: t('col.in_out'), align: 'end', render: (tr) => `${tr.inbound ?? 0} / ${tr.outbound ?? 0}` },
                  {
                    key: 'full',
                    label: t('col.how_full'),
                    align: 'end',
                    render: (tr) => (tr.utilization != null ? `${Math.round(tr.utilization)}%` : t('trunk.unlimited')),
                  },
                  { key: 'rtt', label: t('col.rtt'), help: t('col.help.rtt'), align: 'end', render: (tr) => ms(tr.rtt_ms) },
                  {
                    key: 'history',
                    label: t('col.history'),
                    hideLabel: true,
                    align: 'end',
                    render: (tr) =>
                      tr.id ? (
                        <Button variant="ghost" viewOk onClick={() => setTrunkDetail({ id: tr.id as string, title: tr.name || (tr.id as string) })}>
                          {t('reg.view_history')}
                        </Button>
                      ) : null,
                  },
                ]}
              />
            ) : (
              <DataTable
                label={t('section.endpoints')}
                rows={endpoints}
                rowKey={endpointKey}
                empty={<p>{t('empty.no_endpoints')}</p>}
                detail={(ep) => (expandedExt === endpointKey(ep) ? <Devices row={ep} /> : null)}
                columns={[
                  {
                    key: 'expand',
                    label: t('aria.toggle_instances'),
                    hideLabel: true,
                    className: 'ax-col-expand',
                    render: (ep) => {
                      const key = endpointKey(ep);
                      return canExpand(ep) ? (
                        <RowExpandButton
                          open={expandedExt === key}
                          onClick={() => setExpandedExt(expandedExt === key ? null : key)}
                          label={t('aria.toggle_instances')}
                        />
                      ) : (
                        <span className="ax-row-expand-spacer" />
                      );
                    },
                  },
                  {
                    key: 'extension',
                    label: t('col.extension'),
                    render: (ep) => (
                      <>
                        <CellTitle>{[ep.number, ep.display_name].filter(Boolean).join(' ') || '—'}</CellTitle>
                        {ep.label ? <CellSub>{ep.label}</CellSub> : null}
                      </>
                    ),
                  },
                  { key: 'status', label: t('col.status'), render: (ep) => <Status status={ep.status} label={word(t, 'status', ep.status)} /> },
                  {
                    key: 'devices',
                    label: t('col.instances'),
                    render: (ep) => (
                      <>
                        {contactsLabel(ep)}
                        {!canExpand(ep) && ep.user_agent ? <CellSub>{ep.user_agent}</CellSub> : null}
                      </>
                    ),
                  },
                  { key: 'rtt', label: t('col.rtt'), help: t('col.help.rtt'), align: 'end', render: (ep) => ms(ep.rtt_ms) },
                  { key: 'ip', label: t('col.ip'), render: (ep) => formatIp(ep.device_ip, ep.network_ip) },
                  { key: 'geo', label: t('col.geo'), render: (ep) => <GeoCell geo={ep.geo} /> },
                  {
                    key: 'history',
                    label: t('reg.cell.last'),
                    render: (ep) => {
                      const past = ep.reg_history;
                      const id = ep.extension_id || ep.id;
                      const ip = past?.last_network_ip || past?.last_device_ip;
                      if (!id) {
                        return '—';
                      }
                      return (
                        <>
                          {past?.last_reg_at ? formatWhen(past.last_reg_at) : t('reg.cell.none')}
                          {ip || (past?.drops_7d ?? 0) > 0 ? (
                            <CellSub>
                              {[ip, (past?.drops_7d ?? 0) > 0 ? t('reg.cell.drops', { count: String(past?.drops_7d) }) : '']
                                .filter(Boolean)
                                .join(', ')}
                            </CellSub>
                          ) : null}
                        </>
                      );
                    },
                  },
                  {
                    key: 'open',
                    label: t('col.history'),
                    hideLabel: true,
                    align: 'end',
                    render: (ep) => {
                      const id = ep.extension_id || ep.id;
                      return id ? (
                        <Button
                          variant="ghost"
                          viewOk
                          onClick={() => setRegDetail({ id, title: [ep.number, ep.display_name].filter(Boolean).join(' · ') || ep.label || id })}
                        >
                          {t('reg.view_history')}
                        </Button>
                      ) : null;
                    },
                  },
                ]}
              />
            )}
          </ReportFrame>
          <GeoCredit />
        </>
      ) : null}

      {rulesOpen ? (
        <Modal
          title={t('action.open_rules')}
          hint={t('rules.hint')}
          size="lg"
          onClose={() => setRulesOpen(false)}
          footer={
            <>
              <Button variant="secondary" viewOk onClick={() => setRulesOpen(false)}>
                {t('action.cancel')}
              </Button>
              <Button type="submit" variant="primary" form="ew-rules" busy={saving} disabled={!settings || viewOnly}>
                {t('action.save_rules')}
              </Button>
            </>
          }
        >
          {settings ? (
            <form id="ew-rules" onSubmit={(e) => void saveRules(e)}>
              <Tabs
                tabs={RULE_TABS.map((tab) => ({ id: tab.id, label: t(tab.labelKey) }))}
                current={ruleTab}
                onChange={setRuleTab}
              />
              <Fields>
                {(RULES[ruleTab] ?? []).map(([name, kind, start]) => (
                  <Field key={name} name={name} label={t(`label.${name}`) + (UNITS[name] ? ` (${t(`unit.${UNITS[name]}`)})` : '')} help={t(`help.${name}`)}>
                    {kind === 'switch' ? (
                      <Toggle checked={Boolean(settings[name])} onChange={(next) => setSetting(name, next)} />
                    ) : kind === 'number' ? (
                      <input type="number" value={Number(settings[name] ?? start)} onChange={(e) => setSetting(name, Number(e.target.value))} />
                    ) : (
                      <input type="time" value={String(settings[name] ?? start)} onChange={(e) => setSetting(name, e.target.value)} />
                    )}
                  </Field>
                ))}
              </Fields>
            </form>
          ) : (
            <p className="ax-muted">{t('empty.loading')}</p>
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
