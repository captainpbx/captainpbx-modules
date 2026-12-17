import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  Button,
  Confirm,
  EmptyState,
  FilterBar,
  FilterSelect,
  Modal,
  Page,
  Pagination,
  SearchBox,
  Spinner,
  Table,
  TabPanel,
  Tabs,
} from '@captaincore/ui';
import {
  ContactEditor,
  contactPatch,
  contactPayload,
  contactSaveError,
  draftFromContact,
  emptyDraft,
  type ContactDraft,
  type TeamOpt,
} from './ContactEditor';
import { FavContactPicker } from './FavContactPicker';
import { DEFAULT_DIR_CAPS, capsFromApi, fillLimits, type DirCaps } from './LimitsHelp';
import './directory.css';

type Contact = {
  ref: string;
  kind: string;
  name: string;
  number: string;
  primary_number?: string;
  extension_id?: string;
  organization?: string | null;
  email?: string | null;
  notes?: string | null;
  team_id?: string | null;
  editable?: boolean;
};

type FavItem = {
  ref: string;
  blf_eligible?: boolean;
  contact: Contact | null;
  presence?: {
    extension_id?: string;
    state?: string;
    talk?: string | null;
    custom_label?: string | null;
  } | null;
};

type Props = {
  onDial: (num?: string) => void;
  presenceByExt?: Record<string, { state?: string; talk?: string | null; custom_label?: string | null }>;
};

const PAGE_SIZE = 50;

function lampFor(
  row: FavItem,
  presenceByExt: Props['presenceByExt'],
): { lamp: string; title: string } {
  const eid = String(
    (row.contact as { extension_id?: string } | null)?.extension_id || (row.presence?.extension_id ?? ''),
  ).toUpperCase();
  const live = eid && presenceByExt ? presenceByExt[eid] : undefined;
  const talk = String(live?.talk != null && live.talk !== '' ? live.talk : row.presence?.talk || '').toLowerCase();
  let lamp: string;
  if (talk === 'ringing') lamp = 'ringing';
  else if (talk === 'inuse' || talk === 'hold') lamp = 'inuse';
  else {
    const state = String(live?.state || row.presence?.state || '').toLowerCase();
    lamp = state === 'ringing' ? 'available' : state === 'busy' ? 'busy' : state;
  }
  return { lamp, title: lamp };
}

export function PortalDirectoryPage({ onDial, presenceByExt = {} }: Props) {
  const t = useT('directory');
  const [tab, setTab] = useState<'people' | 'favorites'>('favorites');
  const [error, setError] = useState<string | null>(null);
  const [q, setQ] = useState('');
  const [query, setQuery] = useState('');
  const [kindFilter, setKindFilter] = useState('');
  const [teamId, setTeamId] = useState('');
  const [teams, setTeams] = useState<TeamOpt[]>([]);
  const [items, setItems] = useState<Contact[]>([]);
  const [page, setPage] = useState(1);
  const [hasMore, setHasMore] = useState(false);
  const pageCursors = useRef<(string | null)[]>([null]);
  const [fav, setFav] = useState<FavItem[]>([]);
  const [favSet, setFavSet] = useState<Set<string>>(new Set());
  const [caps, setCaps] = useState<DirCaps>(DEFAULT_DIR_CAPS);
  const [loading, setLoading] = useState(true);
  const [peopleLoading, setPeopleLoading] = useState(false);
  const [pickerOpen, setPickerOpen] = useState(false);
  const [showCreate, setShowCreate] = useState(false);
  const [editing, setEditing] = useState<Contact | null>(null);
  const [confirmDelete, setConfirmDelete] = useState<Contact | null>(null);
  const [draft, setDraft] = useState<ContactDraft>(emptyDraft('private'));
  const [formError, setFormError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const loadFavorites = useCallback(async () => {
    const res = await api('GET', '/api/v1/directory/favorites');
    if (!res.ok) {
      setError(t('error.load'));
      setLoading(false);
      return;
    }
    const list = Array.isArray(res.data.items) ? (res.data.items as FavItem[]) : [];
    setFav(list);
    setFavSet(new Set(list.map((f) => f.ref)));
    setCaps(capsFromApi(res.data as Record<string, unknown>));
    setLoading(false);
    setError(null);
  }, [t]);

  const loadPeoplePage = useCallback(
    async (pageNum: number) => {
      const params = new URLSearchParams({ limit: String(PAGE_SIZE) });
      if (query) params.set('q', query);
      if (kindFilter) params.set('kind', kindFilter);
      if (teamId) params.set('team_id', teamId);
      const cursor = pageCursors.current[pageNum - 1] ?? null;
      if (cursor) params.set('cursor', cursor);
      setPeopleLoading(true);
      const res = await api('GET', '/api/v1/directory/contacts?' + params.toString());
      setPeopleLoading(false);
      if (!res.ok) {
        setError(t('error.load'));
        return;
      }
      const batch = Array.isArray(res.data.items) ? (res.data.items as Contact[]) : [];
      setItems(batch);
      setPage(pageNum);
      const next = typeof res.data.next_cursor === 'string' ? res.data.next_cursor : null;
      setHasMore(next !== null);
      if (next) pageCursors.current[pageNum] = next;
      setError(null);
    },
    [query, kindFilter, teamId, t],
  );

  const loadTeams = useCallback(async () => {
    const res = await api('GET', '/api/v1/directory/teams');
    if (res.ok && Array.isArray(res.data.teams)) {
      setTeams(res.data.teams as TeamOpt[]);
    }
  }, []);

  useEffect(() => {
    const timer = window.setTimeout(() => setQuery(q.trim()), 280);
    return () => window.clearTimeout(timer);
  }, [q]);

  useEffect(() => {
    void loadFavorites();
    void loadTeams();
  }, [loadFavorites, loadTeams]);

  useEffect(() => {
    if (tab !== 'people') return;
    pageCursors.current = [null];
    void loadPeoplePage(1);
  }, [tab, loadPeoplePage]);

  async function star(refs: string[]): Promise<void> {
    const res = await api('POST', '/api/v1/directory/favorites', { refs });
    if (!res.ok) {
      setError(t('error.favorites'));
      return;
    }
    await loadFavorites();
  }

  async function unstar(ref: string): Promise<void> {
    await api('DELETE', '/api/v1/directory/favorites/' + encodeURIComponent(ref));
    await loadFavorites();
  }

  function kindLabel(kind: string): string {
    if (kind === 'internal') return t('kind.internal');
    if (kind === 'private') return t('kind.private');
    return t('kind.external');
  }

  function openCreate(): void {
    setEditing(null);
    setFormError(null);
    setDraft(emptyDraft('private'));
    setShowCreate(true);
  }

  function openEdit(row: Contact): void {
    setShowCreate(false);
    setFormError(null);
    setDraft(draftFromContact(row));
    setEditing(row);
  }

  function closeEditor(): void {
    setShowCreate(false);
    setEditing(null);
    setFormError(null);
    setDraft(emptyDraft('private'));
  }

  async function saveContact(e: FormEvent): Promise<void> {
    e.preventDefault();
    setSaving(true);
    const payload = editing ? contactPatch(draft) : { ...contactPayload(draft), kind: 'private' };
    const res = editing
      ? await api('PATCH', '/api/v1/directory/contacts/' + encodeURIComponent(editing.ref), payload)
      : await api('POST', '/api/v1/directory/contacts', payload);
    setSaving(false);
    if (!res.ok) {
      setFormError(contactSaveError(res.status, res.data, t));
      return;
    }
    closeEditor();
    const createdRef =
      !editing && res.data.contact && typeof (res.data.contact as { ref?: string }).ref === 'string'
        ? String((res.data.contact as { ref: string }).ref)
        : '';
    if (createdRef) await star([createdRef]);
    pageCursors.current = [null];
    await loadPeoplePage(1);
  }

  async function onDeleteContact(): Promise<void> {
    if (!confirmDelete) return;
    const res = await api('DELETE', '/api/v1/directory/contacts/' + encodeURIComponent(confirmDelete.ref));
    setConfirmDelete(null);
    if (!res.ok) {
      setError(t('error.save'));
      return;
    }
    pageCursors.current = [null];
    await loadPeoplePage(1);
    await loadFavorites();
  }

  return (
    <Page className="portal-directory" title={t('page.title')} lede={t('page.lede_portal')}>
      {loading ? (
        <Spinner block />
      ) : (
        <>
          {error ? <Alert tone="danger">{error}</Alert> : null}
          <Tabs
            aria-label={t('aria-label.directory_sections')}
            tabs={[
              { id: 'favorites', label: t('tab.favorites') },
              { id: 'people', label: t('tab.find') },
            ]}
            current={tab}
            onChange={(id) => setTab(id as 'favorites' | 'people')}
          />

          <TabPanel id="favorites" current={tab}>
            <>
              <p className="ax-help-text dir-hint">{fillLimits(t('favorites.portal_note'), caps)}</p>
              <FilterBar
                count={fillLimits(t('favorites.meta'), caps, { count: fav.length })}
                action={
                  <Button type="button" variant="primary" onClick={() => setPickerOpen(true)}>
                    {t('action.addMembers')}
                  </Button>
                }
              />
              {fav.length === 0 ? (
                <EmptyState
                  title={t('favorites.empty')}
                  action={
                    <Button type="button" variant="primary" onClick={() => setPickerOpen(true)}>
                      {t('action.addMembers')}
                    </Button>
                  }
                >
                  {t('favorites.empty_portal_hint')}
                </EmptyState>
              ) : (
                <div className="dir-table-wrap">
                  <Table>
                    <thead>
                      <tr>
                        <th aria-label={t('col.lamp')} />
                        <th>{t('col.name')}</th>
                        <th>{t('col.number')}</th>
                        <th />
                      </tr>
                    </thead>
                    <tbody>
                      {fav.map((row) => {
                        const { lamp, title } = lampFor(row, presenceByExt);
                        const number = row.contact?.number ?? '';
                        return (
                          <tr key={row.ref}>
                            <td className="dir-lamp-cell">
                              {row.blf_eligible ? (
                                <span className={`dir-blf-lamp is-${lamp || 'none'}`} title={title} aria-hidden="true" />
                              ) : (
                                <span className="dir-blf-lamp is-none" aria-hidden="true" />
                              )}
                            </td>
                            <td>
                              <button type="button" className="ax-linkbtn dir-strong" onClick={() => onDial(number)}>
                                {row.contact?.name ?? row.ref}
                              </button>
                            </td>
                            <td>
                              <button type="button" className="ax-linkbtn" onClick={() => onDial(number)}>
                                {number || '—'}
                              </button>
                            </td>
                            <td>
                              <div className="ax-row-actions"><Button type="button" variant="ghost" onClick={() => void unstar(row.ref)}>
                                {t('action.unstar')}
                              </Button></div>
                            </td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </Table>
                </div>
              )}
              <FavContactPicker
                open={pickerOpen}
                onClose={() => setPickerOpen(false)}
                teams={teams}
                members={fav.map((f) => ({
                  ref: f.ref,
                  name: f.contact?.name ?? f.ref,
                  number: f.contact?.number ?? '',
                  kind: f.contact?.kind,
                }))}
                memberCap={caps.hard}
                onAdd={async (refs) => {
                  await star(refs);
                }}
                onRemove={async (member) => {
                  await unstar(member.ref);
                }}
                kindOptions={['internal', 'external']}
                labels={{
                  title: t('picker.title'),
                  directoryTitle: t('picker.directory'),
                  listTitle: t('tab.favorites'),
                  hint: fillLimits(t('picker.hint_transfer'), caps),
                  searchLabel: t('action.search'),
                  searchPlaceholder: t('search.placeholder'),
                  kindLabel: t('field.kind'),
                  teamLabel: t('field.team'),
                  kindAllLabel: t('filter.kind_all'),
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
                  emptyList: t('favorites.empty'),
                  loading: t('action.loading'),
                  done: t('action.done'),
                  selectedMeta: (n) => fillLimits(t('picker.selected'), caps, { count: n }),
                  listMeta: (count, cap) =>
                    fillLimits(t('favorites.cap_meta'), caps, { count, cap: cap ?? caps.hard }),
                }}
              />
            </>
          </TabPanel>

          <TabPanel id="people" current={tab}>
            <>
              <p className="ax-help-text dir-hint">{t('people.portal_hint')}</p>
              <FilterBar
                search={<SearchBox live label={t('action.search')} placeholder={t('search.placeholder')} value={q} onSearch={setQ} />}
                action={
                  <Button type="button" variant="primary" onClick={() => openCreate()}>
                    {t('action.addPersonal')}
                  </Button>
                }
              >
                <FilterSelect
                  label={t('field.kind')}
                  value={kindFilter}
                  onChange={setKindFilter}
                  options={[
                    { value: '', label: t('filter.kind_all') },
                    { value: 'internal', label: t('kind.internal') },
                    { value: 'external', label: t('kind.external') },
                    { value: 'private', label: t('kind.private') },
                  ]}
                />
                <FilterSelect
                  label={t('field.team')}
                  value={teamId}
                  onChange={setTeamId}
                  options={[{ value: '', label: t('search.team_all') }, ...teams.map((team) => ({ value: team.id, label: team.name }))]}
                />
              </FilterBar>
              {showCreate || editing ? (
                <Modal
                  title={editing ? t('page.edit_title') : t('page.add_personal_title')}
                  onClose={() => closeEditor()}
                  footer={
                    <>
                      <Button type="button" variant="secondary" onClick={() => closeEditor()}>
                        {t('action.cancel')}
                      </Button>
                      <Button type="submit" variant="primary" form="dir-portal-contact" busy={saving}>
                        {t('action.save')}
                      </Button>
                    </>
                  }
                >
                  {formError ? <Alert tone="danger">{formError}</Alert> : null}
                  <ContactEditor
                    formId="dir-portal-contact"
                    t={t}
                    draft={draft}
                    onChange={setDraft}
                    onSubmit={(e) => void saveContact(e)}
                    mode="portal"
                  />
                </Modal>
              ) : null}
              {items.length === 0 && !peopleLoading ? (
                <EmptyState
                  title={query ? t('empty.search') : t('empty.contacts')}
                  action={
                    <Button type="button" variant="primary" onClick={() => openCreate()}>
                      {t('action.addPersonal')}
                    </Button>
                  }
                >
                  {query ? t('empty.search_hint') : t('empty.portal_hint')}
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
                        <th>{t('col.favorites')}</th>
                      </tr>
                    </thead>
                    <tbody>
                      {items.map((row) => {
                        const number = row.number || row.primary_number || '';
                        const starred = favSet.has(row.ref);
                        return (
                          <tr key={row.ref}>
                            <td>
                              <button type="button" className="ax-linkbtn dir-strong" onClick={() => onDial(number)}>
                                {row.name}
                              </button>
                              {row.kind !== 'internal' && row.organization ? (
                                <span className="ax-cell-sub">{row.organization}</span>
                              ) : null}
                            </td>
                            <td>
                              <button type="button" className="ax-linkbtn" onClick={() => onDial(number)}>
                                {number}
                              </button>
                            </td>
                            <td>
                              {row.kind === 'private'
                                ? '—'
                                : row.team_id
                                  ? teams.find((x) => x.id === row.team_id)?.name ?? row.team_id
                                  : t('team.global')}
                            </td>
                            <td>
                              {kindLabel(row.kind)}
                            </td>
                            <td>
                              <div className="ax-row-actions">
                                {row.editable ? (
                                  <>
                                    <Button type="button" variant="ghost" onClick={() => openEdit(row)}>
                                      {t('action.edit')}
                                    </Button>
                                    <Button type="button" variant="danger" onClick={() => setConfirmDelete(row)}>
                                      {t('action.delete')}
                                    </Button>
                                  </>
                                ) : null}
                                {starred ? (
                                  <Button type="button" variant="ghost" onClick={() => void unstar(row.ref)}>
                                    {t('action.unstar')}
                                  </Button>
                                ) : (
                                  <Button type="button" variant="ghost" onClick={() => void star([row.ref])}>
                                    {t('action.star')}
                                  </Button>
                                )}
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
                    onPage={(n) => void loadPeoplePage(n)}
                    numeric={false}
                  />
                  {peopleLoading ? <p className="dir-loading">{t('action.loading')}</p> : null}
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
        </>
      )}
    </Page>
  );
}
