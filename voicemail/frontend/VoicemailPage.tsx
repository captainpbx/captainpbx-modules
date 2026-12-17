import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import { api, axFetch } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, AudioPlayer, Button, Confirm, EmptyState, Field, Fields, Page, Pagination, Panel, PanelGrid, RichTextEditor, TabPanel, Table, Tabs, Toggle, htmlToPlain, toEditorHtml, useToast, type RichTextEditorHandle } from '@captaincore/ui';
import './voicemail.css';

export const routePath = '/voicemail';

type PageTab = 'messages' | 'settings' | 'email';
type PresetKey = 'today' | 'yesterday' | '7d' | '30d' | 'month';

type Filters = {
  from: string;
  to: string;
  q: string;
  mailbox: string;
  folder: string;
  min_seconds: string;
  email_status: string;
};

type ReportRow = Message & { bytes: number };

type Summary = {
  storage: { bytes: number; max_bytes: number; mailboxes: number };
  window: {
    messages: number;
    bytes: number;
    duration_ms: number;
    mailboxes: number;
    new: number;
    old: number;
    email_failed: number;
  };
};

const PRESETS: Array<{ key: PresetKey; labelKey: string }> = [
  { key: 'today', labelKey: 'preset.today' },
  { key: 'yesterday', labelKey: 'preset.yesterday' },
  { key: '7d', labelKey: 'preset.7d' },
  { key: '30d', labelKey: 'preset.30d' },
  { key: 'month', labelKey: 'preset.month' },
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

function defaultFilters(): Filters {
  const range = presetRange('7d');
  return {
    from: range.from,
    to: range.to,
    q: '',
    mailbox: '',
    folder: 'all',
    min_seconds: '',
    email_status: '',
  };
}

function emptySummary(): Summary {
  return {
    storage: { bytes: 0, max_bytes: 0, mailboxes: 0 },
    window: { messages: 0, bytes: 0, duration_ms: 0, mailboxes: 0, new: 0, old: 0, email_failed: 0 },
  };
}

function filterParams(f: Filters): string {
  const q = new URLSearchParams();
  if (f.from) q.set('from', f.from);
  if (f.to) q.set('to', f.to);
  if (f.q) q.set('q', f.q);
  if (f.mailbox) q.set('mailbox', f.mailbox);
  if (f.folder && f.folder !== 'all') q.set('folder', f.folder);
  if (f.min_seconds) q.set('min_seconds', f.min_seconds);
  if (f.email_status) q.set('email_status', f.email_status);
  return q.toString();
}

function fmtBytes(n: number): string {
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
  if (n < 1024 * 1024 * 1024) return `${(n / (1024 * 1024)).toFixed(1)} MB`;
  return `${(n / (1024 * 1024 * 1024)).toFixed(1)} GB`;
}

function fmtSec(ms: number): string {
  const s = Math.max(0, Math.round(ms / 1000));
  const m = Math.floor(s / 60);
  const r = s % 60;
  return m > 0 ? `${m}:${String(r).padStart(2, '0')}` : `0:${String(r).padStart(2, '0')}`;
}

type SortKey = 'when' | 'len' | 'size';

function IconDownload() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M12 3a1 1 0 0 1 1 1v8.6l2.3-2.3a1 1 0 1 1 1.4 1.4l-4 4a1 1 0 0 1-1.4 0l-4-4a1 1 0 1 1 1.4-1.4L11 12.6V4a1 1 0 0 1 1-1Zm-7 14a1 1 0 0 1 1 1v1h12v-1a1 1 0 1 1 2 0v2a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1v-2a1 1 0 0 1 1-1Z" />
    </svg>
  );
}

function IconTrash() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path fill="currentColor" d="M9 3a1 1 0 0 0-1 1v1H5a1 1 0 0 0 0 2h1v11a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2V7h1a1 1 0 1 0 0-2h-3V4a1 1 0 0 0-1-1H9Zm2 2h2v1h-2V5Zm-2 4a1 1 0 0 1 1 1v7a1 1 0 1 1-2 0v-7a1 1 0 0 1 1-1Zm6 0a1 1 0 0 1 1 1v7a1 1 0 1 1-2 0v-7a1 1 0 0 1 1-1Z" />
    </svg>
  );
}

function sortHint(t: (k: string) => string, col: SortKey, dir: 'asc' | 'desc'): string {
  if (col === 'when') return dir === 'desc' ? t('sort.newest') : t('sort.oldest');
  if (col === 'len') return dir === 'desc' ? t('sort.longest') : t('sort.shortest');
  return dir === 'desc' ? t('sort.largest') : t('sort.smallest');
}

function SortHead({
  label,
  col,
  sort,
  dir,
  onSort,
  t,
}: {
  label: string;
  col: SortKey;
  sort: SortKey;
  dir: 'asc' | 'desc';
  onSort: (col: SortKey) => void;
  t: (k: string) => string;
}) {
  const active = sort === col;
  return (
    <button
      type="button"
      className={`vm-sort${active ? ' is-active' : ''}`}
      title={sortHint(t, col, active ? dir : 'desc')}
      aria-label={`${label}. ${sortHint(t, col, active ? dir : 'desc')}`}
      onClick={() => onSort(col)}
    >
      {label}
      <span className="vm-sort__mark" aria-hidden>
        {active ? (dir === 'asc' ? '↑' : '↓') : '↕'}
      </span>
    </button>
  );
}

type Message = {
  id: string;
  mailbox_id: string;
  extension_number?: string | null;
  extension_name?: string | null;
  caller_id: string;
  caller_name: string;
  duration_ms: number;
  folder: string;
  is_new: boolean;
  email_status: string;
  received_at: string | null;
  audio_url: string;
};

type EmailDraft = {
  saved: boolean;
  subject: string;
  body_text: string;
  body_html: string | null;
};

type Variable = { key: string; label: string; example: string };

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

async function fetchAudioBlob(url: string): Promise<Blob> {
  const res = await fetch(url, { credentials: 'same-origin' });
  if (!res.ok) throw new Error('audio_fetch_failed');
  return res.blob();
}

export function VoicemailPage() {
  const t = useT('voicemail');
  const [tab, setTab] = useState<PageTab>('messages');

  return (
    <Page title={t('page.title')} lede={t('page.lede')}>
      <Tabs
        aria-label={t('aria-label.voicemail_sections')}
        tabs={[
          { id: 'messages', label: t('tab.report') },
          { id: 'settings', label: t('tab.settings') },
          { id: 'email', label: t('tab.email') },
        ]}
        current={tab}
        onChange={(id) => setTab(id as PageTab)}
      />
      <TabPanel id="messages" current={tab}>
        <MessagesPanel />
      </TabPanel>
      <TabPanel id="settings" current={tab}>
        <SettingsPanel />
      </TabPanel>
      <TabPanel id="email" current={tab}>
        <EmailPanel />
      </TabPanel>
    </Page>
  );
}

function MessagesPanel() {
  const t = useT('voicemail');
  const toast = useToast();
  const [draft, setDraft] = useState<Filters>(defaultFilters);
  const [applied, setApplied] = useState<Filters>(defaultFilters);
  const [preset, setPreset] = useState<PresetKey | ''>('7d');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(25);
  const [sort, setSort] = useState<SortKey>('when');
  const [dir, setDir] = useState<'asc' | 'desc'>('desc');
  const [rows, setRows] = useState<ReportRow[]>([]);
  const [total, setTotal] = useState<number | null>(0);
  const [pageCount, setPageCount] = useState<number | null>(1);
  const [hasMore, setHasMore] = useState(false);
  const [summary, setSummary] = useState<Summary>(emptySummary);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [picked, setPicked] = useState<string[]>([]);
  const [pendingIds, setPendingIds] = useState<string[] | null>(null);

  const qs = filterParams(applied);

  const load = useCallback(async () => {
    setLoading(true);
    const extra = qs ? `${qs}&` : '';
    const [rep, sum] = await Promise.all([
      api('GET', `/api/v1/voicemail/report?${extra}page=${page}&per_page=${perPage}&sort=${sort}&dir=${dir}`),
      api('GET', `/api/v1/voicemail/summary?${qs}`),
    ]);
    setLoading(false);
    if (!rep.ok) {
      setError(t('error.select_tenant'));
      setRows([]);
      setSummary(emptySummary);
      return;
    }
    setError(null);
    setRows(Array.isArray(rep.data.items) ? (rep.data.items as ReportRow[]) : []);
    setPicked([]);
    setTotal(typeof rep.data.total === 'number' ? rep.data.total : null);
    setPageCount(typeof rep.data.page_count === 'number' ? rep.data.page_count : null);
    setHasMore(Boolean(rep.data.has_more));
    if (sum.ok) {
      setSummary({
        ...emptySummary(),
        ...(sum.data as Partial<Summary>),
        storage: { ...emptySummary().storage, ...((sum.data as Summary).storage ?? {}) },
        window: { ...emptySummary().window, ...((sum.data as Summary).window ?? {}) },
      });
    }
  }, [page, perPage, qs, sort, dir, t]);

  useEffect(() => {
    void load();
  }, [load]);

  function applyFilters(next: Partial<Filters>, nextPreset: PresetKey | '', from?: Filters): void {
    const merged = { ...(from ?? draft), ...next };
    setDraft(merged);
    setApplied(merged);
    setPreset(nextPreset);
    setPage(1);
  }

  function applyPreset(key: PresetKey): void {
    const range = presetRange(key);
    applyFilters({ ...range }, key);
  }

  function applyFolder(folder: string): void {
    applyFilters({ folder: applied.folder === folder ? 'all' : folder }, preset, applied);
  }

  function applyEmailFailed(): void {
    applyFilters({ email_status: applied.email_status === 'failed' ? '' : 'failed' }, preset, applied);
  }

  function applySort(col: SortKey): void {
    if (sort === col) {
      setDir((d) => (d === 'desc' ? 'asc' : 'desc'));
    } else {
      setSort(col);
      setDir('desc');
    }
    setPage(1);
  }

  async function download(row: ReportRow) {
    setBusy(row.id);
    try {
      const blob = await fetchAudioBlob(row.audio_url);
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = `voicemail-${row.extension_number || 'box'}-${row.caller_id || row.id}.wav`;
      a.click();
      URL.revokeObjectURL(url);
      toast.success(t('toast.download_started'));
    } catch {
      toast.error(t('toast.download_failed'));
    }
    setBusy(null);
  }

  async function confirmDelete(ids: string[]): Promise<void> {
    if (ids.length === 0) return;
    setBusy('bulk');
    const res = await api('DELETE', '/api/v1/voicemail/messages', { ids });
    setBusy(null);
    if (!res.ok) {
      toast.error(t('toast.action_failed'));
      return;
    }
    toast.success(t('toast.deleted'));
    setPicked([]);
    await load();
  }

  function togglePick(id: string, on: boolean): void {
    setPicked((prev) => (on ? (prev.includes(id) ? prev : [...prev, id]) : prev.filter((x) => x !== id)));
  }

  function togglePickAll(on: boolean): void {
    setPicked(on ? rows.map((r) => r.id) : []);
  }

  async function exportCsv(): Promise<void> {
    try {
      const extra = qs ? `${qs}&` : '';
      const res = await axFetch(`/api/v1/voicemail/export?${extra}sort=${sort}&dir=${dir}`);
      if (!res.ok) {
        throw new Error('export_failed');
      }
      const blob = await res.blob();
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = 'voicemail.csv';
      a.click();
      URL.revokeObjectURL(url);
    } catch {
      toast.error(t('toast.export_failed'));
    }
  }

  const win = summary.window;
  const storage = summary.storage;

  return (
    <section className={`vm-reports${loading ? ' is-loading' : ''}`}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <form
        className="vm-reports__toolbar"
        onSubmit={(e: FormEvent) => {
          e.preventDefault();
          applyFilters({}, '');
        }}
      >
        <div className="vm-reports__top">
          <div className="vm-reports__presets" role="group" aria-label={t('aria.date_range')}>
            {PRESETS.map((p) => (
              <button
                key={p.key}
                type="button"
                className={`vm-chip${preset === p.key ? ' is-active' : ''}`}
                onClick={() => applyPreset(p.key)}
              >
                {t(p.labelKey)}
              </button>
            ))}
          </div>
          <div className="vm-reports__actions">
            <Button type="submit">{t('action.apply')}</Button>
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
            <Button type="button" variant="secondary" onClick={() => void exportCsv()}>
              {t('action.export')}
            </Button>
          </div>
        </div>
        <div className="vm-reports__fields">
          <label>
            <span>{t('filter.from')}</span>
            <input type="datetime-local" value={draft.from} onChange={(e) => setDraft({ ...draft, from: e.target.value })} />
          </label>
          <label>
            <span>{t('filter.to')}</span>
            <input type="datetime-local" value={draft.to} onChange={(e) => setDraft({ ...draft, to: e.target.value })} />
          </label>
          <label>
            <span>{t('filter.mailbox')}</span>
            <input
              value={draft.mailbox}
              onChange={(e) => setDraft({ ...draft, mailbox: e.target.value.replace(/\s+/g, '') })}
              placeholder={t('filter.mailbox_ph')}
              inputMode="numeric"
              autoComplete="off"
            />
          </label>
          <label>
            <span>{t('filter.search')}</span>
            <input
              value={draft.q}
              onChange={(e) => setDraft({ ...draft, q: e.target.value })}
              placeholder={t('filter.search_ph')}
            />
          </label>
          <label>
            <span>{t('filter.min_seconds')}</span>
            <input
              type="number"
              min={0}
              value={draft.min_seconds}
              onChange={(e) => setDraft({ ...draft, min_seconds: e.target.value })}
            />
          </label>
          <label>
            <span>{t('filter.email')}</span>
            <select value={draft.email_status} onChange={(e) => setDraft({ ...draft, email_status: e.target.value })}>
              <option value="">{t('filter.email_all')}</option>
              <option value="sent">{t('filter.email_sent')}</option>
              <option value="failed">{t('filter.email_failed')}</option>
              <option value="skipped">{t('filter.email_skipped')}</option>
            </select>
          </label>
        </div>
      </form>

      <div className="vm-reports__kpis">
        <div className="vm-kpi">
          <span className="vm-kpi__label">{t('kpi.storage')}</span>
          <strong className="vm-kpi__value">{fmtBytes(storage.bytes)}</strong>
          <span className="vm-kpi__hint">
            {t('kpi.storage_hint', { n: String(storage.mailboxes), cap: fmtBytes(storage.max_bytes) })}
          </span>
        </div>
        <button
          type="button"
          className={`vm-kpi vm-kpi--btn${applied.folder === 'all' && applied.email_status === '' ? ' is-active' : ''}`}
          onClick={() => applyFilters({ folder: 'all', email_status: '' }, preset, applied)}
        >
          <span className="vm-kpi__label">{t('kpi.messages')}</span>
          <strong className="vm-kpi__value">{win.messages}</strong>
          <span className="vm-kpi__hint">{fmtSec(win.duration_ms)}</span>
        </button>
        <button
          type="button"
          className={`vm-kpi vm-kpi--btn${applied.folder === 'inbox' ? ' is-active' : ''}`}
          onClick={() => applyFolder('inbox')}
        >
          <span className="vm-kpi__label">{t('kpi.new')}</span>
          <strong className="vm-kpi__value">{win.new}</strong>
        </button>
        <button
          type="button"
          className={`vm-kpi vm-kpi--btn${applied.folder === 'old' ? ' is-active' : ''}`}
          onClick={() => applyFolder('old')}
        >
          <span className="vm-kpi__label">{t('kpi.old')}</span>
          <strong className="vm-kpi__value">{win.old}</strong>
        </button>
        <button
          type="button"
          className={`vm-kpi vm-kpi--btn${applied.email_status === 'failed' ? ' is-active' : ''}`}
          onClick={applyEmailFailed}
        >
          <span className="vm-kpi__label">{t('kpi.email_failed')}</span>
          <strong className="vm-kpi__value">{win.email_failed}</strong>
        </button>
      </div>

      <div className="vm-list-head">
        <h2>{t('list.title')}</h2>
        <div className="vm-list-head__tools">
          <Button type="button" variant="danger" disabled={picked.length === 0 || busy === 'bulk'} onClick={() => setPendingIds(picked)}>
            {t('action.delete_selected')}
          </Button>
          <label className="vm-page-size">
            <span>{t('filter.per_page')}</span>
            <select
              value={perPage}
              onChange={(e) => {
                setPerPage(Number(e.target.value));
                setPage(1);
              }}
            >
              <option value={25}>25</option>
              <option value={50}>50</option>
              <option value={100}>100</option>
            </select>
          </label>
        </div>
      </div>
      {rows.length === 0 && !error ? (
        <EmptyState title={t('report.empty')}>{t('report.empty_hint')}</EmptyState>
      ) : (
        <Table
          className="ax-table-compact"
          columns={[
            {
              key: 'pick',
              className: 'ax-col-check',
              header: (
                <input
                  type="checkbox"
                  checked={rows.length > 0 && picked.length === rows.length}
                  ref={(el) => {
                    if (el) el.indeterminate = picked.length > 0 && picked.length < rows.length;
                  }}
                  onChange={(e) => togglePickAll(e.target.checked)}
                  aria-label={t('action.select_all')}
                />
              ),
            },
            {
              key: 'when',
              header: <SortHead label={t('col.when')} col="when" sort={sort} dir={dir} onSort={applySort} t={t} />,
            },
            { key: 'mailbox', header: t('col.mailbox') },
            { key: 'from', header: t('col.from') },
            {
              key: 'len',
              header: <SortHead label={t('col.duration')} col="len" sort={sort} dir={dir} onSort={applySort} t={t} />,
            },
            {
              key: 'size',
              header: <SortHead label={t('col.size')} col="size" sort={sort} dir={dir} onSort={applySort} t={t} />,
            },
            { key: 'play', header: t('col.play'), className: 'vm-col-play' },
            { key: 'actions', header: t('col.actions'), className: 'vm-col-actions' },
          ]}
          rows={rows.map((row) => ({
            key: row.id,
            pick: (
              <input
                type="checkbox"
                checked={picked.includes(row.id)}
                onChange={(e) => togglePick(row.id, e.target.checked)}
                aria-label={row.id}
              />
            ),
            when: fmtWhen(row.received_at),
            mailbox: row.extension_name
              ? `${row.extension_number ?? ''} ${row.extension_name}`.trim()
              : row.extension_number || '—',
            from: (
              <span>
                {row.caller_name || row.caller_id || t('caller.unknown')}
                {row.caller_name && row.caller_id ? <code className="vm-cid">{row.caller_id}</code> : null}
              </span>
            ),
            len: fmtSec(row.duration_ms),
            size: fmtBytes(row.bytes ?? 0),
            play: (
              <AudioPlayer className="vm-player" fetchUrl={row.audio_url} durationMs={row.duration_ms} />
            ),
            actions: (
              <div className="ax-row-actions">
                <button
                  type="button"
                  className="vm-icon-btn"
                  disabled={busy === row.id}
                  title={t('action.download')}
                  aria-label={t('action.download')}
                  onClick={() => void download(row)}
                >
                  <IconDownload />
                </button>
                <button
                  type="button"
                  className="vm-icon-btn vm-icon-btn--danger"
                  disabled={busy === row.id}
                  title={t('action.delete')}
                  aria-label={t('action.delete')}
                  onClick={() => setPendingIds([row.id])}
                >
                  <IconTrash />
                </button>
              </div>
            ),
          }))}
        />
      )}
      <Pagination
        page={page}
        pageCount={pageCount ?? undefined}
        hasMore={hasMore}
        total={total}
        perPage={perPage}
        onPage={setPage}
      />
      {pendingIds && pendingIds.length > 0 ? (
        <Confirm
          title={pendingIds.length === 1 ? t('confirm.delete_title') : t('confirm.delete_bulk_title')}
          body={
            pendingIds.length === 1
              ? t('confirm.delete_body')
              : t('confirm.delete_bulk_body', { n: String(pendingIds.length) })
          }
          confirmLabel={t('action.delete')}
          danger
          onCancel={() => setPendingIds(null)}
          onConfirm={() => {
            const ids = pendingIds;
            setPendingIds(null);
            void confirmDelete(ids);
          }}
        />
      ) : null}
    </section>
  );
}

function optBool(opts: Record<string, unknown>, key: string, fallback = false): boolean {
  if (!(key in opts)) return fallback;
  return Boolean(opts[key]);
}

type TenantSettings = {
  retain_policy: string;
  max_messages: number;
  max_message_secs: number;
  options: Record<string, unknown>;
  mailbox_count: number;
};

const EMPTY_SETTINGS: TenantSettings = {
  retain_policy: 'keep',
  max_messages: 100,
  max_message_secs: 180,
  options: {
    say_caller_id: false,
    play_envelope: true,
    say_duration: true,
    say_duration_min_minutes: 2,
    review_before_save: false,
    operator_escape: false,
    move_heard: true,
    temp_greeting_warn: true,
    volgain: 0,
    force_greeting: false,
    next_after_cmd: false,
    min_secs: 0,
    max_silence: 10,
    skip_ms: 3000,
    max_greet: 60,
  },
  mailbox_count: 0,
};

function SettingsPanel() {
  const t = useT('voicemail');
  const toast = useToast();
  const [settings, setSettings] = useState<TenantSettings>(EMPTY_SETTINGS);
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  async function load() {
    const st = await api('GET', '/api/v1/voicemail/settings');
    if (!st.ok) {
      setError('Select a tenant to manage voicemail settings');
      setSettings(EMPTY_SETTINGS);
      return;
    }
    setError(null);
    const raw = (st.data.settings ?? {}) as Partial<TenantSettings>;
    setSettings({
      ...EMPTY_SETTINGS,
      ...raw,
      options: { ...EMPTY_SETTINGS.options, ...(raw.options ?? {}) },
    });
  }

  useEffect(() => {
    void load();
  }, []);

  function patch<K extends keyof TenantSettings>(key: K, value: TenantSettings[K]) {
    setSettings((prev) => ({ ...prev, [key]: value }));
  }

  function patchOpt(key: string, value: unknown) {
    setSettings((prev) => ({ ...prev, options: { ...prev.options, [key]: value } }));
  }

  async function save() {
    if (settings.mailbox_count < 1) return;
    setSaving(true);
    const res = await api('PUT', '/api/v1/voicemail/settings', {
      retain_policy: settings.retain_policy,
      max_messages: settings.max_messages,
      max_message_secs: settings.max_message_secs,
      options: settings.options,
    });
    setSaving(false);
    if (!res.ok) {
      toast.error(t('toast.save_failed'));
      return;
    }
    toast.success(t('toast.saved'));
    await load();
  }

  function onSave(e: FormEvent) {
    e.preventDefault();
    void save();
  }

  if (error) {
    return <Alert tone="danger">{error}</Alert>;
  }

  if (settings.mailbox_count < 1) {
    return (
      <Panel title={t('page.title_2')}>
        <EmptyState title={t('page.title_3')}>
          Enable voicemail on an extension first. These Asterisk mailbox options then apply to every mailbox in this
          tenant. Email mode is set per extension.
        </EmptyState>
      </Panel>
    );
  }

  return (
    <div className="vm-settings">
      <PanelGrid>
        <Panel title={t('page.title_4')}>
          <form onSubmit={onSave}>
          <Fields>
            <Field
              name="max_messages"
              label={t('label.max_messages')}
              help={t('help.how_many_messages_each_mailbox_may_keep_asterisk')}
            >
              <input
                type="number"
                min={0}
                max={9999}
                value={settings.max_messages}
                onChange={(e) => patch('max_messages', Number(e.target.value))}
              />
            </Field>
            <Field
              name="max_secs"
              label={t('label.max_message_duration_sec')}
              help={t('help.longest_recording_a_caller_can_leave_asterisk_de')}
            >
              <input
                type="number"
                min={1}
                value={settings.max_message_secs}
                onChange={(e) => patch('max_message_secs', Number(e.target.value))}
              />
            </Field>
            <Field
              name="min_secs"
              label={t('label.min_message_duration_sec')}
              help={t('help.discard_recordings_shorter_than_this_asterisk_de')}
            >
              <input
                type="number"
                min={0}
                value={Number(settings.options.min_secs ?? 0)}
                onChange={(e) => patchOpt('min_secs', Number(e.target.value))}
              />
            </Field>
            <Field
              name="max_greet"
              label={t('label.max_greeting_duration_sec')}
              help={t('help.longest_personal_greeting_a_user_may_record_aste')}
            >
              <input
                type="number"
                min={1}
                value={Number(settings.options.max_greet ?? 60)}
                onChange={(e) => patchOpt('max_greet', Number(e.target.value))}
              />
            </Field>
            <Field
              name="maxsilence"
              label={t('label.max_silence_sec')}
              help={t('help.stop_recording_after_this_many_seconds_of_silenc')}
            >
              <input
                type="number"
                min={0}
                value={Number(settings.options.max_silence ?? 10)}
                onChange={(e) => patchOpt('max_silence', Number(e.target.value))}
              />
            </Field>
            <Field
              name="retain"
              label={t('label.after_successful_email')}
              help={t('help.keep_the_message_in_the_inbox_or_delete_it_after')}
            >
              <select value={settings.retain_policy} onChange={(e) => patch('retain_policy', e.target.value)}>
                <option value="keep">Keep message</option>
                <option value="delete_after_success">Delete after success</option>
              </select>
            </Field>
          </Fields>
          <div className="vm-tile-save">
            <Button type="submit" variant="primary" disabled={saving}>
              {saving ? t('action.saving') : t('action.save')}
            </Button>
          </div>
          </form>
        </Panel>

        <Panel title={t('page.title_5')}>
          <form onSubmit={onSave}>
          <Fields compact>
            <Field
              name="saycid"
              label={t('label.say_caller_id')}
              help={t('help.speak_the_caller_number_before_the_message_off_b')}
            >
              <Toggle
                checked={optBool(settings.options, 'say_caller_id')}
                onChange={(next) => patchOpt('say_caller_id', next)}
              />
            </Field>
            <Field
              name="envelope"
              label={t('label.play_envelope')}
              help={t('help.play_date_and_time_before_each_message_on_by_def')}
            >
              <Toggle
                checked={optBool(settings.options, 'play_envelope', true)}
                onChange={(next) => patchOpt('play_envelope', next)}
              />
            </Field>
            <Field
              name="saydur"
              label={t('label.say_duration')}
              help={t('help.announce_how_long_the_message_is_on_by_default_i')}
            >
              <Toggle
                checked={optBool(settings.options, 'say_duration', true)}
                onChange={(next) => patchOpt('say_duration', next)}
              />
            </Field>
            <Field
              name="saydurm"
              label={t('label.say_duration_after_min')}
              help={t('help.only_announce_duration_when_the_message_is_at_le')}
            >
              <input
                type="number"
                min={1}
                value={Number(settings.options.say_duration_min_minutes ?? 2)}
                onChange={(e) => patchOpt('say_duration_min_minutes', Number(e.target.value))}
              />
            </Field>
            <Field
              name="moveheard"
              label={t('label.move_heard_messages')}
              help={t('help.after_listening_move_the_message_to_the_old_fold')}
            >
              <Toggle
                checked={optBool(settings.options, 'move_heard', true)}
                onChange={(next) => patchOpt('move_heard', next)}
              />
            </Field>
            <Field
              name="nextcmd"
              label={t('label.next_after_command')}
              help={t('help.after_delete_or_save_jump_straight_to_the_next_m')}
            >
              <Toggle
                checked={optBool(settings.options, 'next_after_cmd')}
                onChange={(next) => patchOpt('next_after_cmd', next)}
              />
            </Field>
          </Fields>
          <div className="vm-tile-save">
            <Button type="submit" variant="primary" disabled={saving}>
              {saving ? t('action.saving') : t('action.save')}
            </Button>
          </div>
          </form>
        </Panel>

        <Panel title={t('page.title_6')}>
          <form onSubmit={onSave}>
          <Fields compact>
            <Field
              name="review"
              label={t('label.review_before_save')}
              help={t('help.let_the_caller_listen_and_re_record_before_the_m')}
            >
              <Toggle
                checked={optBool(settings.options, 'review_before_save')}
                onChange={(next) => patchOpt('review_before_save', next)}
              />
            </Field>
            <Field
              name="operator"
              label={t('label.operator_escape')}
              help={t('help.allow_the_caller_to_press_0_to_reach_an_operator')}
            >
              <Toggle
                checked={optBool(settings.options, 'operator_escape')}
                onChange={(next) => patchOpt('operator_escape', next)}
              />
            </Field>
            <Field
              name="tempwarn"
              label={t('label.temp_greeting_warning')}
              help={t('help.remind_mailbox_owners_when_a_temporary_greeting_')}
            >
              <Toggle
                checked={optBool(settings.options, 'temp_greeting_warn', true)}
                onChange={(next) => patchOpt('temp_greeting_warn', next)}
              />
            </Field>
            <Field
              name="forcegreet"
              label={t('label.force_greetings')}
              help={t('help.require_a_recorded_greeting_before_the_mailbox_c')}
            >
              <Toggle
                checked={optBool(settings.options, 'force_greeting')}
                onChange={(next) => patchOpt('force_greeting', next)}
              />
            </Field>
            <Field
              name="skipms"
              label={t('label.skip_step_ms')}
              help={t('help.how_far_rewind_fast_forward_jumps_during_playbac')}
            >
              <input
                type="number"
                min={0}
                step={100}
                value={Number(settings.options.skip_ms ?? 3000)}
                onChange={(e) => patchOpt('skip_ms', Number(e.target.value))}
              />
            </Field>
            <Field
              name="volgain"
              label={t('label.volume_gain')}
              help={t('help.boost_or_reduce_recording_level_typically_4_to_4')}
            >
              <input
                type="number"
                step={0.5}
                value={Number(settings.options.volgain ?? 0)}
                onChange={(e) => patchOpt('volgain', Number(e.target.value))}
              />
            </Field>
          </Fields>
          <div className="vm-tile-save">
            <Button type="submit" variant="primary" disabled={saving}>
              {saving ? t('action.saving') : t('action.save')}
            </Button>
          </div>
          </form>
        </Panel>
      </PanelGrid>
    </div>
  );
}

function EmailPanel() {
  const t = useT('voicemail');
  const toast = useToast();
  const [edit, setEdit] = useState<EmailDraft | null>(null);
  const [vars, setVars] = useState<Variable[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [preview, setPreview] = useState<{ subject: string; body_text: string; body_html?: string | null } | null>(
    null,
  );
  const [busy, setBusy] = useState(false);
  const [editorKey, setEditorKey] = useState(0);
  const editorRef = useRef<RichTextEditorHandle | null>(null);

  async function load() {
    const res = await api('GET', '/api/v1/voicemail/templates');
    if (!res.ok) {
      setError(t('error.select_org'));
      setEdit(null);
      return;
    }
    setError(null);
    const email = res.data.email as EmailDraft | undefined;
    if (!email || typeof email.subject !== 'string') {
      setError(t('error.select_org'));
      setEdit(null);
      return;
    }
    setVars(Array.isArray(res.data.variables) ? (res.data.variables as Variable[]) : []);
    setEdit({
      saved: Boolean(email.saved),
      subject: email.subject,
      body_text: email.body_text ?? '',
      body_html: email.body_html ?? null,
    });
    setEditorKey((n) => n + 1);
    setPreview(null);
  }

  useEffect(() => {
    void load();
  }, []);

  function insertVar(key: string) {
    editorRef.current?.insertText(`{{${key}}}`);
  }

  function onBodyHtml(html: string) {
    setEdit((prev) =>
      prev
        ? {
            ...prev,
            body_html: html,
            body_text: htmlToPlain(html),
          }
        : prev,
    );
  }

  async function save() {
    if (!edit) return;
    setBusy(true);
    const html = edit.body_html?.trim() ? edit.body_html : toEditorHtml(null, edit.body_text);
    const res = await api('PUT', '/api/v1/voicemail/templates', {
      subject: edit.subject,
      body_text: htmlToPlain(html),
      body_html: html,
    });
    setBusy(false);
    if (!res.ok) {
      toast.error(t('toast.could_not_save_email'));
      return;
    }
    toast.success(t('toast.email_saved'));
    await load();
  }

  async function doPreview() {
    if (!edit) return;
    const html = edit.body_html?.trim() ? edit.body_html : toEditorHtml(null, edit.body_text);
    const res = await api('POST', '/api/v1/voicemail/templates/preview', {
      subject: edit.subject,
      body_text: htmlToPlain(html),
      body_html: html,
    });
    if (!res.ok) {
      toast.error(t('toast.preview_failed'));
      return;
    }
    setPreview(res.data.preview as { subject: string; body_text: string; body_html?: string | null });
  }

  return (
    <>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <Panel title={t('page.email_title')}>
        <p className="vm-muted">{t('page.email_help')}</p>
        {edit && !error ? (
          <>
            <Fields>
              <Field name="subject" label={t('label.subject')}>
                <input
                  value={edit.subject}
                  onChange={(e) => setEdit({ ...edit, subject: e.target.value })}
                />
              </Field>
              <Field name="body" label={t('label.body')} help={t('help.format_with_fonts_and_colour_variables_like_call')}>
                <RichTextEditor
                  key={editorKey}
                  className="vm-email-editor"
                  ref={editorRef}
                  value={toEditorHtml(edit.body_html, edit.body_text)}
                  onChange={onBodyHtml}
                  placeholder={t('placeholder.write_the_email_body')}
                  aria-label={t('aria-label.email_body')}
                />
              </Field>
            </Fields>
            <div className="vm-vars" aria-label={t('aria-label.insert_variable')}>
              {vars.map((v) => (
                <button key={v.key} type="button" title={v.example} onClick={() => insertVar(v.key)}>
                  {`{{${v.key}}}`}
                </button>
              ))}
            </div>
            <div className="vm-tpl-actions">
              <Button variant="primary" disabled={busy} onClick={() => void save()}>
                {busy ? t('action.saving') : t('action.save')}
              </Button>
              <Button variant="secondary" disabled={busy} onClick={() => void doPreview()}>
                {t('action.preview')}
              </Button>
            </div>
            {preview ? (
              <div className="vm-preview">
                <strong>{preview.subject}</strong>
                {preview.body_html ? (
                  <div
                    className="vm-preview__html"
                    dangerouslySetInnerHTML={{ __html: preview.body_html }}
                  />
                ) : (
                  <>
                    {'\n\n'}
                    {preview.body_text}
                  </>
                )}
              </div>
            ) : null}
          </>
        ) : null}
      </Panel>
    </>
  );
}
