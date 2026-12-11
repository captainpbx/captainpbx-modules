import { useEffect, useRef, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  Badge,
  Button,
  Confirm,
  EmptyState,
  Field,
  Fields,
  Modal,
  Page,
  Pagination,
  Table,
  Toolbar,
  usePageLoading,
  useToast,
  useViewOnly,
} from '@captaincore/ui';
import './users.css';

type ExtensionLink = { extension_id: string; relation: string; number?: string | null };
type TeamLink = { id: string; name: string };
type TeamOpt = { id: string; name: string };
type UserRow = {
  id: string;
  username: string;
  email?: string | null;
  display_name: string;
  status: string;
  roles: string[];
  extensions?: ExtensionLink[];
  teams?: TeamLink[];
  tenant_name?: string | null;
  mfa_enabled?: boolean;
} & Partial<Record<DetailKey, string | null>>;

const DETAIL_KEYS = [
  'first_name',
  'last_name',
  'title',
  'department',
  'company',
  'mobile_phone',
  'work_phone',
  'home_phone',
  'fax_number',
  'locale',
  'timezone',
  'notes',
] as const;
type DetailKey = (typeof DETAIL_KEYS)[number];

function emptyDetails(): Record<DetailKey, string> {
  return Object.fromEntries(DETAIL_KEYS.map((key) => [key, ''])) as Record<DetailKey, string>;
}

type MfaPolicy = {
  mode: string;
  surfaces: string;
  users: number;
  enrolled: number;
  missing: number;
};
type RoleOpt = { key: string; name: string; source?: string };

const ROLE_LABEL: Record<string, string> = {
  tenant_admin: 'Administrator',
  tenant_user: 'Portal only',
  tenant_limited: 'Limited',
  tenant_readonly: 'Read only',
};

const ACCESS_KEYS = new Set(['tenant_admin', 'tenant_user', 'tenant_limited', 'tenant_readonly']);

type Draft = {
  display_name: string;
  username: string;
  email: string;
  password: string;
  role: string;
  details: Record<DetailKey, string>;
};

function emptyDraft(): Draft {
  return {
    display_name: '',
    username: '',
    email: '',
    password: '',
    role: 'tenant_user',
    details: emptyDetails(),
  };
}

const AUTOCOMPLETE: Partial<Record<DetailKey, string>> = {
  first_name: 'given-name',
  last_name: 'family-name',
  title: 'organization-title',
  company: 'organization',
  mobile_phone: 'tel',
  work_phone: 'tel',
  home_phone: 'tel',
  fax_number: 'tel',
};

const TIMEZONES: string[] = (() => {
  try {
    const intl = Intl as unknown as { supportedValuesOf?: (key: string) => string[] };
    return intl.supportedValuesOf ? intl.supportedValuesOf('timeZone') : [];
  } catch {
    return [];
  }
})();

function generateSecret(): string {
  const bytes = new Uint8Array(8);
  crypto.getRandomValues(bytes);
  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
}

function teamFromUrl(): string {
  return new URLSearchParams(window.location.search).get('team') ?? '';
}

export const routePath = '/users';

export function UsersPage() {
  const viewOnly = useViewOnly();
  const t = useT('users');
  const toast = useToast();
  const [users, setUsers] = useState<UserRow[]>([]);
  const [roles, setRoles] = useState<RoleOpt[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [empty, setEmpty] = useState<string | null>(null);
  const [filter, setFilter] = useState('');
  const [query, setQuery] = useState('');
  const [teamId, setTeamId] = useState(teamFromUrl);
  const [teams, setTeams] = useState<TeamOpt[]>([]);
  const [assignTeamId, setAssignTeamId] = useState('');
  const [page, setPage] = useState(1);
  const [pageCount, setPageCount] = useState(1);
  const [total, setTotal] = useState(0);
  const [editing, setEditing] = useState<UserRow | null>(null);
  const [draft, setDraft] = useState<Draft>(emptyDraft);
  const [passwordOriginal, setPasswordOriginal] = useState('');
  const [passwordVisible, setPasswordVisible] = useState(false);
  const [passwordLoading, setPasswordLoading] = useState(false);
  const [modalError, setModalError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [selected, setSelected] = useState<Record<string, boolean>>({});
  const [confirmId, setConfirmId] = useState<string | null>(null);
  const [confirmBulk, setConfirmBulk] = useState(false);
  const [loading, finishLoading] = usePageLoading();
  const [mfa, setMfa] = useState<MfaPolicy>({ mode: 'off', surfaces: 'portal', users: 0, enrolled: 0, missing: 0 });
  const pendingEditId = useRef<string | null>(
    typeof window !== 'undefined' ? new URLSearchParams(window.location.search).get('edit') : null,
  );

  async function reload(): Promise<void> {
    try {
      const params = new URLSearchParams({
        page: String(page),
        per_page: '25',
      });
      if (query !== '') {
        params.set('q', query);
      }
      if (teamId !== '') {
        params.set('team_id', teamId);
      }
      let usersRes = await api('GET', '/api/v1/users?' + params.toString());
      if (usersRes.status === 409) {
        params.set('all', '1');
        usersRes = await api('GET', '/api/v1/users?' + params.toString());
      }
      const [rolesRes, groupsRes] = await Promise.all([
        api('GET', '/api/v1/users/roles'),
        api('GET', '/api/v1/groups'),
      ]);
      if (!usersRes.ok) {
        setUsers([]);
        setSelected({});
        setTotal(0);
        setPageCount(1);
        setEmpty(usersRes.status === 409 ? t('error.tenant') : null);
        if (usersRes.status !== 409) {
          setError(t('error.load'));
        }
        return;
      }
      setError(null);
      setEmpty(null);
      setUsers(Array.isArray(usersRes.data.users) ? (usersRes.data.users as UserRow[]) : []);
      setTotal(typeof usersRes.data.total === 'number' ? usersRes.data.total : 0);
      setPageCount(typeof usersRes.data.page_count === 'number' ? Math.max(1, usersRes.data.page_count) : 1);
      const mfaRaw = usersRes.data.mfa as MfaPolicy | undefined;
      setMfa({
        mode: typeof mfaRaw?.mode === 'string' ? mfaRaw.mode : 'off',
        surfaces: typeof mfaRaw?.surfaces === 'string' ? mfaRaw.surfaces : 'portal',
        users: typeof mfaRaw?.users === 'number' ? mfaRaw.users : 0,
        enrolled: typeof mfaRaw?.enrolled === 'number' ? mfaRaw.enrolled : 0,
        missing: typeof mfaRaw?.missing === 'number' ? mfaRaw.missing : 0,
      });
      setSelected({});
      if (rolesRes.ok && Array.isArray(rolesRes.data.roles)) {
        setRoles(rolesRes.data.roles as RoleOpt[]);
      }
      if (groupsRes.ok && Array.isArray(groupsRes.data.groups)) {
        setTeams(
          (groupsRes.data.groups as TeamOpt[]).map((row) => ({ id: row.id, name: row.name })),
        );
      }
    } finally {
      finishLoading();
    }
  }

  useEffect(() => {
    const timer = window.setTimeout(() => {
      setQuery(filter.trim());
      setPage(1);
    }, 300);
    return () => window.clearTimeout(timer);
  }, [filter]);

  useEffect(() => {
    void reload();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [page, query, teamId]);

  useEffect(() => {
    const editId = pendingEditId.current;
    if (!editId || loading) {
      return;
    }
    pendingEditId.current = null;
    void (async () => {
      const res = await api('GET', '/api/v1/users/' + encodeURIComponent(editId));
      const params = new URLSearchParams(window.location.search);
      params.delete('edit');
      const qs = params.toString();
      window.history.replaceState(null, '', '/users' + (qs ? '?' + qs : ''));
      if (!res.ok || !res.data.user) {
        toast.error(t('error.load'));
        return;
      }
      openEdit(res.data.user as UserRow);
    })();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [loading]);

  function extLabel(link: ExtensionLink): string {
    return link.number && link.number !== '' ? link.number : link.extension_id.slice(0, 8);
  }

  function changeTeamFilter(next: string): void {
    setTeamId(next);
    setPage(1);
    const path = next === '' ? '/users' : '/users?team=' + encodeURIComponent(next);
    if (`${window.location.pathname}${window.location.search}` !== path) {
      window.history.replaceState(null, '', path);
    }
  }

  function roleLabel(keys: string[]): string {
    if (keys.length === 0) {
      return '—';
    }
    return keys
      .map((key) => t('role.' + key) !== 'role.' + key ? t('role.' + key) : ROLE_LABEL[key] ?? roles.find((r) => r.key === key)?.name ?? key)
      .join(', ');
  }

  async function loadPassword(userId: string): Promise<void> {
    setPasswordLoading(true);
    try {
      const res = await api('GET', '/api/v1/users/' + userId + '/password');
      const secret =
        res.ok && res.data.user && typeof res.data.user === 'object'
          ? ((res.data.user as { web_password?: string | null }).web_password ?? '')
          : '';
      const value = typeof secret === 'string' ? secret : '';
      setDraftField('password', value);
      setPasswordOriginal(value);
    } finally {
      setPasswordLoading(false);
    }
  }

  function openEdit(row: UserRow): void {
    setEditing(row);
    setModalError(null);
    setPasswordVisible(false);
    setPasswordOriginal('');
    setDraft({
      display_name: row.display_name,
      username: row.username,
      email: row.email ?? '',
      password: '',
      role: row.roles[0] ?? 'tenant_user',
      details: Object.fromEntries(DETAIL_KEYS.map((key) => [key, row[key] ?? ''])) as Record<DetailKey, string>,
    });
    void loadPassword(row.id);
  }

  function setDraftField<K extends keyof Draft>(key: K, value: Draft[K]): void {
    setDraft((prev) => ({ ...prev, [key]: value }));
  }

  async function copyPassword(): Promise<void> {
    const value = draft.password;
    if (value === '') {
      return;
    }
    try {
      await navigator.clipboard.writeText(value);
      toast.success(t('toast.password_copied'));
    } catch {
      toast.error(t('error.copy_failed'));
    }
  }

  function generatePassword(): void {
    const next = generateSecret();
    setDraftField('password', next);
    setPasswordVisible(true);
  }

  async function saveEdit(): Promise<void> {
    if (viewOnly || editing === null) {
      return;
    }
    const name = draft.display_name.trim();
    const username = draft.username.trim();
    if (name === '') {
      setModalError('Display name is required');
      return;
    }
    if (username === '') {
      setModalError('Username is required');
      return;
    }
    const password = draft.password.trim();
    if (password !== '' && password !== passwordOriginal && password.length < 10) {
      setModalError(t('error.password_too_short'));
      return;
    }
    setSaving(true);
    setModalError(null);
    try {
      const body: Record<string, string> = {
        display_name: name,
        username,
        email: draft.email.trim(),
        role: draft.role,
      };
      for (const key of DETAIL_KEYS) {
        body[key] = draft.details[key].trim();
      }
      if (password !== '' && password !== passwordOriginal) {
        body.password = password;
      }
      const res = await api('PATCH', '/api/v1/users/' + editing.id, body);
      if (!res.ok) {
        const msg =
          typeof res.data.message === 'string' && res.data.message.trim() !== ''
            ? res.data.message
            : t('error.save');
        setModalError(msg);
        return;
      }
      setEditing(null);
      toast.success(t('toast.user_updated'));
      await reload();
    } finally {
      setSaving(false);
    }
  }

  const selectedIds = users.filter((row) => selected[row.id]).map((row) => row.id);
  const allVisibleSelected = users.length > 0 && selectedIds.length === users.length;

  function toggleAll(checked: boolean): void {
    if (!checked) {
      setSelected({});
      return;
    }
    const next: Record<string, boolean> = {};
    for (const row of users) {
      next[row.id] = true;
    }
    setSelected(next);
  }

  async function onDelete(): Promise<void> {
    if (viewOnly || confirmId === null) {
      return;
    }
    const res = await api('DELETE', '/api/v1/users/' + confirmId);
    setConfirmId(null);
    if (!res.ok) {
      const msg =
        typeof res.data.message === 'string' && res.data.message.trim() !== ''
          ? res.data.message
          : t('error.delete');
      setError(msg);
      return;
    }
    toast.success(t('toast.user_and_linked_extension_removed'));
    await reload();
  }

  async function onBulkDelete(): Promise<void> {
    if (viewOnly || selectedIds.length === 0) {
      return;
    }
    const res = await api('POST', '/api/v1/users/bulk-delete', { ids: selectedIds });
    setConfirmBulk(false);
    if (!res.ok) {
      setError(t('error.delete_selected'));
      return;
    }
    toast.success(t('toast.deleted_count').replace('{count}', String(res.data.deleted ?? selectedIds.length)));
    await reload();
  }

  async function onAssignTeam(): Promise<void> {
    if (viewOnly) {
      return;
    }
    if (selectedIds.length === 0 || assignTeamId === '') {
      return;
    }
    const res = await api('POST', '/api/v1/groups/' + assignTeamId + '/members', { user_ids: selectedIds });
    if (!res.ok) {
      setError(t('error.assign_team'));
      return;
    }
    toast.success(t('toast.assigned_count').replace('{count}', String(selectedIds.length)));
    await reload();
  }

  async function onRemoveFromTeam(): Promise<void> {
    if (viewOnly || selectedIds.length === 0 || teamId === '') {
      return;
    }
    const res = await api('POST', '/api/v1/groups/' + teamId + '/members/remove', { user_ids: selectedIds });
    if (!res.ok) {
      setError(t('error.remove_team'));
      return;
    }
    toast.success(t('toast.removed_count').replace('{count}', String(selectedIds.length)));
    await reload();
  }

  const showOrg = users.some((row) => (row.tenant_name ?? '') !== '');
  const roleOptions = (roles.length > 0 ? roles : Object.entries(ROLE_LABEL).map(([key, name]) => ({ key, name }))).filter(
    (r) => r.key !== 'platform_admin' && (ACCESS_KEYS.has(r.key) || r.source === 'custom' || r.key === draft.role),
  );
  const mfaOn = mfa.mode === 'required' || mfa.mode === 'optional';
  const mfaBanner =
    mfa.mode === 'required'
      ? t('mfa.banner_required')
          .replace('{missing}', String(mfa.missing))
          .replace('{users}', String(mfa.users))
      : mfa.mode === 'optional'
        ? t('mfa.banner_optional')
            .replace('{missing}', String(mfa.missing))
            .replace('{users}', String(mfa.users))
        : '';

  return (
    <Page title={t('page.title')} lede={t('page.lede')} loading={loading}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {mfaOn && mfa.missing > 0 && mfaBanner !== '' ? (
        <Alert tone={mfa.mode === 'required' ? 'warning' : 'info'}>{mfaBanner}</Alert>
      ) : null}
      {empty ? (
        <EmptyState title={t('page.title_2')}>{empty}</EmptyState>
      ) : (
        <>
          <div className="users-toolbar">
            <Toolbar value={filter} onChange={setFilter} placeholder={t('placeholder.name_username_or_extension')} count={String(total)} />
            <label className="users-team-filter">
              <span>{t('label.team')}</span>
              <select value={teamId} onChange={(e) => changeTeamFilter(e.target.value)}>
                <option value="">{t('filter.team_all')}</option>
                {teams.map((team) => (
                  <option key={team.id} value={team.id}>
                    {team.name}
                  </option>
                ))}
              </select>
            </label>
          </div>
          <p className="users-toolbar-help">{t('help.team_filter')}</p>
          {selectedIds.length > 0 ? (
            <div className="ax-toolbar users-bulk">
              <p className="ax-toolbar-count">{t('label.selected').replace('{count}', String(selectedIds.length))}</p>
              <label className="users-team-filter">
                <span>{t('label.assign_team')}</span>
                <select value={assignTeamId} onChange={(e) => setAssignTeamId(e.target.value)}>
                  <option value="">{t('filter.team_choose')}</option>
                  {teams.map((team) => (
                    <option key={team.id} value={team.id}>
                      {team.name}
                    </option>
                  ))}
                </select>
              </label>
              <Button variant="secondary" onClick={() => void onAssignTeam()} disabled={viewOnly || assignTeamId === ''}>
                {t('action.assign_team')}
              </Button>
              {teamId !== '' ? (
                <Button variant="secondary" onClick={() => void onRemoveFromTeam()} disabled={viewOnly}>
                  {t('action.remove_team')}
                </Button>
              ) : null}
              <Button variant="danger" disabled={viewOnly} onClick={() => { if (!viewOnly) setConfirmBulk(true); }}>
                {t('action.delete_selected')}
              </Button>
            </div>
          ) : null}
          {users.length === 0 ? (
            <EmptyState title={t('page.title_3')}>
              {query !== '' || teamId !== '' ? t('empty.search') : t('empty.body')}
            </EmptyState>
          ) : (
            <Table className="ax-table-compact">
              <thead>
                <tr>
                  <th className="ax-col-check">
                    <input
                      type="checkbox"
                      checked={allVisibleSelected}
                      disabled={viewOnly}
                      onChange={(e) => toggleAll(e.target.checked)}
                      aria-label={t('aria-label.select_all_visible_users')}
                    />
                  </th>
                  {showOrg ? <th>Organization</th> : null}
                  <th>Name</th>
                  <th>Username</th>
                  <th>Extension</th>
                  <th>{t('col.team')}</th>
                  <th>{t('label.role')}</th>
                  {mfaOn ? <th>{t('col.mfa')}</th> : null}
                  <th className="is-end"></th>
                </tr>
              </thead>
              <tbody>
                {users.map((row) => (
                  <tr key={row.id}>
                    <td className="ax-col-check">
                      <input
                        type="checkbox"
                        disabled={viewOnly}
                        checked={selected[row.id] === true}
                        onChange={(e) =>
                          setSelected((prev) => {
                            const next = { ...prev };
                            if (e.target.checked) {
                              next[row.id] = true;
                            } else {
                              delete next[row.id];
                            }
                            return next;
                          })
                        }
                        aria-label={t('aria-label.select_person').replace('{name}', row.username)}
                      />
                    </td>
                    {showOrg ? <td>{row.tenant_name ?? '—'}</td> : null}
                    <td>
                      {row.display_name}
                      {row.title || row.department ? (
                        <div className="users-row-sub">{[row.title, row.department].filter((v) => v).join(' · ')}</div>
                      ) : null}
                    </td>
                    <td>{row.username}</td>
                    <td>
                      {(row.extensions ?? [])
                        .map((link) => extLabel(link) + (link.relation === 'owner' ? '' : ' (' + link.relation + ')'))
                        .join(', ') || '—'}
                    </td>
                    <td>
                      {(row.teams ?? []).length === 0 ? (
                        '—'
                      ) : (
                        (row.teams ?? []).map((team, i) => (
                          <span key={team.id}>
                            {i > 0 ? ', ' : null}
                            <button type="button" className="users-team-cell ax-view-ok" onClick={() => changeTeamFilter(team.id)}>
                              {team.name}
                            </button>
                          </span>
                        ))
                      )}
                    </td>
                    <td>{roleLabel(row.roles)}</td>
                    {mfaOn ? (
                      <td>
                        {row.mfa_enabled ? (
                          <Badge tone="ok">{t('mfa.on')}</Badge>
                        ) : (
                          <Badge tone="warn">{t('mfa.off')}</Badge>
                        )}
                      </td>
                    ) : null}
                    <td className="is-end">
                      <Button variant="ghost" disabled={viewOnly} onClick={() => { if (!viewOnly) openEdit(row); }}>
                        {t('action.edit')}
                      </Button>
                      <Button variant="ghost" disabled={viewOnly} onClick={() => { if (!viewOnly) setConfirmId(row.id); }}>
                        Delete
                      </Button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </Table>
          )}
          <Pagination page={page} pageCount={pageCount} onPage={setPage} total={total} perPage={25} />
        </>
      )}

      {editing ? (
        <Modal
          title={t('page.edit_user')}
          hint={t('help.user_profile_not_extension')}
          onClose={() => {
            if (!saving) {
              setEditing(null);
            }
          }}
          footer={
            <>
              <Button variant="secondary" viewOk onClick={() => setEditing(null)} disabled={saving}>
                {t('action.cancel')}
              </Button>
              <Button variant="primary" onClick={() => void saveEdit()} disabled={viewOnly || saving || passwordLoading}>
                {t('action.save')}
              </Button>
            </>
          }
        >
          <form
            className="users-edit"
            onSubmit={(e) => {
              e.preventDefault();
              void saveEdit();
            }}
          >
            {modalError ? <Alert tone="danger">{modalError}</Alert> : null}
            <Fields compact>
              <Field name="display_name" label={t('label.display_name')} help={t('help.display_name')}>
                <input
                  value={draft.display_name}
                  onChange={(e) => setDraftField('display_name', e.target.value)}
                  required
                  autoComplete="name"
                />
              </Field>
              <Field name="username" label={t('label.username')} help={t('help.lowercase_letters_numbers_underscore')}>
                <input
                  value={draft.username}
                  onChange={(e) => setDraftField('username', e.target.value)}
                  required
                  autoComplete="username"
                />
              </Field>
              <Field name="email" label={t('label.email')} help={t('help.email')}>
                <input
                  type="email"
                  value={draft.email}
                  onChange={(e) => setDraftField('email', e.target.value)}
                  autoComplete="email"
                />
              </Field>
              <Field name="password" label={t('label.password')} help={t('help.password_edit')}>
                <div className="ax-actions-inline">
                  <input
                    type={passwordVisible ? 'text' : 'password'}
                    value={draft.password}
                    onChange={(e) => setDraftField('password', e.target.value)}
                    autoComplete="new-password"
                    spellCheck={false}
                    minLength={10}
                    placeholder={passwordLoading ? t('placeholder.loading_password') : t('placeholder.password')}
                    disabled={passwordLoading}
                  />
                  <Button type="button" variant="secondary" onClick={() => setPasswordVisible((v) => !v)} disabled={passwordLoading}>
                    {passwordVisible ? t('action.hide') : t('action.show')}
                  </Button>
                  <Button
                    type="button"
                    variant="secondary"
                    disabled={passwordLoading || draft.password === ''}
                    onClick={() => void copyPassword()}
                  >
                    {t('action.copy')}
                  </Button>
                  <Button type="button" variant="secondary" disabled={passwordLoading || saving} onClick={() => generatePassword()}>
                    {t('action.generate')}
                  </Button>
                </div>
              </Field>
              <Field name="role" label={t('label.role')} help={t('help.access')}>
                <select value={draft.role} onChange={(e) => setDraftField('role', e.target.value)}>
                  {roleOptions.map((row) => (
                    <option key={row.key} value={row.key}>
                      {t('role.' + row.key) !== 'role.' + row.key ? t('role.' + row.key) : ROLE_LABEL[row.key] ?? row.name}
                    </option>
                  ))}
                </select>
              </Field>
            </Fields>
            <h3 className="users-edit-section">{t('label.profile_details')}</h3>
            <p className="users-toolbar-help">{t('help.profile_details')}</p>
            <Fields compact>
              {DETAIL_KEYS.map((key) => (
                <Field key={key} name={key} label={t('label.' + key)} help={t('help.' + key)}>
                  {key === 'notes' ? (
                    <textarea
                      rows={3}
                      maxLength={2000}
                      value={draft.details[key]}
                      onChange={(e) => setDraftField('details', { ...draft.details, [key]: e.target.value })}
                    />
                  ) : (
                    <input
                      type={key.endsWith('_phone') || key === 'fax_number' ? 'tel' : 'text'}
                      list={key === 'timezone' ? 'users-timezones' : undefined}
                      value={draft.details[key]}
                      placeholder={t('placeholder.' + key) !== 'placeholder.' + key ? t('placeholder.' + key) : undefined}
                      autoComplete={AUTOCOMPLETE[key]}
                      onChange={(e) => setDraftField('details', { ...draft.details, [key]: e.target.value })}
                    />
                  )}
                </Field>
              ))}
            </Fields>
            <datalist id="users-timezones">
              {TIMEZONES.map((zone) => (
                <option key={zone} value={zone} />
              ))}
            </datalist>
            <p className="users-edit-ext">
              {t('label.linked_extension')}:{' '}
              {(editing.extensions ?? []).map((link) => extLabel(link)).join(', ') || '—'}
            </p>
          </form>
        </Modal>
      ) : null}

      {confirmId ? (
        <Confirm
          title={t('page.title_4')}
          body="The linked extension and SIP endpoint are removed too. This cannot be undone."
          confirmLabel="Delete"
          danger
          onCancel={() => setConfirmId(null)}
          onConfirm={() => void onDelete()}
        />
      ) : null}
      {confirmBulk ? (
        <Confirm
          title={t('page.delete_selected').replace('{count}', String(selectedIds.length))}
          body="Each selected person and their owner extension are removed. Staff without an extension are deleted on their own."
          confirmLabel="Delete selected"
          danger
          onCancel={() => setConfirmBulk(false)}
          onConfirm={() => void onBulkDelete()}
        />
      ) : null}
    </Page>
  );
}
