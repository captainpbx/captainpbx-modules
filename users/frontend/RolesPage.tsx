import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { api, type Tenant } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, Confirm, EmptyState, Field, Fields, Modal, Page, Pagination, Panel, TabPanel, Table, Tabs, usePageLoading, useToast } from '@captaincore/ui';
import './users.css';

type RoleRow = {
  id: string;
  key: string;
  name: string;
  scope: string;
  source?: string;
  description?: string | null;
  permissions: string[];
};

type PlatformAdminRow = {
  id: string;
  username: string;
  email: string | null;
  status: string;
  platform_readonly?: boolean;
};

type UserRow = {
  id: string;
  username: string;
  display_name: string;
  status: string;
  roles: string[];
  tenant_id?: string;
  tenant_name?: string;
};

const CATALOG_ASSIGNABLE = ['tenant_user', 'tenant_limited', 'tenant_readonly', 'tenant_admin'] as const;

const PAGE_SIZE = 25;

export const routePath = '/users/roles';

type Props = {
  currentTenantId: string;
  platformAdmin: boolean;
  /** Signed-in platform administrator who may view but not change anything. */
  readOnly?: boolean;
};

type SharedTab = 'logins' | 'members' | 'catalog' | 'custom';

/** Group `module.action` permissions by module id for the custom-role picker. */
function groupPermissionsByModule(permissions: string[]): Array<{ module: string; permissions: string[] }> {
  const buckets = new Map<string, string[]>();
  for (const perm of permissions) {
    const dot = perm.indexOf('.');
    const module = dot > 0 ? perm.slice(0, dot) : 'other';
    const list = buckets.get(module) ?? [];
    list.push(perm);
    buckets.set(module, list);
  }
  return Array.from(buckets.entries())
    .sort(([a], [b]) => a.localeCompare(b))
    .map(([module, perms]) => ({
      module,
      permissions: [...perms].sort((a, b) => a.localeCompare(b)),
    }));
}

function moduleTitle(module: string): string {
  if (module === 'other') {
    return 'Other';
  }
  if (module === 'queuecommand') {
    return 'Queues (portal)';
  }
  return module.charAt(0).toUpperCase() + module.slice(1);
}

function permissionLabel(perm: string): string {
  if (perm === 'queuecommand.wallboard') {
    return 'View wallboard';
  }
  if (perm === 'queuecommand.agent') {
    return 'Own queue desk';
  }
  if (perm === 'queuecommand.operate') {
    return 'Live queue controls';
  }
  return perm;
}

export function RolesPage({ currentTenantId, platformAdmin, readOnly = false }: Props) {
  const t = useT('users');
  const toast = useToast();
  const inTenant = currentTenantId !== '';
  const systemView = platformAdmin && !inTenant;

  const [tenants, setTenants] = useState<Tenant[]>([]);
  /** SYSTEM: '' = all tenants; otherwise filter to one tenant. */
  const [pickedTenant, setPickedTenant] = useState('');
  const effectiveTenantId = systemView ? pickedTenant : currentTenantId;

  function rowKey(row: UserRow): string {
    return systemView && row.tenant_id ? `${row.tenant_id}:${row.id}` : row.id;
  }

  function tenantLabel(id: string): string {
    return tenants.find((t) => t.id === id)?.name ?? id.slice(0, 8);
  }

  const [roles, setRoles] = useState<RoleRow[]>([]);
  const [grantable, setGrantable] = useState<string[]>([]);
  const [users, setUsers] = useState<UserRow[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [draftRoles, setDraftRoles] = useState<Record<string, string>>({});
  const [query, setQuery] = useState('');
  const [committedQuery, setCommittedQuery] = useState('');
  const [roleFilter, setRoleFilter] = useState('');
  const [page, setPage] = useState(1);
  const [listTotal, setListTotal] = useState(0);
  const [listPageCount, setListPageCount] = useState(1);
  const [tab, setTab] = useState<SharedTab>('members');
  const [catalogRole, setCatalogRole] = useState<string | null>(null);
  const [canWriteCustom, setCanWriteCustom] = useState(false);
  const [loading, finishLoading] = usePageLoading();

  const [staffUsername, setStaffUsername] = useState('');
  const [staffPassword, setStaffPassword] = useState('');
  const [staffName, setStaffName] = useState('');
  const [staffRole, setStaffRole] = useState(systemView ? 'tenant_admin' : 'tenant_admin');

  const [customKey, setCustomKey] = useState('');
  const [customName, setCustomName] = useState('');
  const [customDescription, setCustomDescription] = useState('');
  const [customPerms, setCustomPerms] = useState<Record<string, boolean>>({});
  const [editingCustomId, setEditingCustomId] = useState<string | null>(null);
  const [platformAdmins, setPlatformAdmins] = useState<PlatformAdminRow[]>([]);
  const [platUsername, setPlatUsername] = useState('');
  const [platPassword, setPlatPassword] = useState('');
  const [platPasswordVisible, setPlatPasswordVisible] = useState(false);
  const [platEmail, setPlatEmail] = useState('');
  const [platReadonly, setPlatReadonly] = useState(false);
  const [passwordAdmin, setPasswordAdmin] = useState<PlatformAdminRow | null>(null);
  const [newPlatPassword, setNewPlatPassword] = useState('');
  const [passwordVisible, setPasswordVisible] = useState(false);
  const [deleteAdmin, setDeleteAdmin] = useState<PlatformAdminRow | null>(null);

  const assignableOptions = useMemo(() => {
    const catalog = CATALOG_ASSIGNABLE.map((key) => ({ key, label: t('role.' + key), source: 'catalog' }));
    const custom = roles
      .filter((r) => r.source === 'custom')
      .map((r) => ({ key: r.key, label: r.name, source: 'custom' }));
    return [...catalog, ...custom];
  }, [roles, t]);

  const catalogOnly = useMemo(
    () => roles.filter((r) => r.source !== 'custom' && r.key !== 'platform_admin'),
    [roles],
  );
  const customRoles = useMemo(() => roles.filter((r) => r.source === 'custom'), [roles]);
  const systemCatalog = useMemo(() => roles.filter((r) => r.source !== 'custom'), [roles]);

  async function loadRoles(): Promise<void> {
    const qs =
      systemView && pickedTenant !== '' ? '?tenant_id=' + encodeURIComponent(pickedTenant) : '';
    const res = await api('GET', '/api/v1/users/roles' + qs);
    if (!res.ok) {
      setRoles([]);
      return;
    }
    const list = Array.isArray(res.data.roles) ? (res.data.roles as RoleRow[]) : [];
    setRoles(list.map((r) => ({ ...r, source: r.source ?? 'catalog' })));
    if (list[0]) {
      setCatalogRole((prev) => prev ?? list[0].key);
    }
  }

  async function loadUsers(): Promise<void> {
    if (!systemView && !currentTenantId) {
      setUsers([]);
      setListTotal(0);
      setListPageCount(1);
      return;
    }

    const params = new URLSearchParams({
      page: String(page),
      per_page: String(PAGE_SIZE),
      compact: '1',
    });
    if (committedQuery !== '') {
      params.set('q', committedQuery);
    }
    if (roleFilter !== '') {
      params.set('role', roleFilter);
    }
    if (systemView) {
      if (pickedTenant !== '') {
        params.set('tenant_id', pickedTenant);
      } else {
        params.set('all', '1');
      }
    }

    const res = await api('GET', '/api/v1/users?' + params.toString());
    if (!res.ok) {
      setUsers([]);
      setListTotal(0);
      setListPageCount(1);
      if (res.status !== 409) {
        setError(t('msg.unable_to_load_users'));
      }
      return;
    }
    const list = Array.isArray(res.data.users) ? (res.data.users as UserRow[]) : [];
    setUsers(list);
    setListTotal(typeof res.data.total === 'number' ? res.data.total : list.length);
    setListPageCount(typeof res.data.page_count === 'number' ? Math.max(1, res.data.page_count) : 1);
    const next: Record<string, string> = {};
    for (const row of list) {
      next[rowKey(row)] = row.roles[0] ?? 'tenant_user';
    }
    setDraftRoles(next);
  }

  async function loadGrantable(): Promise<void> {
    if (!platformAdmin) {
      setGrantable([]);
      setCanWriteCustom(false);
      return;
    }
    setCanWriteCustom(true);
    const res = await api('GET', '/api/v1/users/roles/grantable');
    if (res.ok && Array.isArray(res.data.permissions)) {
      setGrantable(res.data.permissions as string[]);
    } else {
      setGrantable([]);
    }
  }

  async function loadPlatformAdmins(): Promise<void> {
    if (!platformAdmin) {
      setPlatformAdmins([]);
      return;
    }
    const res = await api('GET', '/api/v1/auth/platform-admins');
    if (res.ok && Array.isArray(res.data.admins)) {
      setPlatformAdmins(res.data.admins as PlatformAdminRow[]);
    } else {
      setPlatformAdmins([]);
      if (!res.ok) {
        setError(typeof res.data.error === 'string' ? res.data.error : t('error.platform_admins_load'));
      }
    }
  }

  async function createPlatformAdmin(e: FormEvent): Promise<void> {
    e.preventDefault();
    if (readOnly) {
      return;
    }
    setError(null);
    const res = await api('POST', '/api/v1/auth/platform-admins', {
      username: platUsername.trim(),
      password: platPassword,
      email: platEmail.trim() || null,
      readonly: platReadonly,
    });
    if (!res.ok) {
      setError(typeof res.data.error === 'string' ? res.data.error : t('error.platform_admin_create'));
      return;
    }
    setPlatUsername('');
    setPlatPassword('');
    setPlatPasswordVisible(false);
    setPlatEmail('');
    setPlatReadonly(false);
    toast.success(t('toast.platform_admin_created'));
    await loadPlatformAdmins();
  }

  async function savePlatformAdminPassword(): Promise<void> {
    if (passwordAdmin === null) {
      return;
    }
    setError(null);
    const password = newPlatPassword.trim();
    if (password.length < 10) {
      setError(t('error.password_too_short'));
      return;
    }
    const res = await api('PATCH', '/api/v1/auth/platform-admins/' + passwordAdmin.id, { password });
    if (!res.ok) {
      setError(typeof res.data.message === 'string' ? res.data.message : t('error.platform_admin_password'));
      return;
    }
    setPasswordAdmin(null);
    setNewPlatPassword('');
    setPasswordVisible(false);
    toast.success(t('toast.platform_admin_password'));
  }

  async function confirmDeletePlatformAdmin(): Promise<void> {
    if (deleteAdmin === null) {
      return;
    }
    setError(null);
    const res = await api('DELETE', '/api/v1/auth/platform-admins/' + deleteAdmin.id);
    if (!res.ok) {
      setError(typeof res.data.message === 'string' ? res.data.message : t('error.platform_admin_delete'));
      setDeleteAdmin(null);
      return;
    }
    setDeleteAdmin(null);
    if (res.data.logged_out === true) {
      window.location.assign('/');
      return;
    }
    toast.success(t('toast.platform_admin_deleted'));
    await loadPlatformAdmins();
  }

  useEffect(() => {
    void (async () => {
      try {
        setError(null);
        setPage(1);
        setQuery('');
        setCommittedQuery('');
        setRoleFilter('');
        setTab('members');
        setStaffRole('tenant_admin');
        setEditingCustomId(null);
        if (systemView) {
          const t = await api('GET', '/api/v1/tenants');
          if (t.ok) {
            const list = Array.isArray(t.data.tenants) ? (t.data.tenants as Tenant[]) : [];
            setTenants(list);
            // Default: all tenants (empty picker) so the same user can appear once per tenant.
            setPickedTenant((prev) => (prev === '' || list.some((x) => x.id === prev) ? prev : ''));
          }
        } else {
          setTenants([]);
          setPickedTenant('');
        }
        await loadRoles();
        await loadGrantable();
        await loadPlatformAdmins();
      } finally {
        finishLoading();
      }
    })();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [currentTenantId, platformAdmin, systemView]);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      setCommittedQuery(query.trim());
      setPage(1);
    }, 300);
    return () => window.clearTimeout(timer);
  }, [query]);

  useEffect(() => {
    void loadRoles();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [pickedTenant, systemView]);

  useEffect(() => {
    if (tab !== 'members') {
      return;
    }
    void loadUsers();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [effectiveTenantId, systemView, page, committedQuery, roleFilter, tab]);

  const pageCount = Math.max(1, listPageCount);
  const safePage = Math.min(page, pageCount);
  const pageRows = users;
  const displayTotal = listTotal;

  const catalogList = systemView ? systemCatalog : catalogOnly;
  const selectedCatalog =
    catalogList.find((r) => r.key === catalogRole) ?? catalogList[0] ?? null;

  async function onAssign(row: UserRow): Promise<void> {
    if (readOnly) {
      return;
    }
    const tenantId = systemView ? row.tenant_id ?? effectiveTenantId : currentTenantId;
    if (!tenantId) {
      setError(t('msg.select_an_organization_first'));
      return;
    }
    const key = rowKey(row);
    const role = draftRoles[key] ?? 'tenant_user';
    const body: Record<string, string> = { role };
    if (systemView) {
      body.tenant_id = tenantId;
    }
    const res = await api('POST', `/api/v1/users/${row.id}/roles`, body);
    if (!res.ok) {
      setError(t('msg.could_not_assign_that_role'));
      return;
    }
    setError(null);
    toast.success(t('toast.role_updated'));
    await loadUsers();
  }

  async function onStaff(event: FormEvent): Promise<void> {
    event.preventDefault();
    if (readOnly) {
      return;
    }
    const tenantId = systemView ? pickedTenant || '' : currentTenantId;
    if (!tenantId) {
      setError(systemView ? t('msg.pick_a_specific_organization_before_creating') : t('msg.select_an_organization_first'));
      return;
    }
    const body: Record<string, string> = {
      username: staffUsername,
      password: staffPassword,
      display_name: staffName.trim() === '' ? staffUsername : staffName,
      role: staffRole,
    };
    if (systemView) {
      body.tenant_id = tenantId;
    }
    const res = await api('POST', '/api/v1/users', body);
    if (!res.ok) {
      setError(
        res.status === 409
          ? t('msg.this_organization_has_no_free_user_seats')
          : res.status === 403
            ? t('msg.you_cannot_create_users_here')
            : t('msg.could_not_create_staff_login'),
      );
      return;
    }
    setStaffUsername('');
    setStaffPassword('');
    setStaffName('');
    setError(null);
    toast.success(t('toast.staff_login_created'));
    await loadUsers();
    setTab('members');
  }

  function resetCustomForm(): void {
    setEditingCustomId(null);
    setCustomKey('');
    setCustomName('');
    setCustomDescription('');
    setCustomPerms({});
  }

  function startEditCustom(role: RoleRow): void {
    setEditingCustomId(role.id);
    setCustomKey(role.key);
    setCustomName(role.name);
    setCustomDescription(role.description ?? '');
    const next: Record<string, boolean> = {};
    for (const p of role.permissions) {
      next[p] = true;
    }
    setCustomPerms(next);
  }

  async function onSaveCustom(event: FormEvent): Promise<void> {
    event.preventDefault();
    if (readOnly) {
      return;
    }
    const permissions = Object.keys(customPerms).filter((k) => customPerms[k]);
    if (editingCustomId) {
      const res = await api('PATCH', `/api/v1/users/tenant-roles/${editingCustomId}`, {
        name: customName,
        description: customDescription,
        permissions,
        ...(effectiveTenantId !== '' ? { tenant_id: effectiveTenantId } : {}),
      });
      if (!res.ok) {
        setError(res.status === 422 ? t('msg.invalid_role_or_permissions_exceed_administr') : t('msg.could_not_update_role'));
        return;
      }
      toast.success(t('toast.custom_role_updated'));
    } else {
      const res = await api('POST', '/api/v1/users/tenant-roles', {
        key: customKey,
        name: customName,
        description: customDescription,
        permissions,
        ...(effectiveTenantId !== '' ? { tenant_id: effectiveTenantId } : {}),
      });
      if (!res.ok) {
        setError(
          res.status === 422
            ? t('msg.invalid_key_reserved_name_or_permissions_exc')
            : t('msg.could_not_create_role'),
        );
        return;
      }
      toast.success(t('toast.custom_role_created'));
    }
    setError(null);
    resetCustomForm();
    await loadRoles();
    await loadUsers();
  }

  async function onDeleteCustom(id: string): Promise<void> {
    const qs = effectiveTenantId !== '' ? '?tenant_id=' + encodeURIComponent(effectiveTenantId) : '';
    const res = await api('DELETE', `/api/v1/users/tenant-roles/${id}${qs}`);
    if (!res.ok) {
      setError(t('msg.could_not_delete_role'));
      return;
    }
    toast.success(t('toast.custom_role_deleted'));
    if (editingCustomId === id) {
      resetCustomForm();
    }
    await loadRoles();
    await loadUsers();
  }

  const grantableByModule = useMemo(() => groupPermissionsByModule(grantable), [grantable]);

  function setModulePerms(modulePerms: string[], checked: boolean): void {
    setCustomPerms((prev) => {
      const next = { ...prev };
      for (const perm of modulePerms) {
        next[perm] = checked;
      }
      return next;
    });
  }

  const tabs = [
    { id: 'members', label: t('tab.members'), badge: listTotal || undefined },
    { id: 'catalog', label: t('tab.catalog') },
    { id: 'custom', label: t('page.custom_roles'), badge: customRoles.length || undefined },
    { id: 'logins', label: t('tab.logins'), badge: platformAdmins.length || undefined },
  ];

  const lede = systemView
    ? t('page.roles_lede_system')
    : 'Assign catalog or custom roles for people in this organization. Custom roles cannot exceed Administrator permissions.';

  if (!platformAdmin) {
    return (
      <Page title={t('nav.users-roles')} lede={t('page.roles_platform_only')}>
        <EmptyState title={t('nav.users-roles')}>{t('page.roles_platform_only')}</EmptyState>
      </Page>
    );
  }

  return (
    <Page title={t('nav.users-roles')} lede={lede} loading={loading}>
      {error ? <Alert tone="danger">{error}</Alert> : null}

      {systemView ? (
        <div className="roles-tenant-picker">
          <label>
            <span>{t('text.organization_filter')}</span>
            <select
              value={pickedTenant}
              onChange={(e) => {
                setPickedTenant(e.target.value);
                setPage(1);
              }}
            >
              <option value="">{t('text.all_organizations')}</option>
              {tenants.map((t) => (
                <option key={t.id} value={t.id}>
                  {t.name}
                </option>
              ))}
            </select>
          </label>
        </div>
      ) : null}

      <div className="roles-shell">
          <Tabs
            aria-label={t('aria-label.roles_sections')}
            tabs={tabs}
            current={tab}
            onChange={(id) => setTab(id as SharedTab)}
          />

          <TabPanel id="logins" current={tab}>
              <div className="roles-logins">
              <Panel title={t('tab.platform_admins')}>
                <p className="roles-help">{t('page.platform_admins_help')}</p>
                {platformAdmins.length === 0 ? (
                  <EmptyState title={t('tab.platform_admins')}>{t('page.platform_admins_empty')}</EmptyState>
                ) : (
                  <Table>
                    <thead>
                      <tr>
                        <th>{t('label.username')}</th>
                        <th>{t('label.email')}</th>
                        <th>{t('label.status')}</th>
                        <th>{t('label.access')}</th>
                        <th />
                      </tr>
                    </thead>
                    <tbody>
                      {platformAdmins.map((row) => (
                        <tr key={row.id}>
                          <td>{row.username}</td>
                          <td>{row.email ?? '—'}</td>
                          <td>{row.status}</td>
                          <td>{row.platform_readonly ? t('label.view_only') : t('label.full_access')}</td>
                          <td>
                            {readOnly ? null : (
                            <div className="ax-row-actions">
                              <Button
                                type="button"
                                variant="ghost"
                                onClick={() => {
                                  setPasswordAdmin(row);
                                  setNewPlatPassword('');
                                  setPasswordVisible(false);
                                  setError(null);
                                }}
                              >
                                {t('action.change_password')}
                              </Button>
                              <Button
                                type="button"
                                variant="ghost"
                                disabled={
                                  platformAdmins.length < 2
                                  || (!row.platform_readonly && platformAdmins.filter((a) => !a.platform_readonly).length < 2)
                                }
                                title={
                                  !row.platform_readonly && platformAdmins.filter((a) => !a.platform_readonly).length < 2
                                    ? t('help.last_full_platform_admin')
                                    : platformAdmins.length < 2
                                      ? t('help.last_platform_admin')
                                      : undefined
                                }
                                onClick={() => setDeleteAdmin(row)}
                              >
                                {t('action.delete')}
                              </Button>
                            </div>
                            )}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </Table>
                )}
                {readOnly ? null : (
                <form className="roles-platform-form" onSubmit={(e) => void createPlatformAdmin(e)}>
                  <Fields compact>
                    <Field name="plat_username" label={t('label.username')} help={t('help.platform_admin_username')}>
                      <input
                        value={platUsername}
                        onChange={(e) => setPlatUsername(e.target.value)}
                        required
                        autoComplete="off"
                      />
                    </Field>
                    <Field name="plat_password" label={t('label.password')} help={t('help.platform_admin_password')}>
                      <div className="ax-actions-inline">
                        <input
                          type={platPasswordVisible ? 'text' : 'password'}
                          value={platPassword}
                          onChange={(e) => setPlatPassword(e.target.value)}
                          required
                          minLength={10}
                          autoComplete="new-password"
                          spellCheck={false}
                        />
                        <Button type="button" variant="secondary" onClick={() => setPlatPasswordVisible((v) => !v)}>
                          {platPasswordVisible ? t('action.hide') : t('action.show')}
                        </Button>
                      </div>
                    </Field>
                    <Field name="plat_email" label={t('label.email')}>
                      <input
                        type="email"
                        value={platEmail}
                        onChange={(e) => setPlatEmail(e.target.value)}
                        autoComplete="off"
                      />
                    </Field>
                    <label className="roles-readonly-opt">
                      <input
                        type="checkbox"
                        checked={platReadonly}
                        onChange={(e) => setPlatReadonly(e.target.checked)}
                      />
                      <span className="roles-check" aria-hidden="true" />
                      <span className="roles-readonly-copy">
                        <strong>{t('label.view_only')}</strong>
                        <small>{t('help.platform_readonly')}</small>
                      </span>
                    </label>
                  </Fields>
                  <div className="ax-page-actions">
                    <Button type="submit" variant="primary">{platReadonly ? t('action.create_view_only_admin') : t('action.create_platform_admin')}</Button>
                  </div>
                </form>
                )}
              </Panel>
              {passwordAdmin ? (
                <Modal
                  title={t('page.change_platform_password')}
                  onClose={() => {
                    setPasswordAdmin(null);
                    setNewPlatPassword('');
                  }}
                  footer={
                    <>
                      <Button
                        variant="secondary"
                        onClick={() => {
                          setPasswordAdmin(null);
                          setNewPlatPassword('');
                        }}
                      >
                        {t('action.cancel')}
                      </Button>
                      <Button variant="primary" onClick={() => void savePlatformAdminPassword()}>
                        {t('action.save')}
                      </Button>
                    </>
                  }
                >
                  <p className="roles-help">{t('help.change_platform_password', { username: passwordAdmin.username })}</p>
                  <Fields compact>
                    <Field name="plat_new_password" label={t('label.new_password')} help={t('help.platform_admin_password')}>
                      <input
                        type={passwordVisible ? 'text' : 'password'}
                        value={newPlatPassword}
                        onChange={(e) => setNewPlatPassword(e.target.value)}
                        required
                        minLength={10}
                        autoComplete="new-password"
                      />
                    </Field>
                  </Fields>
                  <div className="ax-row-actions">
                    <Button type="button" variant="secondary" onClick={() => setPasswordVisible((v) => !v)}>
                      {passwordVisible ? t('action.hide') : t('action.show')}
                    </Button>
                    <Button
                      type="button"
                      variant="secondary"
                      onClick={() => {
                        const bytes = new Uint8Array(8);
                        crypto.getRandomValues(bytes);
                        setNewPlatPassword(Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join(''));
                        setPasswordVisible(true);
                      }}
                    >
                      {t('action.generate')}
                    </Button>
                  </div>
                </Modal>
              ) : null}
              {deleteAdmin ? (
                <Confirm
                  title={t('page.delete_platform_admin')}
                  body={t('body.delete_platform_admin', { username: deleteAdmin.username })}
                  confirmLabel={t('action.delete')}
                  danger
                  onCancel={() => setDeleteAdmin(null)}
                  onConfirm={() => void confirmDeletePlatformAdmin()}
                />
              ) : null}
              <Panel title={systemView ? t('page.staff_title_system') : t('page.staff_title')}>
                <p className="roles-help">
                  {systemView
                    ? pickedTenant === ''
                      ? t('page.staff_help_pick_org')
                      : t('page.staff_help_system', { org: tenantLabel(pickedTenant) })
                    : t('page.staff_help')}
                </p>
                <form onSubmit={(e) => void onStaff(e)}>
                  <Fields compact>
                    <Field name="staff_username" label={t('label.username')}>
                      <input
                        value={staffUsername}
                        onChange={(e) => setStaffUsername(e.target.value)}
                        required
                        autoComplete="off"
                        disabled={systemView && pickedTenant === ''}
                      />
                    </Field>
                    <Field name="staff_password" label={t('label.password')}>
                      <input
                        type="password"
                        value={staffPassword}
                        onChange={(e) => setStaffPassword(e.target.value)}
                        required
                        minLength={10}
                        autoComplete="new-password"
                      />
                    </Field>
                    <Field name="staff_name" label={t('label.display_name')}>
                      <input value={staffName} onChange={(e) => setStaffName(e.target.value)} />
                    </Field>
                    <Field name="staff_role" label={t('label.role')}>
                      <select value={staffRole} onChange={(e) => setStaffRole(e.target.value)}>
                        {assignableOptions.map((row) => (
                          <option key={row.key} value={row.key}>
                            {row.label}
                          </option>
                        ))}
                      </select>
                    </Field>
                  </Fields>
                  <div className="ax-page-actions">
                    <Button type="submit" variant="secondary" disabled={systemView && pickedTenant === ''}>
                      {t('action.create_staff_login')}
                    </Button>
                  </div>
                </form>
              </Panel>
              </div>
            </TabPanel>

      {systemView && tenants.length === 0 ? (
        tab !== 'logins' ? (
        <EmptyState title={t('page.no_tenants')}>{t('page.no_tenants_help')}</EmptyState>
        ) : null
      ) : (
        <>
          <TabPanel id="members" current={tab}>
            <div className="roles-toolbar">
              <label className="roles-search">
                <span>{t('text.search')}</span>
                <input
                  type="search"
                  value={query}
                  placeholder={systemView ? t('placeholder.organization_username_or_name') : t('placeholder.username_or_name')}
                  onChange={(e) => {
                    setQuery(e.target.value);
                  }}
                />
              </label>
              <label>
                <span>{t('text.role')}</span>
                <select
                  value={roleFilter}
                  onChange={(e) => {
                    setRoleFilter(e.target.value);
                    setPage(1);
                  }}
                >
                  <option value="">{t('text.all_roles')}</option>
                  {assignableOptions.map((opt) => (
                    <option key={opt.key} value={opt.key}>
                      {opt.label}
                    </option>
                  ))}
                </select>
              </label>
              <span className="roles-count">
                {displayTotal === 0
                  ? t('page.no_members')
                  : t('page.members_range', {
                      from: String((safePage - 1) * PAGE_SIZE + 1),
                      to: String(Math.min(safePage * PAGE_SIZE, displayTotal)),
                      total: String(displayTotal),
                    })}
              </span>
            </div>
            <Table>
              <thead>
                <tr>
                  {systemView ? <th>{t('col.organization')}</th> : null}
                  <th>{t('label.username')}</th>
                  <th>{t('col.name')}</th>
                  <th>{t('text.role')}</th>
                  <th>{t('label.status')}</th>
                  <th className="is-end"></th>
                </tr>
              </thead>
              <tbody>
                {pageRows.map((row) => {
                  const key = rowKey(row);
                  return (
                    <tr key={key}>
                      {systemView ? (
                        <td>
                          <span className="roles-tenant-cell">{row.tenant_name ?? tenantLabel(row.tenant_id ?? '')}</span>
                        </td>
                      ) : null}
                      <td>{row.username}</td>
                      <td>{row.display_name}</td>
                      <td>
                        <select
                          aria-label={'Role for ' + row.username}
                          value={draftRoles[key] ?? 'tenant_user'}
                          disabled={readOnly}
                          onChange={(e) => setDraftRoles((prev) => ({ ...prev, [key]: e.target.value }))}
                        >
                          {assignableOptions.map((opt) => (
                            <option key={opt.key} value={opt.key}>
                              {opt.label}
                            </option>
                          ))}
                        </select>
                      </td>
                      <td>
                        <Badge tone={row.status === 'active' ? 'ok' : 'muted'}>{row.status}</Badge>
                      </td>
                      <td className="is-end">
                        <Button variant="primary" disabled={readOnly} onClick={() => void onAssign(row)}>
                          {t('action.save')}
                        </Button>
                      </td>
                    </tr>
                  );
                })}
                {pageRows.length === 0 ? (
                  <tr>
                    <td colSpan={systemView ? 6 : 5} className="roles-empty-row">
                      {t('text.no_members_match_this_filter')}
                    </td>
                  </tr>
                ) : null}
              </tbody>
            </Table>
            <div className="roles-pager">
              <Pagination
                page={safePage}
                pageCount={pageCount}
                onPage={setPage}
                total={displayTotal}
                perPage={PAGE_SIZE}
              />
            </div>
          </TabPanel>

          <TabPanel id="catalog" current={tab}>
            <CatalogPanel
              roles={catalogList}
              selected={selectedCatalog}
              onSelect={setCatalogRole}
              showScope={systemView}
            />
          </TabPanel>

          <TabPanel id="custom" current={tab}>
              {systemView && pickedTenant === '' ? (
                <EmptyState title={t('page.custom_roles')}>{t('text.select_an_organization_to_define_custom_acce')}</EmptyState>
              ) : !canWriteCustom ? (
                <EmptyState title={t('page.custom_roles')}>{t('text.only_the_platform_administrator_can_create_c')}</EmptyState>
              ) : (
                <div className="roles-custom">
                  <div className="roles-custom__list">
                    <header>
                      <strong>{t('page.custom_roles')}</strong>
                      <Button type="button" variant="ghost" onClick={resetCustomForm}>{t('action.new')}</Button>
                    </header>
                    <ul>
                      {customRoles.map((role) => (
                        <li key={role.id}>
                          <button type="button" className={editingCustomId === role.id ? 'is-active' : undefined} onClick={() => startEditCustom(role)}>
                            <span>{role.name}</span>
                            <code>{role.key}</code>
                          </button>
                          <Button type="button" variant="danger" onClick={() => void onDeleteCustom(role.id)}>
                            {t('action.delete')}
                          </Button>
                        </li>
                      ))}
                      {customRoles.length === 0 ? <li className="roles-help">{t('text.no_custom_roles_yet')}</li> : null}
                    </ul>
                  </div>
                  <Panel title={editingCustomId ? t('title.edit_custom_role') : t('title.create_custom_role')}>
                    <p className="roles-help">
                      Permissions cannot exceed the Administrator set ({grantable.length} available).
                    </p>
                    <form onSubmit={(e) => void onSaveCustom(e)}>
                      <Fields compact>
                        <Field name="custom_key" label={t('label.key')} help={t('help.lowercase_letters_numbers_underscore')}>
                          <input
                            value={customKey}
                            onChange={(e) => setCustomKey(e.target.value)}
                            required={!editingCustomId}
                            disabled={editingCustomId !== null}
                            pattern="[a-z0-9_]+"
                            autoComplete="off"
                          />
                        </Field>
                        <Field name="custom_name" label={t('label.name')}>
                          <input value={customName} onChange={(e) => setCustomName(e.target.value)} required />
                        </Field>
                        <Field name="custom_description" label={t('label.description')}>
                          <input value={customDescription} onChange={(e) => setCustomDescription(e.target.value)} />
                        </Field>
                      </Fields>
                      <div className="roles-perm-picker">
                        <strong>{t('text.permissions_by_module')}</strong>
                        <p className="roles-help">
                          Pick only what this role needs. Ceiling is Administrator ({grantable.length} keys).
                        </p>
                        <div className="roles-perm-modules">
                          {grantableByModule.map((group) => {
                            const selectedCount = group.permissions.filter((p) => customPerms[p]).length;
                            const allOn = selectedCount === group.permissions.length && group.permissions.length > 0;
                            const someOn = selectedCount > 0 && !allOn;
                            return (
                              <details key={group.module} className="roles-perm-module" open={selectedCount > 0}>
                                <summary>
                                  <span className="roles-perm-module__title">{moduleTitle(group.module)}</span>
                                  <span className="roles-perm-module__meta">
                                    {selectedCount}/{group.permissions.length}
                                  </span>
                                  <span
                                    className="roles-perm-module__bulk"
                                    onClick={(e) => e.preventDefault()}
                                    onKeyDown={(e) => e.stopPropagation()}
                                  >
                                    <button
                                      type="button"
                                      className={allOn ? 'is-active' : someOn ? 'is-partial' : undefined}
                                      disabled={readOnly}
                                      onClick={() => setModulePerms(group.permissions, !allOn)}
                                    >
                                      {allOn ? t('text.clear') : t('text.all')}
                                    </button>
                                  </span>
                                </summary>
                                <div className="roles-perm-grid roles-perm-grid--check">
                                  {group.permissions.map((perm) => (
                                    <label key={perm}>
                                      <input
                                        type="checkbox"
                                        disabled={readOnly}
                                        checked={!!customPerms[perm]}
                                        onChange={(e) =>
                                          setCustomPerms((prev) => ({ ...prev, [perm]: e.target.checked }))
                                        }
                                      />
                                      <code>{perm.slice(group.module.length + 1) || perm}</code>
                                      <span className="roles-perm-full" title={perm}>
                                        {permissionLabel(perm)}
                                      </span>
                                    </label>
                                  ))}
                                </div>
                              </details>
                            );
                          })}
                        </div>
                      </div>
                      <div className="ax-page-actions">
                        <Button type="submit" variant="primary" disabled={readOnly}>
                          {editingCustomId ? t('text.save_role') : t('text.create_role')}
                        </Button>
                        {editingCustomId ? (
                          <Button type="button" variant="ghost" viewOk onClick={resetCustomForm}>{t('action.cancel')}</Button>
                        ) : null}
                      </div>
                    </form>
                  </Panel>
                </div>
              )}
            </TabPanel>
        </>
      )}
      </div>
    </Page>
  );
}

function CatalogPanel({
  roles,
  selected,
  onSelect,
  showScope,
}: {
  roles: RoleRow[];
  selected: RoleRow | null;
  onSelect: (key: string) => void;
  showScope: boolean;
}) {
  const t = useT('users');
  return (
    <div className="roles-catalog">
      <div className="roles-catalog__list">
        <header>
          <strong>{t('text.roles')}</strong>
          <span>{roles.length}</span>
        </header>
        <ul>
          {roles.map((row) => (
            <li key={row.id}>
              <button
                type="button"
                className={selected?.key === row.key ? 'is-active' : undefined}
                onClick={() => onSelect(row.key)}
              >
                <span>{row.name}</span>
                <code>{row.key}</code>
                {showScope ? <Badge>{row.scope}</Badge> : null}
              </button>
            </li>
          ))}
        </ul>
      </div>
      <div className="roles-catalog__detail">
        {selected ? (
          <>
            <header>
              <div>
                <strong>{selected.name}</strong>
                <code>{selected.key}</code>
              </div>
              {showScope ? <Badge>{selected.scope}</Badge> : null}
            </header>
            <p className="roles-help">
              {selected.permissions.length} permission{selected.permissions.length === 1 ? '' : 's'}
              {selected.source === 'catalog' ? t('text.built_in_read_only') : ''}.
            </p>
            <ul className="roles-perm-grid">
              {selected.permissions.map((perm) => (
                <li key={perm}>
                  <code title={perm}>{permissionLabel(perm)}</code>
                </li>
              ))}
            </ul>
            {selected.permissions.length === 0 ? (
              <p className="roles-help">{t('text.no_module_permissions_listed_platform_identi')}</p>
            ) : null}
          </>
        ) : (
          <EmptyState title={t('page.no_roles')}>{t('text.role_catalog_is_empty')}</EmptyState>
        )}
      </div>
    </div>
  );
}
