import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { api, axFetch } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  AudioPlayer,
  DataTable,
  FilterBar,
  FilterInput,
  FilterSelect,
  Metric,
  RangeBar,
  ReportFrame,
  SearchBox,
  type DataColumn,
  TranscriptPanel,
  Button,
  Confirm,
  EmptyState,
  Field,
  Fields,
  Page,
  Table,
  Tabs,
  Toggle,
  useToast,
  usePageLoading,
} from '@captaincore/ui';
import { recordingPlayLabelKey, recordingPlayable } from './recordingPlayable';
import './recordings.css';

export const routePath = '/recordings';

type ReportRow = {
  linkedid: string;
  start_at: string | null;
  source: string;
  destination: string;
  direction: string;
  did: string | null;
  disposition: string;
  billsec: number;
  bytes: number;
  status: string;
  location: string;
  transcript_status: string;
  playable?: boolean;
  stream_url: string;
  download_url: string;
};

type Settings = {
  discard_empty: boolean;
  min_bytes: number;
  retain_count: number;
  retain_unit: string;
  archive_tar: boolean;
  tar_keep: number;
  notice: string;
  notice_prompt_id: string | null;
  split_channels: boolean;
  retain_days: number;
  master: string;
};

type TarRow = {
  id: string;
  filename: string;
  bytes: number;
  recording_count: number;
  created_at: string | null;
};

type Prompt = { id: string; name: string };

type PresetKey = 'today' | 'yesterday' | '7d' | '30d' | 'month';

type Filters = {
  from: string;
  to: string;
  q: string;
  direction: string;
  min_seconds: string;
};

type MixRow = { key: string; recordings: number; bytes?: number };

type Summary = {
  cached: boolean;
  cache_ttl: number;
  grain: string;
  storage: {
    files: number;
    ready: number;
    empty: number;
    discarded: number;
    missing: number;
    bytes_ready: number;
    bytes_local: number;
    bytes_cloud: number;
  };
  window: {
    recordings: number;
    bytes: number;
    talk_seconds: number;
    inbound: number;
    outbound: number;
    internal: number;
    unknown: number;
  };
  direction: MixRow[];
  location: MixRow[];
};

const PRESETS: Array<{ key: PresetKey; labelKey: string }> = [
  { key: 'today', labelKey: 'preset.today' },
  { key: 'yesterday', labelKey: 'preset.yesterday' },
  { key: '7d', labelKey: 'preset.7d' },
  { key: '30d', labelKey: 'preset.30d' },
  { key: 'month', labelKey: 'preset.month' },
];

const emptySettings = (): Settings => ({
  discard_empty: true,
  min_bytes: 1024,
  retain_count: 90,
  retain_unit: 'days',
  archive_tar: false,
  tar_keep: 12,
  notice: 'off',
  notice_prompt_id: null,
  split_channels: false,
  retain_days: 90,
  master: 'follow',
});

const emptySummary = (): Summary => ({
  cached: false,
  cache_ttl: 90,
  grain: 'day',
  storage: {
    files: 0,
    ready: 0,
    empty: 0,
    discarded: 0,
    missing: 0,
    bytes_ready: 0,
    bytes_local: 0,
    bytes_cloud: 0,
  },
  window: {
    recordings: 0,
    bytes: 0,
    talk_seconds: 0,
    inbound: 0,
    outbound: 0,
    internal: 0,
    unknown: 0,
  },
  direction: [],
  location: [],
});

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

function defaultFilters(): Filters {
  const range = presetRange('7d');
  return {
    from: range.from,
    to: range.to,
    q: '',
    direction: '',
    min_seconds: '',
  };
}

function toApiTs(local: string): string {
  if (!local) return '';
  const d = new Date(local);
  if (Number.isNaN(d.getTime())) return '';
  return d.toISOString().slice(0, 19).replace('T', ' ');
}

function filterParams(f: Filters, extra?: Record<string, string>): string {
  const p = new URLSearchParams();
  const from = toApiTs(f.from);
  const to = toApiTs(f.to);
  if (from) p.set('from', from);
  if (to) p.set('to', to);
  if (f.q) p.set('q', f.q);
  if (f.direction) p.set('direction', f.direction);
  if (f.min_seconds) p.set('min_seconds', f.min_seconds);
  if (extra) {
    Object.entries(extra).forEach(([k, v]) => p.set(k, v));
  }
  return p.toString();
}

function fmtBytes(n: number): string {
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${Math.round(n / 1024)} KB`;
  if (n < 1024 * 1024 * 1024) return `${(n / (1024 * 1024)).toFixed(1)} MB`;
  return `${(n / (1024 * 1024 * 1024)).toFixed(1)} GB`;
}

type SortKey = 'when' | 'len' | 'size';

function fmtWhen(iso: string | null): string {
  if (!iso) return '—';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  return d.toLocaleString(undefined, {
    month: 'short',
    day: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

function fmtSec(s: number): string {
  const m = Math.floor(Math.max(0, s) / 60);
  return `${m}:${String(Math.max(0, s) % 60).padStart(2, '0')}`;
}

async function saveBlob(url: string, name: string): Promise<void> {
  const res = await axFetch(url);
  if (!res.ok) throw new Error('download_failed');
  const blob = await res.blob();
  const href = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = href;
  a.download = name;
  a.click();
  URL.revokeObjectURL(href);
}

export function RecordingsPage() {
  const t = useT('recordings');
  const toast = useToast();
  const [tab, setTab] = useState('report');
  const [canAdmin, setCanAdmin] = useState(false);
  const [error, setError] = useState('');
  const [applied, setApplied] = useState<Filters>(defaultFilters);
  const [preset, setPreset] = useState<PresetKey | ''>('7d');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(25);
  const [sort, setSort] = useState<SortKey>('when');
  const [dir, setDir] = useState<'asc' | 'desc'>('desc');
  const [report, setReport] = useState<{ items: ReportRow[]; total: number | null; page_count: number | null; has_more: boolean }>({
    items: [],
    total: 0,
    page_count: 1,
    has_more: false,
  });
  const [summary, setSummary] = useState<Summary>(emptySummary);
  const [picked, setPicked] = useState<string[]>([]);
  const [pendingIds, setPendingIds] = useState<string[] | null>(null);
  const [pendingTar, setPendingTar] = useState<TarRow | null>(null);
  const [settings, setSettings] = useState<Settings>(emptySettings);
  const [tars, setTars] = useState<TarRow[]>([]);
  const [prompts, setPrompts] = useState<Prompt[]>([]);
  const [loading, finishLoading] = usePageLoading();
  const [busy, setBusy] = useState(false);

  const loadReport = useCallback(async (filters: Filters, pageNum: number): Promise<void> => {
    const qs = filterParams(filters, { page: String(pageNum), per_page: String(perPage), sort, dir });
    const res = await api('GET', `/api/v1/recordings?${qs}`);
    if (!res.ok) {
      throw new Error(String(res.data.message ?? res.data.error ?? 'load_failed'));
    }
    setReport({
      items: (res.data.items as ReportRow[]) ?? [],
      total: (res.data.total as number | null) ?? null,
      page_count: (res.data.page_count as number | null) ?? null,
      has_more: Boolean(res.data.has_more),
    });
    setPicked([]);
  }, [perPage, sort, dir]);

  const loadSummary = useCallback(async (filters: Filters): Promise<void> => {
    const qs = filterParams({ ...filters, direction: '' });
    const res = await api('GET', `/api/v1/recordings/summary?${qs}`);
    if (!res.ok) {
      throw new Error(String(res.data.message ?? res.data.error ?? 'load_failed'));
    }
    setSummary({
      ...emptySummary(),
      ...(res.data as Summary),
      storage: { ...emptySummary().storage, ...((res.data.storage as Summary['storage']) ?? {}) },
      window: { ...emptySummary().window, ...((res.data.window as Summary['window']) ?? {}) },
    });
  }, []);

  const loadSettings = useCallback(async (): Promise<void> => {
    try {
      const res = await api('GET', '/api/v1/recordings/settings');
      if (!res.ok) {
        setCanAdmin(false);
        return;
      }
      setSettings({ ...emptySettings(), ...((res.data.settings as Settings) ?? {}) });
      setTars((res.data.tars as TarRow[]) ?? []);
      setCanAdmin(true);
    } catch {
      setCanAdmin(false);
    }
  }, []);

  useEffect(() => {
    (async () => {
      try {
        await loadSettings();
        try {
          const p = await api('GET', '/api/v1/prompts');
          if (p.ok) {
            setPrompts((p.data.prompts as Prompt[]) ?? []);
          }
        } catch {
          setPrompts([]);
        }
      } catch (err) {
        setError(err instanceof Error ? err.message : 'load_failed');
      }
    })();
  }, [loadSettings]);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      setBusy(true);
      try {
        await loadSummary(applied);
        if (!cancelled) setError('');
      } catch (err) {
        if (!cancelled) setError(err instanceof Error ? err.message : 'load_failed');
      } finally {
        if (!cancelled) {
          setBusy(false);
          finishLoading();
        }
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [applied, loadSummary, finishLoading]);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        await loadReport(applied, page);
      } catch (err) {
        if (!cancelled) setError(err instanceof Error ? err.message : 'load_failed');
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [applied, page, loadReport]);

  function applyFilters(next?: Partial<Filters>, nextPreset: PresetKey | '' = ''): void {
    const merged = { ...applied, ...next };
    setApplied(merged);
    setPreset(nextPreset);
    setPage(1);
    setError('');
  }

  function applyPreset(key: PresetKey): void {
    applyFilters(presetRange(key), key);
  }

  function applyDirection(next: 'inbound' | 'outbound' | 'internal'): void {
    applyFilters({ direction: applied.direction === next ? '' : next }, preset);
  }

  async function reloadAll(): Promise<void> {
    setBusy(true);
    try {
      await Promise.all([loadReport(applied, page), loadSummary(applied)]);
    } finally {
      setBusy(false);
    }
  }

  async function saveArchive(e: FormEvent): Promise<void> {
    e.preventDefault();
    setError('');
    try {
      const res = await api('PUT', '/api/v1/recordings/settings', settings as unknown as Record<string, unknown>);
      if (!res.ok) {
        throw new Error(String(res.data.message ?? 'save_failed'));
      }
      setSettings({ ...emptySettings(), ...((res.data.settings as Settings) ?? settings) });
      toast.success(t('toast.settings_saved'));
    } catch (err) {
      setError(err instanceof Error ? err.message : 'save_failed');
    }
  }

  async function archiveNow(): Promise<void> {
    try {
      const res = await api('POST', '/api/v1/recordings/tars/archive', {});
      if (!res.ok) {
        throw new Error(String(res.data.message ?? 'archive_failed'));
      }
      setTars((res.data.tars as TarRow[]) ?? tars);
      toast.success(t('toast.archived', { n: String(res.data.archived ?? 0) }));
      await reloadAll();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'archive_failed');
    }
  }

  async function confirmTarDelete(): Promise<void> {
    const row = pendingTar;
    setPendingTar(null);
    if (!row) return;
    try {
      const res = await api('DELETE', `/api/v1/recordings/tars/${encodeURIComponent(row.id)}`, {});
      if (!res.ok) {
        throw new Error(String(res.data.message ?? 'delete_failed'));
      }
      setTars((prev) => prev.filter((x) => x.id !== row.id));
      toast.success(t('toast.tar_deleted'));
    } catch (err) {
      setError(err instanceof Error ? err.message : 'delete_failed');
    }
  }

  async function scanNow(): Promise<void> {
    try {
      const res = await api('POST', '/api/v1/recordings/index', {});
      if (!res.ok) {
        throw new Error(String(res.data.message ?? 'index_failed'));
      }
      toast.success(t('toast.indexed', { n: String(res.data.indexed ?? 0), d: String(res.data.discarded ?? 0) }));
      await reloadAll();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'index_failed');
    }
  }

  async function confirmDelete(ids: string[]): Promise<void> {
    if (ids.length === 0) return;
    try {
      const res = await api('DELETE', '/api/v1/recordings', { linkedids: ids });
      if (!res.ok) {
        throw new Error(String(res.data.message ?? 'delete_failed'));
      }
      toast.success(t('toast.deleted'));
      await reloadAll();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'delete_failed');
    }
  }

  async function downloadRow(url: string, name: string): Promise<void> {
    try {
      await saveBlob(url, name);
      toast.success(t('toast.downloaded'));
    } catch {
      toast.error(t('toast.download_failed'));
    }
  }

  const tabs = [
    { id: 'report', label: t('tab.report') },
    ...(canAdmin ? [{ id: 'settings', label: t('tab.settings') }] : []),
  ];
  const storage = summary.storage;
  const win = summary.window;

  const columns: DataColumn<ReportRow>[] = [
    { key: 'when', label: t('col.when'), sort: 'when', render: (row) => fmtWhen(row.start_at) },
    { key: 'from', label: t('col.from'), render: (row) => row.source || '—' },
    { key: 'to', label: t('col.to'), render: (row) => row.destination || '—' },
    { key: 'direction', label: t('col.direction'), render: (row) => t(`dir.${row.direction || 'unknown'}`) },
    { key: 'talk', label: t('col.talk'), sort: 'len', align: 'end', render: (row) => fmtSec(row.billsec) },
    { key: 'size', label: t('col.size'), sort: 'size', align: 'end', render: (row) => fmtBytes(row.bytes) },
    {
      key: 'play',
      label: t('col.play'),
      render: (row) =>
        recordingPlayable(row) ? (
          <div>
            <AudioPlayer fetchUrl={row.stream_url} durationMs={row.billsec * 1000} />
            <TranscriptPanel sourceType="call_recording" sourceId={row.linkedid} />
          </div>
        ) : (
          <span className="ax-metric__note">{t(recordingPlayLabelKey(row))}</span>
        ),
    },
    {
      key: 'actions',
      label: t('col.actions'),
      hideLabel: true,
      align: 'end',
      render: (row) => (
        <div className="ax-row-actions">
          {recordingPlayable(row) ? (
            <Button variant="ghost" viewOk onClick={() => void downloadRow(row.download_url, `${row.linkedid}.wav`)}>
              {t('action.download')}
            </Button>
          ) : null}
          {canAdmin ? (
            <Button variant="danger" onClick={() => setPendingIds([row.linkedid])}>
              {t('action.delete')}
            </Button>
          ) : null}
        </div>
      ),
    },
  ];
  if (canAdmin) {
    columns.unshift({
      key: 'pick',
      label: t('action.select_all'),
      className: 'ax-col-check',
      head: (
        <input
          type="checkbox"
          checked={report.items.length > 0 && picked.length === report.items.length}
          ref={(el) => {
            if (el) el.indeterminate = picked.length > 0 && picked.length < report.items.length;
          }}
          onChange={(event) => setPicked(event.target.checked ? report.items.map((row) => row.linkedid) : [])}
          aria-label={t('action.select_all')}
        />
      ),
      render: (row) => (
        <input
          type="checkbox"
          checked={picked.includes(row.linkedid)}
          onChange={(event) => setPicked((prev) => (event.target.checked ? [...prev, row.linkedid] : prev.filter((id) => id !== row.linkedid)))}
          aria-label={t('action.select_row', { name: row.source || fmtWhen(row.start_at) })}
        />
      ),
    });
  }

  return (
    <Page title={t('page.title')} lede={t('page.lede')} loading={loading}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <Tabs tabs={tabs} current={tab} onChange={setTab} />

      {tab === 'report' ? (
        <ReportFrame
          busy={busy}
          range={
            <RangeBar
              presets={PRESETS.map((item) => ({ key: item.key, label: t(item.labelKey) }))}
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
              search={<SearchBox label={t('filter.search_ph')} value={applied.q} onSearch={(q) => applyFilters({ q }, preset)} />}
              action={
                <Button viewOk onClick={() => void downloadRow(`/api/v1/recordings/export?${filterParams(applied)}`, 'recordings.csv')}>
                  {t('action.export')}
                </Button>
              }
            >
              <FilterSelect
                label={t('col.direction')}
                value={applied.direction}
                onChange={(direction) => applyFilters({ direction }, preset)}
                options={[{ value: '', label: t('filter.all') }, ...['inbound', 'outbound', 'internal'].map((value) => ({ value, label: t(`dir.${value}`) }))]}
              />
              <FilterInput numeric label={t('filter.min_seconds')} value={applied.min_seconds} onChange={(min_seconds) => applyFilters({ min_seconds }, preset)} />
            </FilterBar>
          }
          metrics={
            <>
              <Metric label={t('kpi.storage')} value={fmtBytes(storage.bytes_ready)} />
              {(['inbound', 'outbound', 'internal'] as const).map((key) => (
                <Metric key={key} label={t(`kpi.${key}`)} value={win[key].toLocaleString()} pressed={applied.direction === key} onClick={() => applyDirection(key)} />
              ))}
            </>
          }
        >
          <DataTable
            label={t('list.title')}
            loading={busy}
            rows={report.items}
            rowKey={(row) => row.linkedid}
            sort={{ by: sort, dir }}
            onSort={(next) => {
              setSort(next.by as SortKey);
              setDir(next.dir);
              setPage(1);
            }}
            page={page}
            pageCount={report.page_count ?? undefined}
            hasMore={report.has_more}
            total={report.total}
            perPage={perPage}
            onPage={setPage}
            onPerPage={(size) => {
              setPerPage(size);
              setPage(1);
            }}
            empty={<EmptyState title={t('report.empty')}>{t('report.empty_hint')}</EmptyState>}
            tools={
              canAdmin && picked.length > 0 ? (
                <div className="ax-bulkbar">
                  <span>{t('count.selected', { n: picked.length })}</span>
                  <Button variant="danger" onClick={() => setPendingIds(picked)}>
                    {t('action.delete_selected')}
                  </Button>
                </div>
              ) : undefined
            }
            columns={columns}
          />
        </ReportFrame>
      ) : null}

      {tab === 'settings' && canAdmin ? (
        <div className="rec-settings">
          <form onSubmit={saveArchive} className="rec-panel">
            <h2>{t('settings.master')}</h2>
            <p className="rec-help">{t('settings.master_help')}</p>
            <Fields>
              <Field name="master" label={t('label.master')} help={t('help.master')}>
                <select value={settings.master} onChange={(e) => setSettings({ ...settings, master: e.target.value })}>
                  <option value="follow">{t('master.follow')}</option>
                  <option value="off">{t('master.off')}</option>
                  <option value="always">{t('master.always')}</option>
                </select>
              </Field>
            </Fields>
            <Button type="submit">{t('action.save_settings')}</Button>
          </form>

          <div className="rec-settings__stack">
            <div className="rec-panel rec-panel--compact">
              <h2>{t('settings.index')}</h2>
              <p className="rec-help">{t('settings.index_help')}</p>
              <Button type="button" variant="secondary" onClick={() => void scanNow()}>
                {t('action.scan')}
              </Button>
            </div>
            <form onSubmit={saveArchive} className="rec-panel">
              <h2>{t('settings.empty')}</h2>
              <p className="rec-help">{t('settings.empty_help')}</p>
              <Fields>
                <Field name="discard_empty" label={t('label.discard_empty')} help={t('help.discard_empty')}>
                  <Toggle checked={settings.discard_empty} onChange={(v) => setSettings({ ...settings, discard_empty: v })} />
                </Field>
                <Field name="min_bytes" label={t('label.min_bytes')} help={t('help.min_bytes')}>
                  <input
                    type="number"
                    min={0}
                    max={1000000}
                    value={settings.min_bytes}
                    onChange={(e) => setSettings({ ...settings, min_bytes: Number(e.target.value) })}
                  />
                </Field>
              </Fields>
              <Button type="submit">{t('action.save_archive')}</Button>
            </form>
          </div>

          <form onSubmit={saveArchive} className="rec-panel">
            <h2>{t('settings.tar')}</h2>
            <p className="rec-help">{t('settings.tar_help')}</p>
            <Fields>
              <Field name="retain_count" label={t('label.retain')} help={t('help.retain')}>
                <div className="rec-retain">
                  <input
                    type="number"
                    min={1}
                    max={3650}
                    value={settings.retain_count}
                    onChange={(e) => setSettings({ ...settings, retain_count: Number(e.target.value) })}
                  />
                  <select value={settings.retain_unit} onChange={(e) => setSettings({ ...settings, retain_unit: e.target.value })}>
                    <option value="days">{t('unit.days')}</option>
                    <option value="weeks">{t('unit.weeks')}</option>
                    <option value="months">{t('unit.months')}</option>
                  </select>
                </div>
              </Field>
              <Field name="archive_tar" label={t('label.archive_tar')} help={t('help.archive_tar')}>
                <Toggle checked={settings.archive_tar} onChange={(v) => setSettings({ ...settings, archive_tar: v })} />
              </Field>
              <Field name="tar_keep" label={t('label.tar_keep')} help={t('help.tar_keep')}>
                <input
                  type="number"
                  min={1}
                  max={100}
                  value={settings.tar_keep}
                  onChange={(e) => setSettings({ ...settings, tar_keep: Number(e.target.value) })}
                />
              </Field>
            </Fields>
            <p className="rec-help">{t('settings.retain_days', { n: String(settings.retain_days) })}</p>
            <div className="rec-archive-actions">
              <Button type="submit">{t('action.save_archive')}</Button>
              <Button type="button" variant="secondary" disabled={!settings.archive_tar} onClick={() => void archiveNow()}>
                {t('action.archive_now')}
              </Button>
            </div>
          </form>

          <form onSubmit={saveArchive} className="rec-panel">
            <h2>{t('settings.call')}</h2>
            <p className="rec-help">{t('settings.call_help')}</p>
            <Fields>
              <Field name="notice" label={t('label.notice')} help={t('help.notice')}>
                <select value={settings.notice} onChange={(e) => setSettings({ ...settings, notice: e.target.value })}>
                  <option value="off">{t('notice.off')}</option>
                  <option value="tone">{t('notice.tone')}</option>
                  <option value="prompt">{t('notice.prompt')}</option>
                </select>
              </Field>
              {settings.notice === 'prompt' ? (
                <Field name="notice_prompt_id" label={t('label.notice_prompt')}>
                  <select
                    value={settings.notice_prompt_id ?? ''}
                    onChange={(e) => setSettings({ ...settings, notice_prompt_id: e.target.value || null })}
                  >
                    <option value="">{t('notice.choose_prompt')}</option>
                    {prompts.map((p) => (
                      <option key={p.id} value={p.id}>
                        {p.name}
                      </option>
                    ))}
                  </select>
                </Field>
              ) : null}
              <p className="rec-help">{t('help.split_channels')}</p>
            </Fields>
            <Button type="submit">{t('action.save_archive')}</Button>
          </form>

          <div className="rec-panel rec-settings__wide">
            <h2>{t('settings.tars')}</h2>
            <p className="rec-help">{t('settings.tars_help')}</p>
            {tars.length > settings.tar_keep ? (
              <Alert tone="warning">{t('settings.tars_over', { n: String(tars.length), k: String(settings.tar_keep) })}</Alert>
            ) : null}
            {tars.length === 0 ? (
              <EmptyState title={t('tars.empty')}>{t('tars.empty_hint')}</EmptyState>
            ) : (
              <Table
                columns={[
                  { key: 'file', header: t('col.file') },
                  { key: 'count', header: t('col.recordings') },
                  { key: 'size', header: t('col.size') },
                  { key: 'when', header: t('col.when') },
                  { key: 'actions', header: '' },
                ]}
                rows={tars.map((row) => ({
                  key: row.id,
                  file: <code>{row.filename}</code>,
                  count: row.recording_count,
                  size: fmtBytes(row.bytes),
                  when: row.created_at ? new Date(row.created_at).toLocaleString() : '—',
                  actions: (
                    <Button type="button" variant="ghost" onClick={() => setPendingTar(row)}>
                      {t('action.delete_tar')}
                    </Button>
                  ),
                }))}
              />
            )}
          </div>
        </div>
      ) : null}

      {pendingIds && pendingIds.length > 0 ? (
        <Confirm
          title={t('confirm.delete_title')}
          body={t('confirm.delete_body', { n: String(pendingIds.length) })}
          confirmLabel={t('action.delete_selected')}
          danger
          onCancel={() => setPendingIds(null)}
          onConfirm={() => {
            const ids = pendingIds;
            setPendingIds(null);
            void confirmDelete(ids);
          }}
        />
      ) : null}
      {pendingTar ? (
        <Confirm
          title={t('confirm.tar_title')}
          body={t('confirm.tar_body', { name: pendingTar.filename, n: String(pendingTar.recording_count) })}
          confirmLabel={t('action.delete_tar')}
          danger
          onCancel={() => setPendingTar(null)}
          onConfirm={() => void confirmTarDelete()}
        />
      ) : null}
    </Page>
  );
}
