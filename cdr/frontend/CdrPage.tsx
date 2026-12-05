import { Fragment, useCallback, useEffect, useRef, useState, type PointerEvent as ReactPointerEvent } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, AudioPlayer, Badge, Button, HelpTip, Page, Pagination, Panel, RowExpandButton, Table, usePageLoading } from '@captaincore/ui';
import './cdr.css';

export const routePath = '/call-analytics';
const PAGE_SIZE = 25;

type CallRow = {
  id: string;
  direction: string;
  did: string | null;
  source: string;
  original_destination: string | null;
  destination: string;
  orig_channel: string | null;
  uniqueid: string;
  disposition: string;
  start_at: string | null;
  ringsec: number;
  billsec: number;
  duration: number;
  linkedid: string;
  mos: number | null;
  quality: 'poor' | 'fair' | 'good' | null;
  rtp_jitter_ms: number | null;
  rtp_lost_pct: number | null;
  rtp_rtt_ms: number | null;
  recording: { relative: string; stream_url: string | null; locked: boolean } | null;
};

type Summary = {
  incoming: number;
  outgoing: number;
  internal: number;
  missed: number;
  answered: number;
  poor_quality: number;
  talk_seconds: number;
  calls: number;
  asr: number;
};

type Charts = {
  volume: Array<{
    bucket: string;
    inbound: number;
    outbound: number;
    internal: number;
    missed: number;
    calls?: number;
    answered?: number;
  }>;
  disposition_mix: Array<{ disposition: string; calls: number }>;
  top_dids: Array<{ did: string; calls: number }>;
  grain: string;
};

type FlowStep = {
  id: string;
  kind?: string;
  type: string;
  cel_name?: string;
  occurred_at: string;
  label: string;
  payload?: Record<string, unknown>;
  uniqueid?: string;
  channel?: string;
  party?: string;
  role?: string;
};

const DEFAULT_PRESET: PresetKey = '60d';

const VOLUME_PRESETS: Array<{ key: Extract<PresetKey, 'today' | '7d' | '30d' | '60d' | '90d'>; label: string }> = [
  { key: 'today', label: 'Today' },
  { key: '7d', label: '7 days' },
  { key: '30d', label: '30 days' },
  { key: '60d', label: '60 days' },
  { key: '90d', label: '90 days' },
];

const DISP_COLOR: Record<string, string> = {
  ANSWERED: '#12805c',
  'NO ANSWER': '#c2410c',
  BUSY: '#b45309',
  CANCEL: '#a16207',
  FAILED: '#b42318',
  UNKNOWN: '#64748b',
};

function dispColor(name: string): string {
  return DISP_COLOR[name.toUpperCase()] ?? '#5b6b7c';
}

function donutGradient(mix: Array<{ disposition: string; calls: number }>, total: number): string {
  if (total <= 0 || mix.length === 0) {
    return 'conic-gradient(#e2e8f0 0 100%)';
  }
  let acc = 0;
  const parts: string[] = [];
  mix.forEach((row, i) => {
    const start = (acc / total) * 100;
    acc += row.calls;
    const end = i === mix.length - 1 ? 100 : (acc / total) * 100;
    parts.push(`${dispColor(row.disposition)} ${start}% ${end}%`);
  });
  return `conic-gradient(${parts.join(', ')})`;
}

type Filters = {
  from: string;
  to: string;
  direction: string;
  did: string;
  disposition: string;
  quality: string;
  q: string;
};

type SortKey = 'start' | 'talk' | 'ring' | 'mos' | 'from' | 'to' | 'did' | 'status' | 'dir';
type SortDir = 'asc' | 'desc';

const SORT_CHOICES: Array<{ value: `${SortKey}:${SortDir}`; label: string }> = [
  { value: 'start:desc', label: 'Newest first' },
  { value: 'start:asc', label: 'Oldest first' },
  { value: 'talk:desc', label: 'Longest talk' },
  { value: 'talk:asc', label: 'Shortest talk' },
  { value: 'ring:desc', label: 'Longest ring' },
  { value: 'ring:asc', label: 'Shortest ring' },
  { value: 'mos:desc', label: 'Highest MOS' },
  { value: 'mos:asc', label: 'Lowest MOS' },
  { value: 'from:asc', label: 'From A–Z' },
  { value: 'from:desc', label: 'From Z–A' },
  { value: 'to:asc', label: 'To A–Z' },
  { value: 'to:desc', label: 'To Z–A' },
  { value: 'did:asc', label: 'DID A–Z' },
  { value: 'did:desc', label: 'DID Z–A' },
  { value: 'status:asc', label: 'Status A–Z' },
  { value: 'status:desc', label: 'Status Z–A' },
  { value: 'dir:asc', label: 'Direction A–Z' },
  { value: 'dir:desc', label: 'Direction Z–A' },
];

type PresetKey = 'today' | 'yesterday' | '7d' | '30d' | '60d' | '90d' | 'month';

const PRESETS: Array<{ key: PresetKey; label: string }> = [
  { key: 'today', label: 'Today' },
  { key: 'yesterday', label: 'Yesterday' },
  { key: '7d', label: '7 days' },
  { key: '30d', label: '30 days' },
  { key: '60d', label: '60 days' },
  { key: '90d', label: '90 days' },
  { key: 'month', label: 'This month' },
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
  if (key === '7d' || key === '30d' || key === '60d' || key === '90d') {
    const days = key === '7d' ? 7 : key === '30d' ? 30 : key === '60d' ? 60 : 90;
    const a = new Date(now);
    a.setDate(a.getDate() - (days - 1));
    return { from: toLocalInput(startOfDay(a)), to: toLocalInput(endOfDay(now)) };
  }
  const a = new Date(now.getFullYear(), now.getMonth(), 1);
  return { from: toLocalInput(startOfDay(a)), to: toLocalInput(endOfDay(now)) };
}

/** datetime-local → API timestamp (avoids double-seconds / truncated end-of-day). */
function toApiDateTime(local: string, endOfMinute = false): string {
  const raw = local.trim().replace('T', ' ');
  const full = raw.match(/^(\d{4}-\d{2}-\d{2})[ ](\d{2}):(\d{2})(?::(\d{2}))?/);
  if (!full) {
    return raw;
  }
  const sec = full[4] ?? (endOfMinute ? '59' : '00');
  return `${full[1]} ${full[2]}:${full[3]}:${sec}.000000`;
}

function formatFilterRange(from: string, to: string): string {
  const tidy = (v: string) => v.replace('T', ' ').slice(0, 16);
  if (!from && !to) return 'All time';
  if (from && to) return `${tidy(from)} → ${tidy(to)}`;
  if (from) return `From ${tidy(from)}`;
  return `Until ${tidy(to)}`;
}

function qs(filters: Filters, page: number, perPage: number, sort: SortKey, dir: SortDir): string {
  const p = new URLSearchParams();
  if (filters.from) p.set('from', toApiDateTime(filters.from, false));
  if (filters.to) p.set('to', toApiDateTime(filters.to, true));
  if (filters.direction) p.set('direction', filters.direction);
  if (filters.did) p.set('did', filters.did);
  if (filters.disposition) p.set('disposition', filters.disposition);
  if (filters.quality) p.set('quality', filters.quality);
  if (filters.q) p.set('q', filters.q);
  p.set('page', String(page));
  p.set('per_page', String(perPage));
  p.set('sort', sort);
  p.set('dir', dir);
  return p.toString();
}

function filterQs(filters: Filters, sort?: SortKey, dir?: SortDir): string {
  const p = new URLSearchParams();
  if (filters.from) p.set('from', toApiDateTime(filters.from, false));
  if (filters.to) p.set('to', toApiDateTime(filters.to, true));
  if (filters.direction) p.set('direction', filters.direction);
  if (filters.did) p.set('did', filters.did);
  if (filters.disposition) p.set('disposition', filters.disposition);
  if (filters.quality) p.set('quality', filters.quality);
  if (filters.q) p.set('q', filters.q);
  if (sort) p.set('sort', sort);
  if (dir) p.set('dir', dir);
  return p.toString();
}

function sortHint(col: SortKey, dir: SortDir): string {
  if (col === 'start') return dir === 'desc' ? 'Newest first' : 'Oldest first';
  if (col === 'talk') return dir === 'desc' ? 'Longest talk' : 'Shortest talk';
  if (col === 'ring') return dir === 'desc' ? 'Longest ring' : 'Shortest ring';
  if (col === 'mos') return dir === 'desc' ? 'Highest MOS' : 'Lowest MOS';
  if (col === 'from') return dir === 'asc' ? 'From A–Z' : 'From Z–A';
  if (col === 'to') return dir === 'asc' ? 'To A–Z' : 'To Z–A';
  if (col === 'did') return dir === 'asc' ? 'DID A–Z' : 'DID Z–A';
  if (col === 'status') return dir === 'asc' ? 'Status A–Z' : 'Status Z–A';
  return dir === 'asc' ? 'A–Z' : 'Z–A';
}

function SortHead({
  label,
  col,
  sort,
  dir,
  onSort,
  align = 'start',
}: {
  label: string;
  col: SortKey;
  sort: SortKey;
  dir: SortDir;
  onSort: (col: SortKey) => void;
  align?: 'start' | 'end';
}) {
  const active = sort === col;
  return (
    <button
      type="button"
      className={`cdr-sort${active ? ' is-active' : ''}${align === 'end' ? ' is-end' : ''}`}
      title={sortHint(col, active ? dir : col === 'from' || col === 'to' || col === 'did' || col === 'status' ? 'asc' : 'desc')}
      aria-label={`${label}. ${sortHint(col, active ? dir : 'desc')}`}
      onClick={() => onSort(col)}
    >
      {label}
      <span className="cdr-sort__mark" aria-hidden>
        {active ? (dir === 'asc' ? '↑' : '↓') : '↕'}
      </span>
    </button>
  );
}

function dirTone(dir: string): 'ok' | 'warn' | 'muted' | 'bad' {
  if (dir === 'inbound') return 'ok';
  if (dir === 'outbound') return 'warn';
  return 'muted';
}

function dirLabel(dir: string): string {
  if (dir === 'inbound') return 'In';
  if (dir === 'outbound') return 'Out';
  if (dir === 'internal') return 'Int';
  return dir || '—';
}

function dispTone(d: string): 'ok' | 'warn' | 'muted' | 'bad' {
  if (d === 'ANSWERED') return 'ok';
  if (d === 'NO ANSWER' || d === 'BUSY' || d === 'CANCEL') return 'bad';
  return 'muted';
}

function fmtSec(n: number): string {
  const s = Math.max(0, Math.floor(n));
  const m = Math.floor(s / 60);
  const r = s % 60;
  return m > 0 ? `${m}m ${pad(r)}s` : `${r}s`;
}

function fmtHms(n: number): string {
  const s = Math.max(0, Math.floor(n));
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const r = s % 60;
  return `${h}:${pad(m)}:${pad(r)}`;
}

function fmtWhen(value: string | null): string {
  if (!value) return '—';
  const raw = String(value).replace('T', ' ');
  return raw.length >= 16 ? raw.slice(0, 16) : raw.slice(0, 19);
}

function mosTone(q: CallRow['quality']): 'ok' | 'warn' | 'bad' | 'muted' {
  if (q === 'good') return 'ok';
  if (q === 'fair') return 'warn';
  if (q === 'poor') return 'bad';
  return 'muted';
}

function mosTitle(row: CallRow): string {
  if (row.mos == null) {
    return 'Asterisk did not report MOS for this call';
  }
  const bits = [`MOS ${row.mos.toFixed(2)}`];
  if (row.rtp_jitter_ms != null) bits.push(`jitter ${row.rtp_jitter_ms} ms`);
  if (row.rtp_lost_pct != null) bits.push(`lost ${row.rtp_lost_pct}%`);
  if (row.rtp_rtt_ms != null) bits.push(`RTT ${row.rtp_rtt_ms} ms`);
  return bits.join(' · ');
}

function qFromUrl(): string {
  try {
    return new URLSearchParams(window.location.search).get('q')?.trim() ?? '';
  } catch {
    return '';
  }
}

const emptySummary: Summary = {
  incoming: 0,
  outgoing: 0,
  internal: 0,
  missed: 0,
  answered: 0,
  poor_quality: 0,
  talk_seconds: 0,
  calls: 0,
  asr: 0,
};

export function CdrPage() {
  const t = useT('cdr');
  const initial = presetRange(DEFAULT_PRESET);
  const initialQ = qFromUrl();
  const [draft, setDraft] = useState<Filters>({
    from: initial.from,
    to: initial.to,
    direction: '',
    did: '',
    disposition: '',
    quality: '',
    q: initialQ,
  });
  const [applied, setApplied] = useState<Filters>(draft);
  const [preset, setPreset] = useState<PresetKey | ''>(initialQ ? '' : DEFAULT_PRESET);
  const [rows, setRows] = useState<CallRow[]>([]);
  const [total, setTotal] = useState<number | null>(null);
  const [hasMore, setHasMore] = useState(false);
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(PAGE_SIZE);
  const [sort, setSort] = useState<SortKey>('start');
  const [dir, setDir] = useState<SortDir>('desc');
  const [summary, setSummary] = useState<Summary>(emptySummary);
  const [charts, setCharts] = useState<Charts | null>(null);
  const [dids, setDids] = useState<Array<{ did: string; calls: number }>>([]);
  const [error, setError] = useState<string | null>(null);
  const [expanded, setExpanded] = useState<string | null>(null);
  const [flow, setFlow] = useState<FlowStep[]>([]);
  const [flowIvrUrl, setFlowIvrUrl] = useState<string | null>(null);
  const [flowLoading, setFlowLoading] = useState(false);
  const [loading, setLoading] = useState(true);
  const [tableLoading, setTableLoading] = useState(false);
  const [pageLoading, finishLoading] = usePageLoading();
  const [volHover, setVolHover] = useState<{
    bucket: string;
    inbound: number;
    outbound: number;
    internal: number;
    calls: number;
    x: number;
    y: number;
  } | null>(null);
  const volChartRef = useRef<HTMLDivElement | null>(null);

  const loadMeta = useCallback(async (filters: Filters) => {
    setError(null);
    setLoading(true);
    try {
      const q = filterQs(filters);
      const [sumRes, chartRes, didRes] = await Promise.all([
        api('GET', `/api/v1/cdr/summary?${q}`),
        api('GET', `/api/v1/cdr/charts?${q}`),
        api('GET', `/api/v1/cdr/filters/dids?${q}`),
      ]);
      if (!sumRes.ok && !chartRes.ok) {
        setError('Select a tenant to view call analytics');
        return;
      }
      if (sumRes.ok && sumRes.data.summary) {
        setSummary(sumRes.data.summary as Summary);
      }
      if (chartRes.ok && chartRes.data.charts) {
        setCharts(chartRes.data.charts as Charts);
      } else {
        setCharts(null);
      }
      if (didRes.ok && Array.isArray(didRes.data.dids)) {
        setDids(didRes.data.dids as Array<{ did: string; calls: number }>);
      }
    } finally {
      setLoading(false);
      finishLoading();
    }
  }, [finishLoading]);

  const loadCalls = useCallback(async (filters: Filters, pageNum: number, size: number, sortKey: SortKey, sortDir: SortDir) => {
    setTableLoading(true);
    const res = await api('GET', `/api/v1/cdr/calls?${qs(filters, pageNum, size, sortKey, sortDir)}`);
    setTableLoading(false);
    if (!res.ok) {
      setError('Select a tenant to view call analytics');
      setRows([]);
      setTotal(null);
      setHasMore(false);
      return;
    }
    setRows(Array.isArray(res.data.items) ? (res.data.items as CallRow[]) : []);
    setTotal(typeof res.data.total === 'number' ? res.data.total : null);
    setHasMore(res.data.has_more === true);
    const serverPage = Number(res.data.page ?? pageNum);
    if (serverPage !== pageNum) {
      setPage(serverPage);
    }
  }, []);

  useEffect(() => {
    void loadMeta(applied);
  }, [applied, loadMeta]);

  useEffect(() => {
    void loadCalls(applied, page, perPage, sort, dir);
  }, [applied, page, perPage, sort, dir, loadCalls]);

  function applyFilters(next?: Partial<Filters>, nextPreset: PresetKey | '' = '') {
    const merged = { ...draft, ...next };
    setDraft(merged);
    setApplied(merged);
    setPreset(nextPreset);
    setPage(1);
    setExpanded(null);
    setVolHover(null);
  }

  function applyPreset(key: PresetKey) {
    // Pressing the active range again returns to the default 60-day window.
    const next = preset === key ? DEFAULT_PRESET : key;
    applyFilters(presetRange(next), next);
  }

  type KpiFilter = { direction?: string; disposition?: string; quality?: string };

  function kpiActive(match: KpiFilter): boolean {
    if (match.direction !== undefined && applied.direction !== match.direction) {
      return false;
    }
    if (match.disposition !== undefined && applied.disposition !== match.disposition) {
      return false;
    }
    if (match.quality !== undefined && applied.quality !== match.quality) {
      return false;
    }
    return true;
  }

  function toggleKpiFilter(match: KpiFilter): void {
    if (kpiActive(match)) {
      applyFilters(
        {
          ...(match.direction !== undefined ? { direction: '' } : {}),
          ...(match.disposition !== undefined ? { disposition: '' } : {}),
          ...(match.quality !== undefined ? { quality: '' } : {}),
        },
        preset,
      );
      return;
    }
    applyFilters(
      {
        ...(match.direction !== undefined ? { direction: match.direction } : {}),
        ...(match.disposition !== undefined ? { disposition: match.disposition } : {}),
        ...(match.quality !== undefined ? { quality: match.quality } : {}),
      },
      preset,
    );
  }

  function applyField(field: keyof Filters, value: string): void {
    applyFilters({ [field]: value }, field === 'from' || field === 'to' ? '' : preset);
  }

  function clearFilter(field: 'direction' | 'did' | 'disposition' | 'quality' | 'q'): void {
    applyFilters({ [field]: '' }, preset);
  }

  function applySort(col: SortKey): void {
    if (sort === col) {
      setDir((d) => (d === 'desc' ? 'asc' : 'desc'));
    } else {
      setSort(col);
      setDir(col === 'from' || col === 'to' || col === 'did' || col === 'status' ? 'asc' : 'desc');
    }
    setPage(1);
    setExpanded(null);
  }

  function applyDateField(field: 'from' | 'to', value: string) {
    const merged = { ...draft, [field]: value };
    setDraft(merged);
    setApplied(merged);
    setPreset('');
    setPage(1);
    setExpanded(null);
    setVolHover(null);
  }

  function onVolumeBarPointer(
    v: Charts['volume'][number],
    e: ReactPointerEvent<HTMLDivElement>,
  ): void {
    const box = volChartRef.current?.getBoundingClientRect();
    if (!box) return;
    const totalV = v.calls || v.inbound + v.outbound + v.internal;
    setVolHover({
      bucket: v.bucket,
      inbound: v.inbound,
      outbound: v.outbound,
      internal: v.internal,
      calls: totalV,
      x: Math.min(box.width - 12, Math.max(12, e.clientX - box.left)),
      y: Math.max(8, e.clientY - box.top - 8),
    });
  }

  async function toggleExpand(id: string) {
    if (expanded === id) {
      setExpanded(null);
      setFlow([]);
      setFlowIvrUrl(null);
      return;
    }
    setExpanded(id);
    setFlowLoading(true);
    setFlowIvrUrl(null);
    const res = await api('GET', `/api/v1/cdr/calls/${id}/flow`);
    setFlowLoading(false);
    if (res.ok && Array.isArray(res.data.steps)) {
      setFlow(res.data.steps as FlowStep[]);
      setFlowIvrUrl(typeof res.data.ivr_report_url === 'string' ? res.data.ivr_report_url : null);
    } else {
      setFlow([]);
    }
  }

  async function downloadExport(format: 'csv' | 'json') {
    const q = filterQs(applied, sort, dir) + `&format=${format}`;
    const res = await fetch(`/api/v1/cdr/export?${q}`, { credentials: 'same-origin' });
    if (!res.ok) {
      setError(res.status === 403 ? 'Export requires cdr.export permission' : 'Export failed (check row cap / filters)');
      return;
    }
    const blob = await res.blob();
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `cdr_export.${format}`;
    a.click();
    URL.revokeObjectURL(url);
  }

  const listTotal = total ?? summary.calls;
  const pageCount = Math.max(1, Math.ceil((listTotal || 0) / perPage));
  const maxVol = Math.max(1, ...(charts?.volume ?? []).map((v) => v.inbound + v.outbound + v.internal));
  const maxDid = Math.max(1, ...(charts?.top_dids ?? []).map((d) => d.calls));
  const maxDisp = Math.max(1, ...(charts?.disposition_mix ?? []).map((d) => d.calls));

  const kpis: Array<{
    label: string;
    value: string | number;
    match: KpiFilter | null;
    danger?: boolean;
  }> = [
    { label: 'Incoming', value: summary.incoming, match: { direction: 'inbound', disposition: '' } },
    { label: 'Outgoing', value: summary.outgoing, match: { direction: 'outbound', disposition: '' } },
    { label: 'Missed', value: summary.missed, match: { direction: 'inbound', disposition: 'missed' }, danger: true },
    { label: 'Answered', value: summary.answered, match: { disposition: 'ANSWERED' } },
    { label: 'Poor quality', value: summary.poor_quality, match: { quality: 'poor' }, danger: true },
    { label: 'Talk time', value: fmtHms(summary.talk_seconds), match: null },
    { label: 'ASR', value: `${Math.round(summary.asr * 100)}%`, match: null },
  ];

  const activeChips: Array<{ key: string; label: string; clear: () => void }> = [];
  if (applied.direction === 'inbound' && applied.disposition === 'missed') {
    activeChips.push({ key: 'missed', label: 'Missed inbound', clear: () => applyFilters({ direction: '', disposition: '' }, preset) });
  } else {
    if (applied.direction === 'inbound') {
      activeChips.push({ key: 'dir', label: 'Incoming', clear: () => clearFilter('direction') });
    } else if (applied.direction === 'outbound') {
      activeChips.push({ key: 'dir', label: 'Outgoing', clear: () => clearFilter('direction') });
    } else if (applied.direction === 'internal') {
      activeChips.push({ key: 'dir', label: 'Internal', clear: () => clearFilter('direction') });
    }
    if (applied.disposition === 'ANSWERED') {
      activeChips.push({ key: 'disp', label: 'Answered', clear: () => clearFilter('disposition') });
    } else if (applied.disposition === 'missed') {
      activeChips.push({ key: 'disp', label: 'Missed', clear: () => clearFilter('disposition') });
    } else if (applied.disposition === 'NO ANSWER') {
      activeChips.push({ key: 'disp', label: 'No answer', clear: () => clearFilter('disposition') });
    } else if (applied.disposition === 'BUSY') {
      activeChips.push({ key: 'disp', label: 'Busy', clear: () => clearFilter('disposition') });
    } else if (applied.disposition === 'FAILED') {
      activeChips.push({ key: 'disp', label: 'Failed', clear: () => clearFilter('disposition') });
    }
  }
  if (applied.did) {
    activeChips.push({ key: 'did', label: `DID ${applied.did}`, clear: () => clearFilter('did') });
  }
  if (applied.q) {
    activeChips.push({ key: 'q', label: `Party ${applied.q}`, clear: () => clearFilter('q') });
  }
  if (applied.quality === 'poor') {
    activeChips.push({ key: 'quality', label: 'Poor MOS', clear: () => clearFilter('quality') });
  } else if (applied.quality === 'fair') {
    activeChips.push({ key: 'quality', label: 'Fair MOS', clear: () => clearFilter('quality') });
  } else if (applied.quality === 'good') {
    activeChips.push({ key: 'quality', label: 'Good MOS', clear: () => clearFilter('quality') });
  }

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={pageLoading}
      actions={
        <>
          <div className="cdr-export">
            <Button type="button" variant="secondary" onClick={() => void downloadExport('csv')}>
              Export CSV
            </Button>
            <Button type="button" variant="ghost" onClick={() => void downloadExport('json')}>
              JSON
            </Button>
          </div>
</>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}

      <section className={`cdr-shell${loading ? ' is-loading' : ''}`}>
        <div className="cdr-toolbar">
          <div className="cdr-toolbar__presets" role="group" aria-label={t('aria-label.date_range')}>
            {PRESETS.map((p) => (
              <button
                key={p.key}
                type="button"
                className={`cdr-chip${preset === p.key ? ' is-active' : ''}`}
                onClick={() => applyPreset(p.key)}
              >
                {p.label}
              </button>
            ))}
          </div>

          <div className="cdr-toolbar__fields">
            <label>
              <span>From</span>
              <input
                type="datetime-local"
                value={draft.from}
                onChange={(e) => applyDateField('from', e.target.value)}
              />
            </label>
            <label>
              <span>To</span>
              <input
                type="datetime-local"
                value={draft.to}
                onChange={(e) => applyDateField('to', e.target.value)}
              />
            </label>
            <label>
              <span>Direction</span>
              <select
                value={draft.direction}
                onChange={(e) => applyField('direction', e.target.value)}
              >
                <option value="">All</option>
                <option value="inbound">Incoming</option>
                <option value="outbound">Outgoing</option>
                <option value="internal">Internal</option>
              </select>
            </label>
            <label>
              <span>DID</span>
              <select value={draft.did} onChange={(e) => applyField('did', e.target.value)}>
                <option value="">All</option>
                {dids.map((d) => (
                  <option key={d.did} value={d.did}>
                    {d.did} ({d.calls})
                  </option>
                ))}
              </select>
            </label>
            <label>
              <span>Disposition</span>
              <select
                value={draft.disposition}
                onChange={(e) => applyField('disposition', e.target.value)}
              >
                <option value="">All</option>
                <option value="ANSWERED">Answered</option>
                <option value="missed">Missed</option>
                <option value="NO ANSWER">No answer</option>
                <option value="BUSY">Busy</option>
                <option value="FAILED">Failed</option>
              </select>
            </label>
            <label>
              <span>Quality</span>
              <select
                value={draft.quality}
                onChange={(e) => applyField('quality', e.target.value)}
              >
                <option value="">All</option>
                <option value="poor">Poor</option>
                <option value="fair">Fair</option>
                <option value="good">Good</option>
              </select>
            </label>
            <label className="cdr-toolbar__party">
              <span>Party</span>
              <input
                type="search"
                placeholder={t('placeholder.number_or_extension')}
                value={draft.q}
                onChange={(e) => setDraft({ ...draft, q: e.target.value })}
                onKeyDown={(e) => {
                  if (e.key === 'Enter') applyFilters({ q: draft.q }, preset);
                }}
              />
            </label>
            <div className="cdr-toolbar__actions">
              <Button type="button" variant="primary" onClick={() => applyFilters({ q: draft.q }, preset)}>
                Apply
              </Button>
              <Button
                type="button"
                variant="ghost"
                onClick={() => {
                  const reset = { ...presetRange(DEFAULT_PRESET), direction: '', did: '', disposition: '', quality: '', q: '' };
                  setDraft(reset);
                  setApplied(reset);
                  setPreset(DEFAULT_PRESET);
                  setPage(1);
                  setExpanded(null);
                  setVolHover(null);
                }}
              >
                Reset
              </Button>
            </div>
          </div>

          {activeChips.length > 0 ? (
            <div className="cdr-active-filters" aria-label="Active filters">
              <span className="cdr-active-filters__label">Filtered by</span>
              {activeChips.map((chip) => (
                <button
                  key={chip.key}
                  type="button"
                  className="cdr-chip is-active cdr-chip--filter"
                  onClick={chip.clear}
                  title="Clear this filter"
                >
                  {chip.label}
                  <span aria-hidden="true">×</span>
                </button>
              ))}
            </div>
          ) : null}
        </div>

        <div className="cdr-kpis" role="list">
          {kpis.map((kpi) => {
            const active = kpi.match ? kpiActive(kpi.match) : false;
            return (
              <button
                key={kpi.label}
                type="button"
                role="listitem"
                className={`cdr-kpi${kpi.match ? '' : ' is-static'}${kpi.danger ? ' is-danger' : ''}${active ? ' is-active' : ''}`}
                disabled={!kpi.match}
                aria-pressed={kpi.match ? active : undefined}
                onClick={() => {
                  if (kpi.match) toggleKpiFilter(kpi.match);
                }}
              >
                <span className="cdr-kpi__label">{kpi.label}</span>
                <span className="cdr-kpi__value">{kpi.value}</span>
              </button>
            );
          })}
        </div>

        <div className="cdr-charts">
          <section className="cdr-chart cdr-chart--volume">
            <header className="cdr-chart__head">
              <div>
                <h3>Volume</h3>
                <p>
                  {formatFilterRange(applied.from, applied.to)}
                  {' · '}
                  {charts?.grain === 'hour' ? 'hourly' : 'daily'}
                </p>
              </div>
              <div className="cdr-chart__tools">
                <div className="cdr-chart__ranges" role="group" aria-label="Volume range">
                  {VOLUME_PRESETS.map((p) => (
                    <button
                      key={p.key}
                      type="button"
                      className={`cdr-chip${preset === p.key ? ' is-active' : ''}`}
                      onClick={() => applyPreset(p.key)}
                    >
                      {p.label}
                    </button>
                  ))}
                </div>
                <ul className="cdr-legend" aria-label={t('aria-label.series')}>
                  <li><i className="is-in" /> Incoming</li>
                  <li><i className="is-out" /> Outgoing</li>
                  <li><i className="is-int" /> Internal</li>
                </ul>
              </div>
            </header>
            <div
              ref={volChartRef}
              className="cdr-plot"
              onPointerLeave={() => setVolHover(null)}
            >
              <div className="cdr-plot__grid" aria-hidden>
                <span />
                <span />
                <span />
                <span />
              </div>
              <div className="cdr-bars" key={`${applied.from}|${applied.to}|${charts?.grain ?? ''}`}>
                {(charts?.volume ?? []).map((v) => {
                  const totalV = v.calls || v.inbound + v.outbound + v.internal;
                  const active = volHover?.bucket === v.bucket;
                  return (
                    <div
                      key={v.bucket}
                      className={`cdr-bar${active ? ' is-active' : ''}`}
                      onPointerEnter={(e) => onVolumeBarPointer(v, e)}
                      onPointerMove={(e) => onVolumeBarPointer(v, e)}
                    >
                      <em className="cdr-bar__count">{totalV > 0 ? totalV : ''}</em>
                      <div className="cdr-bar__track">
                        <div className="cdr-bar__stack" style={{ height: `${totalV > 0 ? (totalV / maxVol) * 100 : 0}%` }}>
                          <span style={{ flex: v.inbound || 0.0001 }} className="is-in" />
                          <span style={{ flex: v.outbound || 0.0001 }} className="is-out" />
                          <span style={{ flex: v.internal || 0.0001 }} className="is-int" />
                        </div>
                      </div>
                      <span className="cdr-bar__label">{v.bucket.slice(charts?.grain === 'hour' ? 11 : 5)}</span>
                    </div>
                  );
                })}
              </div>
              {volHover ? (
                <div className="cdr-chart-tip" style={{ left: volHover.x, top: volHover.y }} role="tooltip">
                  <div className="cdr-chart-tip__when">{volHover.bucket}</div>
                  <div>
                    Total: <strong>{volHover.calls}</strong>
                  </div>
                  <div>
                    Incoming: <strong>{volHover.inbound}</strong>
                  </div>
                  <div>
                    Outgoing: <strong>{volHover.outbound}</strong>
                  </div>
                  <div>
                    Internal: <strong>{volHover.internal}</strong>
                  </div>
                </div>
              ) : null}
            </div>
            {(charts?.volume ?? []).every((v) => (v.calls || v.inbound + v.outbound + v.internal) === 0) ? (
              <p className="cdr-empty">No volume in this range</p>
            ) : null}
          </section>

          <section className="cdr-chart cdr-chart--disp">
            <header className="cdr-chart__head">
              <div>
                <h3>Disposition</h3>
                <p>How filtered calls ended</p>
              </div>
            </header>
            <div className="cdr-disp">
              <div className="cdr-donut" style={{ background: donutGradient(charts?.disposition_mix ?? [], summary.calls || maxDisp) }} aria-hidden>
                <div className="cdr-donut__hole">
                  <strong>{summary.calls}</strong>
                  <span>calls</span>
                </div>
              </div>
              <ul className="cdr-hbars">
                {(charts?.disposition_mix ?? []).map((d) => {
                  const pct = summary.calls > 0 ? Math.round((d.calls / summary.calls) * 100) : 0;
                  return (
                    <li key={d.disposition}>
                      <span className="cdr-hbars__name">
                        <i className="cdr-swatch" style={{ background: dispColor(d.disposition) }} />
                        {d.disposition || 'UNKNOWN'}
                      </span>
                      <div className="cdr-hbar" aria-hidden>
                        <i style={{ width: `${(d.calls / maxDisp) * 100}%`, background: dispColor(d.disposition) }} />
                      </div>
                      <em>
                        {d.calls}
                        <small>{pct}%</small>
                      </em>
                    </li>
                  );
                })}
                {(charts?.disposition_mix ?? []).length === 0 ? <li className="cdr-empty">No data</li> : null}
              </ul>
            </div>
          </section>

          <section className="cdr-chart">
            <header className="cdr-chart__head">
              <div>
                <h3>Top DIDs</h3>
                <p>Inbound only</p>
              </div>
            </header>
            <ul className="cdr-hbars">
              {(charts?.top_dids ?? []).map((d) => (
                <li key={d.did}>
                  <button type="button" className="cdr-linkish" onClick={() => applyFilters({ did: d.did, direction: 'inbound' }, '')}>
                    {d.did}
                  </button>
                  <div className="cdr-hbar" aria-hidden>
                    <i style={{ width: `${(d.calls / maxDid) * 100}%` }} />
                  </div>
                  <em>{d.calls}</em>
                </li>
              ))}
              {(charts?.top_dids ?? []).length === 0 ? <li className="cdr-empty">No inbound DIDs</li> : null}
            </ul>
          </section>
        </div>

        <Panel title={`Calls${listTotal ? ` · ${listTotal.toLocaleString()}` : ''}`}>
          <div className="cdr-table-tools">
            <div className="cdr-table-tools__left">
              <label className="cdr-per-page">
                <span>Rows</span>
                <select
                  value={perPage}
                  onChange={(e) => {
                    setPerPage(Number(e.target.value));
                    setPage(1);
                    setExpanded(null);
                  }}
                >
                  <option value={25}>25</option>
                  <option value={50}>50</option>
                  <option value={100}>100</option>
                </select>
              </label>
              <label className="cdr-per-page">
                <span>Sort</span>
                <select
                  value={`${sort}:${dir}`}
                  onChange={(e) => {
                    const [nextSort, nextDir] = e.target.value.split(':') as [SortKey, SortDir];
                    setSort(nextSort);
                    setDir(nextDir);
                    setPage(1);
                    setExpanded(null);
                  }}
                  aria-label="Sort calls"
                  title={t('help.sort')}
                >
                  {SORT_CHOICES.map((choice) => (
                    <option key={choice.value} value={choice.value}>
                      {choice.label}
                    </option>
                  ))}
                </select>
              </label>
            </div>
            {tableLoading ? <span className="cdr-muted">Loading page…</span> : null}
          </div>
          <div className={`cdr-table-wrap${tableLoading ? ' is-loading' : ''}`}>
            <Table>
              <thead>
                <tr>
                  <th className="ax-col-expand" />
                  <th>
                    <span className="cdr-th-help">
                      <SortHead label="Started" col="start" sort={sort} dir={dir} onSort={applySort} />
                      <HelpTip float label="Started" help={t('help.started')} />
                    </span>
                  </th>
                  <th>
                    <span className="cdr-th-help">
                      <SortHead label="Dir" col="dir" sort={sort} dir={dir} onSort={applySort} />
                      <HelpTip float label="Dir" help={t('help.dir')} />
                    </span>
                  </th>
                  <th>
                    <span className="cdr-th-help">
                      <SortHead label="From" col="from" sort={sort} dir={dir} onSort={applySort} />
                      <HelpTip float label="From" help={t('help.from')} />
                    </span>
                  </th>
                  <th>
                    <span className="cdr-th-help">
                      <SortHead label="To" col="to" sort={sort} dir={dir} onSort={applySort} />
                      <HelpTip float label="To" help={t('help.to')} />
                    </span>
                  </th>
                  <th>
                    <span className="cdr-th-help">
                      <SortHead label="DID" col="did" sort={sort} dir={dir} onSort={applySort} />
                      <HelpTip float label="DID" help={t('help.did')} />
                    </span>
                  </th>
                  <th className="is-end">
                    <span className="cdr-th-help is-end">
                      <SortHead label="Ring" col="ring" sort={sort} dir={dir} onSort={applySort} align="end" />
                      <HelpTip float label="Ring" help={t('help.ring')} />
                    </span>
                  </th>
                  <th className="is-end">
                    <span className="cdr-th-help is-end">
                      <SortHead label="Talk" col="talk" sort={sort} dir={dir} onSort={applySort} align="end" />
                      <HelpTip float label="Talk" help={t('help.talk')} />
                    </span>
                  </th>
                  <th className="is-end">
                    <span className="cdr-th-help is-end">
                      <SortHead label="MOS" col="mos" sort={sort} dir={dir} onSort={applySort} align="end" />
                      <HelpTip float label="MOS" help={t('help.mos')} />
                    </span>
                  </th>
                  <th>
                    <span className="cdr-th-help">
                      <SortHead label="Status" col="status" sort={sort} dir={dir} onSort={applySort} />
                      <HelpTip float label="Status" help={t('help.status')} />
                    </span>
                  </th>
                  <th>
                    <span className="cdr-th-help">
                      Recording
                      <HelpTip float label="Recording" help={t('help.recording')} />
                    </span>
                  </th>
                </tr>
              </thead>
              <tbody>
                {rows.map((row) => (
                  <Fragment key={row.id}>
                    <tr className={expanded === row.id ? 'is-open' : undefined}>
                      <td className="ax-col-expand">
                        <RowExpandButton
                          open={expanded === row.id}
                          onClick={() => void toggleExpand(row.id)}
                          label={t('aria-label.toggle_call_flow')}
                        />
                      </td>
                      <td className="cdr-mono">{fmtWhen(row.start_at)}</td>
                      <td>
                        <Badge tone={dirTone(row.direction)}>{dirLabel(row.direction)}</Badge>
                      </td>
                      <td className="cdr-mono">{row.source || '—'}</td>
                      <td className="cdr-mono">
                        {row.destination || '—'}
                        {row.original_destination && row.original_destination !== row.destination ? (
                          <span className="cdr-muted cdr-first-to"> first {row.original_destination}</span>
                        ) : null}
                      </td>
                      <td className="cdr-mono">{row.did || '—'}</td>
                      <td className="is-end cdr-mono">{fmtSec(row.ringsec)}</td>
                      <td className="is-end cdr-mono">{fmtHms(row.billsec)}</td>
                      <td className="is-end" title={mosTitle(row)}>
                        {row.mos != null && row.quality ? (
                          <span className="cdr-mos">
                            <span className="cdr-mono">{row.mos.toFixed(2)}</span>
                            <Badge tone={mosTone(row.quality)}>{row.quality}</Badge>
                          </span>
                        ) : (
                          <span className="cdr-muted">—</span>
                        )}
                      </td>
                      <td>
                        <Badge tone={dispTone(row.disposition)}>{row.disposition || '—'}</Badge>
                      </td>
                      <td className="cdr-rec">
                        {row.recording?.stream_url ? (
                          <AudioPlayer fetchUrl={row.recording.stream_url} />
                        ) : row.recording?.locked ? (
                          <span className="cdr-muted" title={t('page.title_2')}>
                            Locked
                          </span>
                        ) : (
                          <span className="cdr-muted">—</span>
                        )}
                      </td>
                    </tr>
                    {expanded === row.id ? (
                      <tr className="cdr-flow-row">
                        <td colSpan={11}>
                          <div className="cdr-flow">
                            <header>
                              <div>
                                <strong>Call flow</strong>
                                <span className="cdr-muted">
                                  {row.source || '—'} → {row.destination || '—'}
                                  {row.original_destination && row.original_destination !== row.destination
                                    ? ` · first ${row.original_destination}`
                                    : ''}
                                </span>
                                <span className="cdr-muted">
                                  originating {row.uniqueid || row.linkedid}
                                  {row.orig_channel ? ` · ${row.orig_channel}` : ''}
                                  {row.mos != null ? ` · MOS ${row.mos.toFixed(2)}` : ''}
                                </span>
                              </div>
                              <div className="cdr-flow__actions">
                                {flow.some((s) => s.kind === 'ivr') && flowIvrUrl ? (
                                  <a className="cdr-flow__ivr" href={flowIvrUrl}>
                                    IVR report
                                  </a>
                                ) : null}
                                {row.recording?.stream_url ? <AudioPlayer fetchUrl={row.recording.stream_url} /> : null}
                              </div>
                            </header>
                            {flowLoading ? <p className="cdr-empty">Loading flow…</p> : null}
                            {!flowLoading && flow.length === 0 ? <p className="cdr-empty">No events for this call.</p> : null}
                            <ol>
                              {flow.map((step) => (
                                <li
                                  key={step.id}
                                  className={[
                                    step.kind === 'ivr' ? 'is-ivr' : '',
                                    step.role === 'peer' ? 'is-peer' : '',
                                    step.role === 'originator' ? 'is-orig' : '',
                                  ]
                                    .filter(Boolean)
                                    .join(' ') || undefined}
                                >
                                  <time>{String(step.occurred_at).replace('T', ' ').slice(11, 19)}</time>
                                  <div className="cdr-flow__body">
                                    <strong>{step.label}</strong>
                                    {step.kind === 'note' && step.payload?.text ? (
                                      <span className="cdr-flow__note">{String(step.payload.text)}</span>
                                    ) : null}
                                    {step.role === 'peer' || step.party || step.channel ? (
                                      <span className="cdr-flow__meta">
                                        {step.role === 'peer' ? 'other leg' : 'originating'}
                                        {step.party ? ` · ${step.party}` : ''}
                                        {step.channel ? ` · ${step.channel}` : ''}
                                      </span>
                                    ) : null}
                                  </div>
                                  <code>{step.cel_name || step.type.replace(/^call\./, '')}</code>
                                </li>
                              ))}
                            </ol>
                          </div>
                        </td>
                      </tr>
                    ) : null}
                  </Fragment>
                ))}
                {rows.length === 0 ? (
                  <tr>
                    <td colSpan={11} className="cdr-empty-row">
                      No calls match this filter set.
                    </td>
                  </tr>
                ) : null}
              </tbody>
            </Table>
          </div>
          <div className="cdr-pager">
            <Pagination
              page={page}
              pageCount={total != null || summary.calls > 0 ? pageCount : undefined}
              hasMore={hasMore}
              onPage={setPage}
              total={total ?? (summary.calls > 0 ? summary.calls : null)}
              perPage={perPage}
            />
          </div>
        </Panel>
      </section>
    </Page>
  );
}
