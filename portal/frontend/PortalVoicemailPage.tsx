import { useCallback, useEffect, useRef, useState } from 'react';
import { api, axFetch } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  AudioPlayer,
  TranscriptPanel,
  Badge,
  Button,
  Confirm,
  EmptyState,
  Page,
  Pagination,
  Spinner,
  Table,
  Tabs,
  ToolRow,
  usePageLoading,
  useToast,
} from '@captaincore/ui';
import { GreetingSlots } from '@modules/voicemail/frontend/GreetingSlots';
import '@modules/voicemail/frontend/voicemail.css';
import type { PortalVm } from './types';
import { notifyVoicemailChanged } from './voicemailEvents';

const FOLDERS = ['inbox', 'old', 'work', 'family', 'friends'] as const;
type Folder = (typeof FOLDERS)[number];
type Section = 'messages' | 'greetings';
type SortKey = 'when' | 'len' | 'size';

async function fetchAudioBlob(url: string): Promise<Blob> {
  const res = await axFetch(url);
  if (!res.ok) {
    throw new Error('audio_fetch_failed');
  }
  return res.blob();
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

function IconHeard() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M12 2a10 10 0 1 0 10 10A10 10 0 0 0 12 2Zm4.3 8.3-5 5a1 1 0 0 1-1.4 0l-2.2-2.2a1 1 0 1 1 1.4-1.4l1.5 1.5 4.3-4.3a1 1 0 1 1 1.4 1.4Z"
      />
    </svg>
  );
}

function IconUnheard() {
  return (
    <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden>
      <path
        fill="currentColor"
        d="M4 6.5A2.5 2.5 0 0 1 6.5 4h11A2.5 2.5 0 0 1 20 6.5v11a2.5 2.5 0 0 1-2.5 2.5h-11A2.5 2.5 0 0 1 4 17.5v-11Zm2.5-.5a.5.5 0 0 0-.5.5v.2l6 3.7 6-3.7V6.5a.5.5 0 0 0-.5-.5h-11Zm11.5 3.4-5.4 3.3a1 1 0 0 1-1.2 0L6 9.4V17.5a.5.5 0 0 0 .5.5h11a.5.5 0 0 0 .5-.5V9.4Z"
      />
    </svg>
  );
}

function sortHint(t: (k: string) => string, col: SortKey, dir: 'asc' | 'desc'): string {
  if (col === 'when') return dir === 'desc' ? t('vm.sort.newest') : t('vm.sort.oldest');
  if (col === 'len') return dir === 'desc' ? t('vm.sort.longest') : t('vm.sort.shortest');
  return dir === 'desc' ? t('vm.sort.largest') : t('vm.sort.smallest');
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

export function PortalVoicemailPage() {
  const t = useT('portal');
  const toast = useToast();
  const [section, setSection] = useState<Section>('messages');
  const [folder, setFolder] = useState<Folder>('inbox');
  const [rows, setRows] = useState<PortalVm[]>([]);
  const [counts, setCounts] = useState<Record<string, number>>({});
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(25);
  const [sort, setSort] = useState<SortKey>('when');
  const [dir, setDir] = useState<'asc' | 'desc'>('desc');
  const [total, setTotal] = useState(0);
  const [pageCount, setPageCount] = useState(1);
  const [hasMore, setHasMore] = useState(false);
  const [busy, setBusy] = useState<string | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const [pendingIds, setPendingIds] = useState<string[] | null>(null);
  const [picked, setPicked] = useState<string[]>([]);
  const marked = useRef<Set<string>>(new Set());
  const folderRef = useRef<Folder>(folder);
  const loadGen = useRef(0);
  const [loading, finishLoading] = usePageLoading();
  folderRef.current = folder;

  const applyList = useCallback((raw: PortalVm[], folders: Record<string, number>, target: Folder): Record<string, number> => {
    const items = Array.isArray(raw) ? raw : [];
    if (target !== 'inbox') {
      setRows(items);
      setCounts(folders);
      return folders;
    }
    const apiIds = new Set(items.map((m) => m.id));
    for (const id of [...marked.current]) {
      if (!apiIds.has(id)) {
        marked.current.delete(id);
      }
    }
    const hidden = items.filter((m) => marked.current.has(m.id));
    const visible = items.filter((m) => !marked.current.has(m.id));
    const next = {
      ...folders,
      inbox: Math.max(0, (folders.inbox ?? items.length) - hidden.length),
      old: (folders.old ?? 0) + hidden.length,
    };
    setRows(visible);
    setCounts(next);
    return next;
  }, []);

  const load = useCallback(async (nextFolder?: Folder): Promise<Record<string, number>> => {
    const target = nextFolder ?? folderRef.current;
    const gen = ++loadGen.current;
    setRefreshing(true);
    try {
      const q = new URLSearchParams();
      q.set('folder', target);
      q.set('page', String(page));
      q.set('per_page', String(perPage));
      q.set('sort', sort);
      q.set('dir', dir);
      const res = await api('GET', `/api/v1/voicemail/messages?${q.toString()}`);
      if (gen !== loadGen.current) {
        return {};
      }
      if (!res.ok) {
        setRows([]);
        setCounts({});
        setTotal(0);
        setPageCount(1);
        setHasMore(false);
        return {};
      }
      const items = (res.data.messages ?? []) as PortalVm[];
      const nextCounts = res.data.folders;
      const folders = nextCounts && typeof nextCounts === 'object' ? (nextCounts as Record<string, number>) : {};
      setTotal(typeof res.data.total === 'number' ? res.data.total : items.length);
      setPageCount(typeof res.data.page_count === 'number' ? res.data.page_count : 1);
      setHasMore(Boolean(res.data.has_more));
      return applyList(items, folders, target);
    } finally {
      if (gen === loadGen.current) {
        setRefreshing(false);
        finishLoading();
      }
    }
  }, [applyList, dir, finishLoading, page, perPage, sort]);

  useEffect(() => {
    void load(folder);
  }, [folder, load]);

  useEffect(() => {
    function onVoicemail(): void {
      void load(folderRef.current);
    }
    window.addEventListener('captain:voicemail:deposited', onVoicemail);
    return () => window.removeEventListener('captain:voicemail:deposited', onVoicemail);
  }, [load]);

  async function act(id: string, method: string, path: string, body: Record<string, unknown> | undefined, okMsg: string): Promise<void> {
    setBusy(id);
    const res = await api(method, path, body);
    setBusy(null);
    if (!res.ok) {
      toast.error(t('vm.action_failed'));
      return;
    }
    toast.success(okMsg);
    const folders = await load();
    setPicked((prev) => prev.filter((x) => x !== id));
    notifyVoicemailChanged({ unread: folders.inbox ?? 0 });
  }

  function applyHeard(id: string): void {
    if (folderRef.current !== 'inbox') {
      notifyVoicemailChanged();
      return;
    }
    let inbox = 0;
    setRows((prev) => prev.filter((m) => m.id !== id));
    setPicked((prev) => prev.filter((x) => x !== id));
    setCounts((prev) => {
      inbox = Math.max(0, (prev.inbox ?? 1) - 1);
      return {
        ...prev,
        inbox,
        old: (prev.old ?? 0) + 1,
      };
    });
    setTotal((n) => Math.max(0, n - 1));
    notifyVoicemailChanged({ unread: inbox });
  }

  async function markHeardOnListenEnd(row: PortalVm): Promise<void> {
    if (folderRef.current !== 'inbox' || marked.current.has(row.id)) {
      return;
    }
    marked.current.add(row.id);
    const res = await api('POST', `/api/v1/voicemail/messages/${row.id}/read`, {});
    if (!res.ok) {
      marked.current.delete(row.id);
      toast.error(t('vm.action_failed'));
      return;
    }
    applyHeard(row.id);
  }

  async function download(row: PortalVm): Promise<void> {
    setBusy(row.id);
    try {
      const blob = await fetchAudioBlob(row.audio_url);
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = `voicemail-${row.caller_id || row.id}.wav`;
      a.click();
      URL.revokeObjectURL(url);
      toast.success(t('vm.download_ok'));
    } catch {
      toast.error(t('vm.download_fail'));
    }
    setBusy(null);
  }

  function applySort(col: SortKey): void {
    if (sort === col) {
      setDir((d) => (d === 'asc' ? 'desc' : 'asc'));
    } else {
      setSort(col);
      setDir('desc');
    }
    setPage(1);
  }

  function togglePick(id: string, on: boolean): void {
    setPicked((prev) => (on ? [...prev, id] : prev.filter((x) => x !== id)));
  }

  function togglePickAll(on: boolean): void {
    setPicked(on ? rows.map((r) => r.id) : []);
  }

  async function confirmDelete(ids: string[]): Promise<void> {
    setBusy('bulk');
    const res =
      ids.length === 1
        ? await api('DELETE', `/api/v1/voicemail/messages/${ids[0]}`, {})
        : await api('DELETE', '/api/v1/voicemail/messages', { ids });
    setBusy(null);
    if (!res.ok) {
      toast.error(t('vm.action_failed'));
      return;
    }
    toast.success(t('vm.deleted'));
    setPicked([]);
    const folders = await load();
    notifyVoicemailChanged({ unread: folders.inbox ?? 0 });
  }

  async function bulkAct(path: string, body: Record<string, unknown>, okMsg: string): Promise<void> {
    if (picked.length === 0) {
      return;
    }
    setBusy('bulk');
    const res = await api('POST', path, body);
    setBusy(null);
    if (!res.ok) {
      toast.error(t('vm.action_failed'));
      return;
    }
    toast.success(okMsg);
    setPicked([]);
    const folders = await load();
    notifyVoicemailChanged({ unread: folders.inbox ?? 0 });
  }

  const listBusy = loading || refreshing;
  const bulkDisabled = picked.length === 0 || busy === 'bulk';

  return (
    <Page title={t('page.voicemail')} lede={section === 'greetings' ? t('vm.greet_lede') : t('vm.lede')}>
      <Tabs
        className="portal-vm-section-tabs"
        aria-label={t('vm.sections')}
        current={section}
        onChange={(id) => setSection(id === 'greetings' ? 'greetings' : 'messages')}
        tabs={[
          { id: 'messages', label: t('vm.section.messages') },
          { id: 'greetings', label: t('vm.section.greetings') },
        ]}
      />
      {section === 'greetings' ? (
        <GreetingSlots basePath="/api/v1/voicemail/mailbox/greetings" />
      ) : (
        <>
          <ToolRow className="portal-vm-folder-row">
            <Tabs
              size="sm"
              className="portal-vm-folder-tabs"
              aria-label={t('vm.folders')}
              current={folder}
              onChange={(id) => {
                setFolder((FOLDERS as readonly string[]).includes(id) ? (id as Folder) : 'inbox');
                setPage(1);
                setPicked([]);
              }}
              tabs={FOLDERS.map((id) => ({
                id,
                label: t(`vm.folder.${id}`),
                badge: counts[id] ? counts[id] : undefined,
              }))}
            />
            <Button variant="secondary" disabled={refreshing} onClick={() => void load()}>
              {refreshing ? t('vm.refreshing') : t('vm.refresh')}
            </Button>
          </ToolRow>
          {folder === 'inbox' ? <p className="portal-vm-folder-note">{t('vm.inbox_note')}</p> : null}
          <div className="vm-list-head portal-vm-list-head">
            <h2 className="portal-vm-list-title">{t('vm.section.messages')}</h2>
            <div className="vm-list-head__tools">
              <label className="portal-vm-bulk-move">
                <span>{t('vm.move')}</span>
                <select
                  className="vm-move-select"
                  disabled={bulkDisabled}
                  value=""
                  aria-label={t('vm.move_selected')}
                  onChange={(e) => {
                    const next = e.target.value;
                    if (next === '') {
                      return;
                    }
                    void bulkAct(
                      '/api/v1/voicemail/messages/move',
                      { ids: picked, folder: next },
                      t('vm.moved'),
                    );
                  }}
                >
                  <option value="">{t('vm.move_to')}</option>
                  {FOLDERS.filter((id) => id !== folder).map((id) => (
                    <option key={id} value={id}>
                      {t(`vm.folder.${id}`)}
                    </option>
                  ))}
                </select>
              </label>
              <Button type="button" variant="secondary" disabled={bulkDisabled} onClick={() => void bulkAct('/api/v1/voicemail/messages/read', { ids: picked }, t('vm.marked_read'))}>
                {t('vm.mark_read')}
              </Button>
              <Button type="button" variant="secondary" disabled={bulkDisabled} onClick={() => void bulkAct('/api/v1/voicemail/messages/unread', { ids: picked }, t('vm.marked_unread'))}>
                {t('vm.mark_unread')}
              </Button>
              <Button type="button" variant="danger" disabled={bulkDisabled} onClick={() => setPendingIds(picked)}>
                {t('vm.delete_selected')}
              </Button>
              <label className="vm-page-size">
                <span>{t('vm.per_page')}</span>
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
          {listBusy && rows.length === 0 ? (
            <Spinner block />
          ) : rows.length === 0 ? (
            <EmptyState title={t(`vm.empty_${folder}`) === `vm.empty_${folder}` ? t('vm.empty') : t(`vm.empty_${folder}`)}>
              {t('vm.empty_hint')}
            </EmptyState>
          ) : (
            <Table
              className={`ax-table-compact${refreshing ? ' is-refreshing' : ''}`}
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
                      aria-label={t('vm.select_all')}
                    />
                  ),
                },
                {
                  key: 'when',
                  header: <SortHead label={t('vm.col.when')} col="when" sort={sort} dir={dir} onSort={applySort} t={t} />,
                },
                { key: 'from', header: t('vm.col.from') },
                {
                  key: 'len',
                  header: <SortHead label={t('vm.col.duration')} col="len" sort={sort} dir={dir} onSort={applySort} t={t} />,
                },
                {
                  key: 'size',
                  header: <SortHead label={t('vm.col.size')} col="size" sort={sort} dir={dir} onSort={applySort} t={t} />,
                },
                { key: 'play', header: t('vm.col.play'), className: 'portal-vm-col-play' },
                { key: 'move', header: t('vm.col.move'), className: 'portal-vm-col-move' },
                { key: 'actions', header: t('vm.col.actions'), className: 'vm-col-actions' },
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
                from: (
                  <span>
                    {row.caller_name || row.caller_id || t('vm.unknown')}
                    {row.caller_name && row.caller_id ? <code className="vm-cid">{row.caller_id}</code> : null}
                    {row.is_new ? (
                      <Badge tone="warn">{t('vm.unread')}</Badge>
                    ) : null}
                  </span>
                ),
                play: row.audio_url ? (
                  <div>
                    <AudioPlayer
                      className="portal-vm-player"
                      fetchUrl={row.audio_url}
                      durationMs={row.duration_ms}
                      onEnded={() => void markHeardOnListenEnd(row)}
                    />
                    <TranscriptPanel sourceType="voicemail" sourceId={row.id} />
                  </div>
                ) : (
                  <span className="portal-vm-no-audio">{t('vm.no_audio')}</span>
                ),
                len: fmtSec(row.duration_ms),
                size: fmtBytes(row.bytes ?? 0),
                move: (
                  <select
                    className="vm-move-select"
                    aria-label={t('vm.move')}
                    disabled={busy === row.id || refreshing}
                    value=""
                    title={t('vm.move')}
                    onChange={(e) => {
                      const next = e.target.value;
                      if (next === '') {
                        return;
                      }
                      void act(
                        row.id,
                        'POST',
                        `/api/v1/voicemail/messages/${row.id}/move`,
                        { folder: next },
                        t('vm.moved'),
                      );
                    }}
                  >
                    <option value="" />
                    {FOLDERS.filter((id) => id !== folder).map((id) => (
                      <option key={id} value={id}>
                        {t(`vm.folder.${id}`)}
                      </option>
                    ))}
                  </select>
                ),
                actions: (
                  <div className="ax-row-actions">
                    {row.is_new ? (
                      <button
                        type="button"
                        className="vm-icon-btn"
                        disabled={busy === row.id}
                        title={t('vm.mark_read')}
                        aria-label={t('vm.mark_read')}
                        onClick={() => void act(row.id, 'POST', `/api/v1/voicemail/messages/${row.id}/read`, {}, t('vm.marked_read'))}
                      >
                        <IconHeard />
                      </button>
                    ) : (
                      <button
                        type="button"
                        className="vm-icon-btn"
                        disabled={busy === row.id}
                        title={t('vm.mark_unread')}
                        aria-label={t('vm.mark_unread')}
                        onClick={() => void act(row.id, 'POST', `/api/v1/voicemail/messages/${row.id}/unread`, {}, t('vm.marked_unread'))}
                      >
                        <IconUnheard />
                      </button>
                    )}
                    <button
                      type="button"
                      className="vm-icon-btn"
                      disabled={busy === row.id}
                      title={t('vm.download')}
                      aria-label={t('vm.download')}
                      onClick={() => void download(row)}
                    >
                      <IconDownload />
                    </button>
                    <button
                      type="button"
                      className="vm-icon-btn vm-icon-btn--danger"
                      disabled={busy === row.id}
                      title={t('vm.delete')}
                      aria-label={t('vm.delete')}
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
            pageCount={pageCount}
            hasMore={hasMore}
            total={total}
            perPage={perPage}
            onPage={setPage}
          />
          {pendingIds && pendingIds.length > 0 ? (
            <Confirm
              title={pendingIds.length === 1 ? t('vm.delete') : t('vm.delete_selected')}
              body={
                pendingIds.length === 1
                  ? t('vm.delete_confirm')
                  : t('vm.delete_bulk_confirm', { n: String(pendingIds.length) })
              }
              confirmLabel={t('vm.delete')}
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
      )}
    </Page>
  );
}
