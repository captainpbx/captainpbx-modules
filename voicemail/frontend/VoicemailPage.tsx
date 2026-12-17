import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import { api, axFetch } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  AudioPlayer,
  Button,
  CellSub,
  CellTitle,
  Confirm,
  DataTable,
  EmptyState,
  Field,
  Fields,
  FilterBar,
  FilterInput,
  FilterSelect,
  Metric,
  Page,
  Panel,
  PanelGrid,
  RangeBar,
  ReportFrame,
  RichTextEditor,
  SearchBox,
  TabPanel,
  Tabs,
  Toggle,
  htmlToPlain,
  toEditorHtml,
  useToast,
  type DataColumn,
  type FilterChip,
  type RichTextEditorHandle,
} from '@captaincore/ui';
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

  function applyFilters(next: Partial<Filters>, nextPreset: PresetKey | ''): void {
    const merged = { ...applied, ...next };
    setApplied(merged);
    setPreset(nextPreset);
    setPage(1);
  }

  function applyPreset(key: PresetKey): void {
    const range = presetRange(key);
    applyFilters({ ...range }, key);
  }

  function applyFolder(folder: string): void {
    applyFilters({ folder: applied.folder === folder ? 'all' : folder }, preset);
  }

  function applyEmailFailed(): void {
    applyFilters({ email_status: applied.email_status === 'failed' ? '' : 'failed' }, preset);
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

  const filterChips: FilterChip[] =
    applied.folder === 'inbox' || applied.folder === 'old'
      ? [{ key: 'folder', label: t(applied.folder === 'inbox' ? 'kpi.new' : 'kpi.old'), onClear: () => applyFilters({ folder: 'all' }, preset) }]
      : [];
  const columns: DataColumn<ReportRow>[] = [
    {
      key: 'pick',
      label: t('action.select_all'),
      className: 'ax-col-check',
      head: (
        <input
          type="checkbox"
          checked={rows.length > 0 && picked.length === rows.length}
          ref={(el) => {
            if (el) el.indeterminate = picked.length > 0 && picked.length < rows.length;
          }}
          onChange={(event) => togglePickAll(event.target.checked)}
          aria-label={t('action.select_all')}
        />
      ),
      render: (row) => (
        <input
          type="checkbox"
          checked={picked.includes(row.id)}
          onChange={(event) => togglePick(row.id, event.target.checked)}
          aria-label={t('action.select_row', { name: row.caller_name || row.caller_id || fmtWhen(row.received_at) })}
        />
      ),
    },
    { key: 'when', label: t('col.when'), sort: 'when', render: (row) => fmtWhen(row.received_at) },
    {
      key: 'mailbox',
      label: t('col.mailbox'),
      render: (row) => (row.extension_name ? `${row.extension_number ?? ''} ${row.extension_name}`.trim() : row.extension_number || '—'),
    },
    {
      key: 'from',
      label: t('col.from'),
      render: (row) => (
        <>
          <CellTitle>{row.caller_name || row.caller_id || t('caller.unknown')}</CellTitle>
          {row.caller_name && row.caller_id ? <CellSub>{row.caller_id}</CellSub> : null}
        </>
      ),
    },
    { key: 'len', label: t('col.duration'), sort: 'len', align: 'end', render: (row) => fmtSec(row.duration_ms) },
    { key: 'size', label: t('col.size'), sort: 'size', align: 'end', render: (row) => fmtBytes(row.bytes ?? 0) },
    { key: 'play', label: t('col.play'), render: (row) => <AudioPlayer fetchUrl={row.audio_url} durationMs={row.duration_ms} /> },
    {
      key: 'actions',
      label: t('col.actions'),
      hideLabel: true,
      align: 'end',
      render: (row) => (
        <div className="ax-row-actions">
          <Button variant="ghost" viewOk disabled={busy === row.id} onClick={() => void download(row)}>
            {t('action.download')}
          </Button>
          <Button variant="danger" disabled={busy === row.id} onClick={() => setPendingIds([row.id])}>
            {t('action.delete')}
          </Button>
        </div>
      ),
    },
  ];

  return (
    <>
      <ReportFrame
        busy={loading}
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
            chips={filterChips}
            action={
              <Button viewOk onClick={() => void exportCsv()}>
                {t('action.export')}
              </Button>
            }
          >
            <FilterInput numeric label={t('filter.mailbox')} value={applied.mailbox} onChange={(mailbox) => applyFilters({ mailbox }, preset)} />
            <FilterSelect
              label={t('filter.email')}
              value={applied.email_status}
              onChange={(email_status) => applyFilters({ email_status }, preset)}
              options={[
                { value: '', label: t('filter.email_all') },
                { value: 'sent', label: t('filter.email_sent') },
                { value: 'failed', label: t('filter.email_failed') },
                { value: 'skipped', label: t('filter.email_skipped') },
              ]}
            />
            <FilterInput numeric label={t('filter.min_seconds')} value={applied.min_seconds} onChange={(min_seconds) => applyFilters({ min_seconds }, preset)} />
          </FilterBar>
        }
        metrics={
          <>
            <Metric
              label={t('kpi.storage')}
              value={fmtBytes(storage.bytes)}
              note={t('kpi.storage_hint', { n: String(storage.mailboxes), cap: fmtBytes(storage.max_bytes) })}
            />
            <Metric label={t('kpi.messages')} value={win.messages.toLocaleString()} note={fmtSec(win.duration_ms)} onClick={() => applyFilters({ folder: 'all', email_status: '' }, preset)} />
            <Metric label={t('kpi.new')} value={win.new.toLocaleString()} pressed={applied.folder === 'inbox'} onClick={() => applyFolder('inbox')} />
            <Metric label={t('kpi.old')} value={win.old.toLocaleString()} pressed={applied.folder === 'old'} onClick={() => applyFolder('old')} />
            <Metric
              label={t('kpi.email_failed')}
              value={win.email_failed.toLocaleString()}
              tone={win.email_failed > 0 ? 'danger' : 'neutral'}
              pressed={applied.email_status === 'failed'}
              onClick={applyEmailFailed}
            />
          </>
        }
      >
        <DataTable
          label={t('list.title')}
          loading={loading}
          error={error ?? undefined}
          onRetry={() => void load()}
          rows={rows}
          rowKey={(row) => row.id}
          columns={columns}
          sort={{ by: sort, dir }}
          onSort={(next) => {
            setSort(next.by as SortKey);
            setDir(next.dir);
            setPage(1);
          }}
          page={page}
          pageCount={pageCount ?? undefined}
          hasMore={hasMore}
          total={total}
          perPage={perPage}
          onPage={setPage}
          onPerPage={(size) => {
            setPerPage(size);
            setPage(1);
          }}
          empty={<EmptyState title={t('report.empty')}>{t('report.empty_hint')}</EmptyState>}
          tools={
            picked.length > 0 ? (
              <div className="ax-bulkbar">
                <span>{t('count.selected', { n: picked.length })}</span>
                <Button variant="danger" disabled={busy === 'bulk'} onClick={() => setPendingIds(picked)}>
                  {t('action.delete_selected')}
                </Button>
              </div>
            ) : undefined
          }
        />
      </ReportFrame>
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
    </>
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
      setError(t('error.select_tenant'));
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
