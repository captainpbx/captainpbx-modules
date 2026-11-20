import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  Button,
  Confirm,
  EmptyState,
  HelpTip,
  Modal,
  Page,
  Pagination,
  Table,
  TabPanel,
  Tabs,
  usePageLoading,
  useToast,
} from '@captaincore/ui';
import {
  ContactEditor,
  contactPatch,
  contactPayload,
  contactSaveError,
  draftFromContact,
  emptyDraft,
  kindClass,
  type ContactDraft,
  type TeamOpt,
} from './ContactEditor';
import { FavContactPicker } from './FavContactPicker';
import { DEFAULT_DIR_CAPS, capsFromApi, fillLimits, type DirCaps } from './LimitsHelp';
import './directory.css';

export const routePath = '/directory';

type Contact = {
  ref: string;
  kind: string;
  name: string;
  number: string;
  primary_number?: string;
  secondary_number?: string | null;
  organization?: string | null;
  email?: string | null;
  notes?: string | null;
  team_id?: string | null;
  editable?: boolean;
  extension_id?: string | null;
  owner_user_id?: string | null;
  id?: string;
};

type DirectoryPageProps = {
  onGo?: (path: string) => void;
};

type ListRow = {
  id: string;
  name: string;
  list_type: string;
  member_count: number;
  team_id?: string | null;
  is_starter?: boolean;
  starter_kind?: 'office' | 'team' | null;
  favorites_scope?: 'pbx' | 'team' | null;
  member_cap?: number | null;
};

type ListMember = {
  member_id: string;
  ref: string;
  contact: Contact | null;
};

type Tab = 'contacts' | 'favorites';

const ORG_WIDE_FILTER = '__global__';

const PAGE_SIZE = 50;

export function DirectoryPage({ onGo }: DirectoryPageProps) {
  const t = useT('directory');
  const toast = useToast();
  const [tab, setTab] = useState<Tab>('contacts');
  const [error, setError] = useState<string | null>(null);

  const [q, setQ] = useState('');
  const [query, setQuery] = useState('');
  const [kindFilter, setKindFilter] = useState('');
  const [teamFilter, setTeamFilter] = useState('');
  const [teams, setTeams] = useState<TeamOpt[]>([]);
  const [items, setItems] = useState<Contact[]>([]);
  const [page, setPage] = useState(1);
  const [hasMore, setHasMore] = useState(false);
  const pageCursors = useRef<(string | null)[]>([null]);
  const [loading, setLoading] = useState(false);
  const [pageLoading, finishLoading] = usePageLoading();

  const [showCreate, setShowCreate] = useState(false);
  const [editing, setEditing] = useState<Contact | null>(null);
  const [confirmDelete, setConfirmDelete] = useState<Contact | null>(null);
  const [draft, setDraft] = useState<ContactDraft>(emptyDraft());
  const [formError, setFormError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const [lists, setLists] = useState<ListRow[]>([]);
  const [listCaps, setListCaps] = useState<DirCaps>(DEFAULT_DIR_CAPS);
  const [favScope, setFavScope] = useState<'pbx' | 'team'>('pbx');
  const [favTeamId, setFavTeamId] = useState('');
  const [activeList, setActiveList] = useState<ListRow | null>(null);
  const [listMembers, setListMembers] = useState<ListMember[]>([]);
  const [membersLoading, setMembersLoading] = useState(false);
  const [creatingList, setCreatingList] = useState(false);
  const [bulkAdding, setBulkAdding] = useState(false);

  const teamName = useCallback(
    (id: string | null | undefined): string => {
      if (!id) return t('team.global');
      return teams.find((x) => x.id === id)?.name ?? id;
    },
    [teams, t],
  );

  const loadTeams = useCallback(async () => {
    const res = await api('GET', '/api/v1/directory/teams');
    if (res.ok && Array.isArray(res.data.teams)) {
      setTeams(res.data.teams as TeamOpt[]);
    }
  }, []);

  const loadPeoplePage = useCallback(
    async (pageNum: number) => {
      setLoading(true);
      const params = new URLSearchParams();
      if (query) params.set('q', query);
      if (kindFilter) params.set('kind', kindFilter);
      if (teamFilter) params.set('team_id', teamFilter);
      params.set('limit', String(PAGE_SIZE));
      const cursor = pageCursors.current[pageNum - 1] ?? null;
      if (cursor) params.set('cursor', cursor);
      const res = await api('GET', '/api/v1/directory/contacts?' + params.toString());
      setLoading(false);
      if (!res.ok) {
        setError(res.status === 409 ? t('error.tenant') : t('error.load'));
        return;
      }
      setError(null);
      const batch = Array.isArray(res.data.items) ? (res.data.items as Contact[]) : [];
      setItems(batch);
      setPage(pageNum);
      const next = typeof res.data.next_cursor === 'string' ? res.data.next_cursor : null;
      setHasMore(next !== null);
      if (next) {
        pageCursors.current[pageNum] = next;
      }
    },
    [query, kindFilter, teamFilter, t],
  );

  useEffect(() => {
    const timer = window.setTimeout(() => setQuery(q.trim()), 280);
    return () => window.clearTimeout(timer);
  }, [q]);

  const loadLists = useCallback(async () => {
    const res = await api('GET', '/api/v1/directory/lists');
    if (!res.ok) {
      setError(res.status === 409 ? t('error.tenant') : t('error.load'));
      return;
    }
    setError(null);
    setLists(Array.isArray(res.data.lists) ? (res.data.lists as ListRow[]) : []);
    setListCaps(capsFromApi(res.data as Record<string, unknown>));
  }, [t]);

  useEffect(() => {
    void loadTeams();
    void loadLists();
  }, [loadTeams, loadLists]);

  useEffect(() => {
    if (tab !== 'contacts') return;
    pageCursors.current = [null];
    setPage(1);
    setHasMore(false);
    void (async () => {
      try {
        await loadPeoplePage(1);
      } finally {
        finishLoading();
      }
    })();
  }, [tab, loadPeoplePage, finishLoading]);

  function resolveActiveList(all: ListRow[], scope: 'pbx' | 'team', teamId: string): ListRow | null {
    if (scope === 'pbx') {
      return (
        all.find((l) => l.is_starter && (l.favorites_scope === 'pbx' || l.starter_kind === 'office') && !l.team_id) ??
        null
      );
    }
    if (!teamId) return null;
    return (
      all.find(
        (l) =>
          l.is_starter &&
          (l.favorites_scope === 'team' || l.starter_kind === 'team') &&
          (l.team_id ?? '') === teamId,
      ) ?? null
    );
  }

  useEffect(() => {
    if (tab !== 'favorites') return;
    void (async () => {
      try {
        await loadLists();
      } finally {
        finishLoading();
      }
    })();
  }, [tab, loadLists, finishLoading]);

  useEffect(() => {
    if (tab !== 'favorites') return;
    const list = resolveActiveList(lists, favScope, favTeamId);
    setActiveList(list);
    if (list) {
      void loadListMembers(list.id);
    } else {
      setListMembers([]);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tab, lists, favScope, favTeamId]);

  function openCreate(): void {
    setEditing(null);
    setFormError(null);
    const d = emptyDraft('external');
    if (teamFilter && teamFilter !== ORG_WIDE_FILTER) d.team_id = teamFilter;
    setDraft(d);
    setShowCreate(true);
  }

  function openEdit(row: Contact): void {
    if (row.kind === 'internal') {
      return;
    }
    setShowCreate(false);
    setFormError(null);
    setDraft(draftFromContact(row));
    setEditing(row);
  }

  function navigateTo(path: string): void {
    if (onGo) {
      onGo(path);
      return;
    }
    window.history.pushState(null, '', path);
    window.dispatchEvent(new PopStateEvent('popstate'));
  }

  function openExtension(row: Contact): void {
    const id = row.extension_id || row.id;
    if (!id) {
      toast.error(t('error.open_extension'));
      return;
    }
    navigateTo('/extensions?edit=' + encodeURIComponent(id));
  }

  function openUser(row: Contact): void {
    const userId = row.owner_user_id;
    if (!userId) {
      toast.error(t('error.open_user'));
      return;
    }
    navigateTo('/users?edit=' + encodeURIComponent(userId));
  }

  function onNameClick(row: Contact): void {
    if (row.kind === 'internal') {
      openUser(row);
      return;
    }
    if (row.editable) {
      openEdit(row);
    }
  }

  function onNumberClick(row: Contact): void {
    if (row.kind === 'internal') {
      openExtension(row);
      return;
    }
    if (row.editable) {
      openEdit(row);
    }
  }

  function closeEditor(): void {
    setShowCreate(false);
    setEditing(null);
    setFormError(null);
    setDraft(emptyDraft());
  }

  async function onSaveContact(e: FormEvent): Promise<void> {
    e.preventDefault();
    setSaving(true);
    const body = editing ? contactPatch(draft) : { ...contactPayload(draft), kind: 'external' };
    const res = editing
      ? await api('PATCH', '/api/v1/directory/contacts/' + encodeURIComponent(editing.ref), body)
      : await api('POST', '/api/v1/directory/contacts', body);
    setSaving(false);
    if (!res.ok) {
      setFormError(contactSaveError(res.status, res.data, t));
      return;
    }
    toast.success(editing ? t('toast.updated') : t('toast.created'));
    closeEditor();
    pageCursors.current = [null];
    await loadPeoplePage(1);
  }

  async function onDeleteContact(): Promise<void> {
    if (!confirmDelete) return;
    const res = await api('DELETE', '/api/v1/directory/contacts/' + encodeURIComponent(confirmDelete.ref));
    if (!res.ok) {
      setError(t('error.save'));
      setConfirmDelete(null);
      return;
    }
    toast.success(t('toast.deleted'));
    setConfirmDelete(null);
    pageCursors.current = [null];
    await loadPeoplePage(1);
  }

  async function loadListMembers(listId: string): Promise<void> {
    setMembersLoading(true);
    const res = await api('GET', '/api/v1/directory/lists/' + listId + '/members?limit=100');
    setMembersLoading(false);
    if (!res.ok) {
      setError(t('error.load'));
      return;
    }
    setListMembers(Array.isArray(res.data.items) ? (res.data.items as ListMember[]) : []);
  }

  async function ensureFavoritesList(): Promise<ListRow | null> {
    const existing = resolveActiveList(lists, favScope, favTeamId);
    if (existing) return existing;
    if (favScope === 'team' && !favTeamId) {
      setError(t('error.pick_team'));
      return null;
    }
    setCreatingList(true);
    const res = await api('POST', '/api/v1/directory/lists', {
      name:
        favScope === 'pbx'
          ? t('favorites.pbx_name')
          : fillLimits(t('favorites.team_name'), listCaps, { team: teamName(favTeamId) }),
      list_type: favScope === 'pbx' ? 'pbx_favorites' : 'team_favorites',
      is_starter: true,
      team_id: favScope === 'team' ? favTeamId : null,
      visibility: 'all',
    });
    setCreatingList(false);
    if (!res.ok) {
      setError(typeof res.data.message === 'string' ? String(res.data.message) : t('error.save'));
      return null;
    }
    toast.success(t('toast.list_created'));
    const created = res.data.list as ListRow;
    await loadLists();
    return created;
  }

  async function addPackMembers(refs: string[], opts?: { keepOpen?: boolean; quiet?: boolean }): Promise<boolean> {
    const list = activeList ?? (await ensureFavoritesList());
    if (!list || refs.length === 0) return false;
    const res = await api('POST', '/api/v1/directory/lists/' + list.id + '/members', { refs });
    if (!res.ok) {
      setError(
        res.status === 409 && typeof res.data.message === 'string'
          ? String(res.data.message)
          : fillLimits(t('error.list_cap'), listCaps),
      );
      return false;
    }
    if (!opts?.quiet) toast.success(t('toast.pack_members'));
    const updated = res.data.list as ListRow | undefined;
    await loadLists();
    if (updated) setActiveList(updated);
    await loadListMembers(list.id);
    return true;
  }

  async function addTeamStaffBulk(): Promise<void> {
    const list = activeList ?? (await ensureFavoritesList());
    if (!list) return;
    const teamId = favScope === 'team' ? favTeamId : '';
    if (!teamId) {
      setError(t('error.pick_team'));
      return;
    }
    const cap = list.member_cap ?? listCaps.team;
    const remaining = Math.max(0, cap - (list.member_count ?? 0));
    if (remaining <= 0) {
      setError(fillLimits(t('error.list_cap'), listCaps));
      return;
    }
    setBulkAdding(true);
    try {
      const refs: string[] = [];
      let cursor: string | null = null;
      const have = new Set(listMembers.map((m) => m.ref));
      while (refs.length < remaining) {
        const params = new URLSearchParams({
          limit: '50',
          kind: 'internal',
          team_id: teamId,
        });
        if (cursor) params.set('cursor', cursor);
        const res = await api('GET', '/api/v1/directory/contacts?' + params.toString());
        if (!res.ok) {
          setError(t('error.load'));
          return;
        }
        const batch = Array.isArray(res.data.items) ? (res.data.items as Contact[]) : [];
        for (const row of batch) {
          if (have.has(row.ref) || refs.includes(row.ref)) continue;
          refs.push(row.ref);
          if (refs.length >= remaining) break;
        }
        cursor = typeof res.data.next_cursor === 'string' ? res.data.next_cursor : null;
        if (!cursor || batch.length === 0) break;
      }
      if (refs.length === 0) {
        toast.success(t('toast.team_already'));
        return;
      }
      const ok = await addPackMembers(refs, { quiet: true });
      if (ok) {
        toast.success(fillLimits(t('toast.team_bulk'), listCaps, { count: refs.length }));
      }
    } finally {
      setBulkAdding(false);
    }
  }

  async function removePackMember(memberId: string): Promise<void> {
    if (!activeList) return;
    const res = await api('DELETE', '/api/v1/directory/lists/' + activeList.id + '/members/' + memberId);
    if (!res.ok) {
      setError(t('error.save'));
      return;
    }
    const updated = res.data.list as ListRow | undefined;
    await loadLists();
    if (updated) setActiveList(updated);
    await loadListMembers(activeList.id);
  }

  function kindLabel(kind: string): string {
    if (kind === 'internal') return t('kind.internal');
    if (kind === 'private') return t('kind.private');
    return t('kind.external');
  }

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={pageLoading}
      actions={
        tab === 'contacts' ? (
          <div className="dir-page-actions">
            <span className="dir-page-actions-help">
              <Button type="button" variant="secondary" disabled>
                {t('action.import')}
              </Button>
              <span className="dir-label-row">
                <HelpTip label={t('action.import')} help={t('help.import_soon')} />
              </span>
            </span>
            <Button type="button" variant="primary" onClick={() => openCreate()}>
              {t('action.createContact')}
            </Button>
          </div>
        ) : null
      }
    >
      <div className="directory-page">
        {error ? <Alert tone="danger">{error}</Alert> : null}
        <Tabs
          aria-label={t('aria-label.directory_sections')}
          tabs={[
            { id: 'contacts', label: t('tab.contacts') },
            { id: 'favorites', label: t('tab.favorites') },
          ]}
          current={tab}
          onChange={(id) => setTab(id as Tab)}
        />

        <TabPanel id="contacts" current={tab}>
          <>
            <div className="dir-toolbar">
              <label>
                <span className="dir-label-row">
                  {t('action.search')}
                  <HelpTip label={t('action.search')} help={t('help.search')} />
                </span>
                <input
                  value={q}
                  onChange={(e) => setQ(e.target.value)}
                  placeholder={t('search.placeholder')}
                  autoComplete="off"
                />
              </label>
              <label>
                <span className="dir-label-row">
                  {t('field.kind')}
                  <HelpTip label={t('field.kind')} help={t('help.kind_filter')} />
                </span>
                <select value={kindFilter} onChange={(e) => setKindFilter(e.target.value)}>
                  <option value="">{t('filter.kind_staff_company')}</option>
                  <option value="internal">{t('kind.internal')}</option>
                  <option value="external">{t('kind.external')}</option>
                </select>
              </label>
              <label>
                <span className="dir-label-row">
                  {t('field.team')}
                  <HelpTip label={t('field.team')} help={t('help.team_filter')} />
                </span>
                <select value={teamFilter} onChange={(e) => setTeamFilter(e.target.value)}>
                  <option value="">{t('search.team_all')}</option>
                  <option value={ORG_WIDE_FILTER}>{t('team.global_only')}</option>
                  {teams.map((team) => (
                    <option key={team.id} value={team.id}>
                      {team.name}
                    </option>
                  ))}
                </select>
              </label>
            </div>

            {showCreate || editing ? (
              <Modal
                title={editing ? t('page.edit_title') : t('page.add_title')}
                onClose={() => closeEditor()}
                footer={
                  <>
                    <Button type="button" variant="secondary" onClick={() => closeEditor()}>
                      {t('action.cancel')}
                    </Button>
                    <Button type="submit" variant="primary" form="dir-add-contact" busy={saving}>
                      {t('action.save')}
                    </Button>
                  </>
                }
              >
                {formError ? <Alert tone="danger">{formError}</Alert> : null}
                <ContactEditor
                  formId="dir-add-contact"
                  t={t}
                  draft={draft}
                  onChange={setDraft}
                  onSubmit={(e) => void onSaveContact(e)}
                  mode="admin"
                  teams={teams}
                />
              </Modal>
            ) : null}

            {items.length === 0 && !loading ? (
              <EmptyState
                title={query ? t('empty.search') : t('empty.contacts')}
                action={
                  <Button type="button" variant="primary" onClick={() => openCreate()}>
                    {t('action.createContact')}
                  </Button>
                }
              >
                {query ? t('empty.search_hint') : t('empty.contacts_hint')}
              </EmptyState>
            ) : (
              <div className="dir-table-wrap">
                <Table>
                  <thead>
                    <tr>
                      <th>{t('col.name')}</th>
                      <th>{t('col.number')}</th>
                      <th>{t('col.team')}</th>
                      <th>{t('col.kind')}</th>
                      <th />
                    </tr>
                  </thead>
                  <tbody>
                    {items.map((row) => {
                      const number = row.number || row.primary_number || '';
                      const nameClickable = row.kind === 'internal' || !!row.editable;
                      const numberClickable = row.kind === 'internal' || !!row.editable;
                      return (
                        <tr key={row.ref} className="dir-contact-row">
                          <td>
                            {nameClickable ? (
                              <button type="button" className="dir-link dir-name" onClick={() => onNameClick(row)}>
                                {row.name}
                              </button>
                            ) : (
                              <span className="dir-name">{row.name}</span>
                            )}
                            {row.kind !== 'internal' && row.organization ? (
                              <span className="dir-sub">{row.organization}</span>
                            ) : null}
                          </td>
                          <td>
                            {numberClickable && number ? (
                              <button type="button" className="dir-link dir-mono" onClick={() => onNumberClick(row)}>
                                {number}
                              </button>
                            ) : (
                              <span className="dir-mono">{number}</span>
                            )}
                          </td>
                          <td>{row.kind === 'external' || row.kind === 'internal' ? teamName(row.team_id) : '—'}</td>
                          <td>
                            <span className={kindClass(row.kind)}>{kindLabel(row.kind)}</span>
                          </td>
                          <td>
                            <div className="dir-row-actions">
                              {row.editable ? (
                                <>
                                  <Button type="button" onClick={() => openEdit(row)}>
                                    {t('action.edit')}
                                  </Button>
                                  <Button type="button" variant="danger" onClick={() => setConfirmDelete(row)}>
                                    {t('action.delete')}
                                  </Button>
                                </>
                              ) : null}
                            </div>
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </Table>
                <Pagination
                  page={page}
                  hasMore={hasMore}
                  perPage={PAGE_SIZE}
                  onPage={(next) => void loadPeoplePage(next)}
                  numeric={false}
                />
                {loading ? <p className="dir-loading">{t('action.loading')}</p> : null}
              </div>
            )}

            {confirmDelete ? (
              <Confirm
                title={t('action.delete')}
                body={t('confirm.delete_contact')}
                confirmLabel={t('action.delete')}
                danger
                onCancel={() => setConfirmDelete(null)}
                onConfirm={() => void onDeleteContact()}
              />
            ) : null}
          </>
        </TabPanel>

        <TabPanel id="favorites" current={tab}>
          <>
            <div className="dir-note" role="note">
              <p>
                <strong>{t('favorites.priority_title')}</strong> {fillLimits(t('favorites.priority_body'), listCaps)}
              </p>
            </div>

            <div className="dir-toolbar dir-fav-toolbar">
              <div className="dir-seg" role="group" aria-label={t('tab.favorites')}>
                <button
                  type="button"
                  className={favScope === 'pbx' ? 'is-active' : ''}
                  onClick={() => setFavScope('pbx')}
                >
                  {t('favorites.pbx')}
                </button>
                <button
                  type="button"
                  className={favScope === 'team' ? 'is-active' : ''}
                  onClick={() => setFavScope('team')}
                >
                  {t('favorites.team')}
                </button>
              </div>
              {favScope === 'team' ? (
                <label>
                  {t('field.team')}
                  <select value={favTeamId} onChange={(e) => setFavTeamId(e.target.value)}>
                    <option value="">{t('search.pick_team')}</option>
                    {teams.map((team) => (
                      <option key={team.id} value={team.id}>
                        {team.name}
                      </option>
                    ))}
                  </select>
                </label>
              ) : null}
              <div className="dir-fav-actions">
                {favScope === 'team' && favTeamId ? (
                  <Button type="button" variant="secondary" onClick={() => void addTeamStaffBulk()} busy={bulkAdding}>
                    {t('action.addTeamStaff')}
                  </Button>
                ) : null}
              </div>
            </div>

            <p className="dir-toolbar-help">
              {fillLimits(
                favScope === 'pbx' ? t('favorites.scope_pbx_help') : t('favorites.scope_team_help'),
                listCaps,
              )}
            </p>

            {favScope === 'team' && !favTeamId ? (
              <EmptyState title={t('favorites.pick_team_title')}>{t('favorites.pick_team_hint')}</EmptyState>
            ) : (
              <FavContactPicker
                variant="inline"
                open
                key={favScope + ':' + (favScope === 'team' ? favTeamId : 'pbx')}
                teams={teams}
                members={listMembers.map((m) => ({
                  ref: m.ref,
                  name: m.contact?.name ?? m.ref,
                  number: m.contact?.number ?? '',
                  kind: m.contact?.kind,
                  memberId: m.member_id,
                }))}
                memberCap={activeList?.member_cap ?? (favScope === 'pbx' ? listCaps.office : listCaps.team)}
                onAdd={async (refs) => {
                  await addPackMembers(refs, { keepOpen: true, quiet: true });
                }}
                onRemove={async (member) => {
                  if (member.memberId) await removePackMember(member.memberId);
                }}
                defaultTeamId={favScope === 'team' ? favTeamId : ''}
                defaultKind={favScope === 'team' ? 'internal' : ''}
                labels={{
                  title: favScope === 'pbx' ? t('picker.title_pbx') : t('picker.title_team'),
                  directoryTitle: t('picker.directory'),
                  listTitle: favScope === 'pbx' ? t('favorites.pbx') : t('favorites.team'),
                  hint: fillLimits(t('picker.hint_transfer'), listCaps),
                  searchLabel: t('action.search'),
                  searchPlaceholder: t('search.placeholder'),
                  kindLabel: t('field.kind'),
                  teamLabel: t('field.team'),
                  kindAllLabel: t('filter.kind_staff_company'),
                  kindInternalLabel: t('kind.internal'),
                  kindExternalLabel: t('kind.external'),
                  teamAllLabel: t('search.team_all'),
                  colName: t('col.name'),
                  colNumber: t('col.number'),
                  colKind: t('col.kind'),
                  addOne: t('action.add'),
                  addSelected: t('action.addSelected'),
                  selectPage: t('picker.select_page'),
                  clearPage: t('picker.clear_page'),
                  already: t('picker.already'),
                  remove: t('action.remove'),
                  emptyDirectory: t('empty.search'),
                  emptyList: t('favorites.empty_curated'),
                  loading: t('action.loading'),
                  done: t('action.done'),
                  selectedMeta: (n) => fillLimits(t('picker.selected'), listCaps, { count: n }),
                  listMeta: (count, cap) =>
                    fillLimits(t('favorites.cap_meta'), listCaps, {
                      count,
                      cap: cap ?? (favScope === 'pbx' ? listCaps.office : listCaps.team),
                    }),
                }}
              />
            )}
          </>
        </TabPanel>
      </div>
    </Page>
  );
}
