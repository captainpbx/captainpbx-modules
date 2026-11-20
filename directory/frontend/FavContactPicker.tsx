import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { api } from '@captaincore/api';
import { Button, Modal, Pagination, Table } from '@captaincore/ui';
import { kindClass } from './ContactEditor';
import './directory.css';

export type PickerContact = {
  ref: string;
  kind: string;
  name: string;
  number: string;
  primary_number?: string;
  team_id?: string | null;
};

export type PickerMember = {
  ref: string;
  name: string;
  number: string;
  kind?: string;
  memberId?: string;
};

type TeamOpt = { id: string; name: string };

type Labels = {
  title: string;
  directoryTitle: string;
  listTitle: string;
  hint?: string;
  searchLabel: string;
  searchPlaceholder: string;
  kindLabel: string;
  teamLabel: string;
  kindAllLabel: string;
  kindInternalLabel: string;
  kindExternalLabel: string;
  kindPrivateLabel?: string;
  teamAllLabel: string;
  colName: string;
  colNumber: string;
  colKind: string;
  addOne: string;
  addSelected: string;
  selectPage: string;
  clearPage: string;
  already: string;
  remove: string;
  emptyDirectory: string;
  emptyList: string;
  loading: string;
  done: string;
  selectedMeta: (n: number) => string;
  listMeta: (count: number, cap?: number | null) => string;
};

type Props = {
  open: boolean;
  onClose?: () => void;
  labels: Labels;
  teams: TeamOpt[];
  members: PickerMember[];
  onAdd: (refs: string[]) => Promise<void>;
  onRemove: (member: PickerMember) => Promise<void>;
  memberCap?: number | null;
  defaultTeamId?: string;
  defaultKind?: string;
  kindOptions?: Array<'internal' | 'external' | 'private'>;
  /** modal = dialog (portal); inline = embed on the page (admin) */
  variant?: 'modal' | 'inline';
};

const PAGE_SIZE = 50;

export function FavContactPicker({
  open,
  onClose,
  labels,
  teams,
  members,
  onAdd,
  onRemove,
  memberCap = null,
  defaultTeamId = '',
  defaultKind = '',
  kindOptions = ['internal', 'external'],
  variant = 'modal',
}: Props) {
  const [q, setQ] = useState('');
  const [query, setQuery] = useState('');
  const [kind, setKind] = useState(defaultKind);
  const [teamId, setTeamId] = useState(defaultTeamId);
  const [items, setItems] = useState<PickerContact[]>([]);
  const [page, setPage] = useState(1);
  const [hasMore, setHasMore] = useState(false);
  const [loading, setLoading] = useState(false);
  const [selected, setSelected] = useState<Set<string>>(new Set());
  const [busyRef, setBusyRef] = useState<string | null>(null);
  const [bulkBusy, setBulkBusy] = useState(false);
  const cursors = useRef<(string | null)[]>([null]);

  const memberByRef = useMemo(() => {
    const map = new Map<string, PickerMember>();
    for (const m of members) map.set(m.ref, m);
    return map;
  }, [members]);

  const loadPage = useCallback(
    async (pageNum: number) => {
      setLoading(true);
      const params = new URLSearchParams({ limit: String(PAGE_SIZE) });
      if (query) params.set('q', query);
      if (kind) params.set('kind', kind);
      if (teamId) params.set('team_id', teamId);
      const cursor = cursors.current[pageNum - 1] ?? null;
      if (cursor) params.set('cursor', cursor);
      const res = await api('GET', '/api/v1/directory/contacts?' + params.toString());
      setLoading(false);
      if (!res.ok) {
        setItems([]);
        setHasMore(false);
        return;
      }
      const batch = Array.isArray(res.data.items) ? (res.data.items as PickerContact[]) : [];
      setItems(batch);
      setPage(pageNum);
      const next = typeof res.data.next_cursor === 'string' ? res.data.next_cursor : null;
      setHasMore(next !== null);
      if (next) cursors.current[pageNum] = next;
      setSelected(new Set());
    },
    [query, kind, teamId],
  );

  useEffect(() => {
    if (!open) return;
    setQ('');
    setQuery('');
    setKind(defaultKind);
    setTeamId(defaultTeamId);
    setSelected(new Set());
    cursors.current = [null];
    setPage(1);
  }, [open, defaultKind, defaultTeamId]);

  useEffect(() => {
    if (!open) return;
    const timer = window.setTimeout(() => setQuery(q.trim()), 280);
    return () => window.clearTimeout(timer);
  }, [q, open]);

  useEffect(() => {
    if (!open) return;
    cursors.current = [null];
    void loadPage(1);
  }, [open, query, kind, teamId, loadPage]);

  function kindLabel(k: string): string {
    if (k === 'internal') return labels.kindInternalLabel;
    if (k === 'private') return labels.kindPrivateLabel ?? k;
    return labels.kindExternalLabel;
  }

  function toggle(ref: string, on: boolean): void {
    if (memberByRef.has(ref)) return;
    setSelected((prev) => {
      const next = new Set(prev);
      if (on) next.add(ref);
      else next.delete(ref);
      return next;
    });
  }

  function selectPage(on: boolean): void {
    setSelected((prev) => {
      const next = new Set(prev);
      for (const row of items) {
        if (memberByRef.has(row.ref)) continue;
        if (on) next.add(row.ref);
        else next.delete(row.ref);
      }
      return next;
    });
  }

  async function addRefs(refs: string[]): Promise<void> {
    const clean = refs.filter((r) => !memberByRef.has(r));
    if (clean.length === 0) return;
    setBulkBusy(true);
    try {
      await onAdd(clean);
      setSelected(new Set());
    } finally {
      setBulkBusy(false);
      setBusyRef(null);
    }
  }

  async function addOne(ref: string): Promise<void> {
    setBusyRef(ref);
    await addRefs([ref]);
  }

  async function removeOne(member: PickerMember): Promise<void> {
    setBusyRef(member.ref);
    try {
      await onRemove(member);
    } finally {
      setBusyRef(null);
    }
  }

  if (!open) return null;

  const pageSelectable = items.filter((r) => !memberByRef.has(r.ref));
  const allPageSelected = pageSelectable.length > 0 && pageSelectable.every((r) => selected.has(r.ref));

  const body = (
    <div className={variant === 'inline' ? 'dir-fav-picker dir-fav-picker--inline' : 'dir-fav-picker'}>
      {labels.hint && variant === 'inline' ? <p className="dir-fav-picker__hint">{labels.hint}</p> : null}
      <div className="dir-fav-picker__toolbar">
        <label className="dir-fav-picker__search">
          <span>{labels.searchLabel}</span>
          <input
            value={q}
            onChange={(e) => setQ(e.target.value)}
            placeholder={labels.searchPlaceholder}
            autoComplete="off"
          />
        </label>
        <label>
          <span>{labels.kindLabel}</span>
          <select value={kind} onChange={(e) => setKind(e.target.value)}>
            <option value="">{labels.kindAllLabel}</option>
            {kindOptions.includes('internal') ? <option value="internal">{labels.kindInternalLabel}</option> : null}
            {kindOptions.includes('external') ? <option value="external">{labels.kindExternalLabel}</option> : null}
            {kindOptions.includes('private') && labels.kindPrivateLabel ? (
              <option value="private">{labels.kindPrivateLabel}</option>
            ) : null}
          </select>
        </label>
        <label>
          <span>{labels.teamLabel}</span>
          <select value={teamId} onChange={(e) => setTeamId(e.target.value)}>
            <option value="">{labels.teamAllLabel}</option>
            {teams.map((team) => (
              <option key={team.id} value={team.id}>
                {team.name}
              </option>
            ))}
          </select>
        </label>
      </div>

      <div className="dir-fav-picker__actions">
        <Button type="button" variant="secondary" onClick={() => selectPage(!allPageSelected)} disabled={pageSelectable.length === 0}>
          {allPageSelected ? labels.clearPage : labels.selectPage}
        </Button>
        <Button
          type="button"
          variant="primary"
          onClick={() => void addRefs([...selected])}
          busy={bulkBusy && busyRef === null}
          disabled={selected.size === 0}
        >
          {labels.addSelected}
        </Button>
        <span className="dir-fav-picker__meta">{labels.selectedMeta(selected.size)}</span>
      </div>

      <div className="dir-fav-picker__grid">
        <section className="dir-fav-picker__pane" aria-label={labels.directoryTitle}>
          <header className="dir-fav-picker__pane-head">
            <strong>{labels.directoryTitle}</strong>
          </header>
          <div className="dir-fav-picker__table-wrap">
            <Table>
              <thead>
                <tr>
                  <th className="dir-fav-picker__check" />
                  <th>{labels.colName}</th>
                  <th>{labels.colNumber}</th>
                  <th>{labels.colKind}</th>
                  <th />
                </tr>
              </thead>
              <tbody>
                {items.length === 0 && !loading ? (
                  <tr>
                    <td colSpan={5}>{labels.emptyDirectory}</td>
                  </tr>
                ) : (
                  items.map((row) => {
                    const onList = memberByRef.has(row.ref);
                    const number = row.number || row.primary_number || '';
                    return (
                      <tr key={row.ref} className={onList ? 'is-on-list' : undefined}>
                        <td className="dir-fav-picker__check">
                          <input
                            type="checkbox"
                            checked={onList || selected.has(row.ref)}
                            disabled={onList}
                            onChange={(e) => toggle(row.ref, e.target.checked)}
                            aria-label={row.name}
                          />
                        </td>
                        <td>{row.name}</td>
                        <td className="dir-mono">{number}</td>
                        <td>
                          <span className={kindClass(row.kind)}>{kindLabel(row.kind)}</span>
                        </td>
                        <td>
                          {onList ? (
                            <span className="dir-fav-picker__badge">{labels.already}</span>
                          ) : (
                            <Button
                              type="button"
                              onClick={() => void addOne(row.ref)}
                              busy={busyRef === row.ref}
                              disabled={bulkBusy}
                            >
                              {labels.addOne}
                            </Button>
                          )}
                        </td>
                      </tr>
                    );
                  })
                )}
              </tbody>
            </Table>
          </div>
          {loading ? <p className="dir-loading">{labels.loading}</p> : null}
          <Pagination page={page} hasMore={hasMore} perPage={PAGE_SIZE} onPage={(n) => void loadPage(n)} numeric={false} />
        </section>

        <section className="dir-fav-picker__pane dir-fav-picker__pane--list" aria-label={labels.listTitle}>
          <header className="dir-fav-picker__pane-head">
            <strong>{labels.listTitle}</strong>
            <span>{labels.listMeta(members.length, memberCap)}</span>
          </header>
          <div className="dir-fav-picker__table-wrap">
            {members.length === 0 ? (
              <p className="dir-fav-picker__empty">{labels.emptyList}</p>
            ) : (
              <Table>
                <thead>
                  <tr>
                    <th>{labels.colName}</th>
                    <th>{labels.colNumber}</th>
                    <th />
                  </tr>
                </thead>
                <tbody>
                  {members.map((row) => (
                    <tr key={row.ref}>
                      <td>{row.name}</td>
                      <td className="dir-mono">{row.number || '—'}</td>
                      <td>
                        <Button
                          type="button"
                          variant="danger"
                          onClick={() => void removeOne(row)}
                          busy={busyRef === row.ref}
                        >
                          {labels.remove}
                        </Button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </Table>
            )}
          </div>
        </section>
      </div>
    </div>
  );

  if (variant === 'inline') {
    return body;
  }

  return (
    <Modal
      title={labels.title}
      hint={labels.hint}
      size="xl"
      onClose={onClose ?? (() => undefined)}
      footer={
        <>
          <span className="dir-fav-picker__meta">{labels.listMeta(members.length, memberCap)}</span>
          <Button type="button" variant="primary" onClick={onClose}>
            {labels.done}
          </Button>
        </>
      }
    >
      {body}
    </Modal>
  );
}
