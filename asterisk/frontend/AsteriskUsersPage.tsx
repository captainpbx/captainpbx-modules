import { useEffect, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, FormBar, Page, Table, useToast, usePageLoading } from '@captaincore/ui';

export const routePath = '/asterisk/users';

type Row = {
  id: string;
  kind: string;
  label: string;
  username: string;
  status: string;
  tenant_slug?: string | null;
  secret?: string | null;
};

type TenantOpt = { id: string; name?: string; slug?: string };

export function AsteriskUsersPage() {
  const t = useT('asterisk');
  const toast = useToast();
  const [rows, setRows] = useState<Row[]>([]);
  const [tenants, setTenants] = useState<TenantOpt[]>([]);
  const [tenantId, setTenantId] = useState('');
  const [kind, setKind] = useState('ami');
  const [label, setLabel] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [secret, setSecret] = useState<string | null>(null);

  const [loading, finishLoading] = usePageLoading();

  async function reload(): Promise<void> {
    try {
    const res = await api('GET', '/api/v1/asterisk/users');
    if (!res.ok) {
      setError('Unable to load AMI/ARI users');
      return;
    }
    setError(null);
    setRows(Array.isArray(res.data.users) ? (res.data.users as Row[]) : []);
    } finally {
      finishLoading();
    }
  }

  async function loadTenants(): Promise<void> {
    const res = await api('GET', '/api/v1/tenants');
    if (!res.ok) {
      return;
    }
    const list = Array.isArray(res.data.tenants) ? (res.data.tenants as TenantOpt[]) : [];
    setTenants(list);
    setTenantId((current) => current || (list[0]?.id ?? ''));
  }

  useEffect(() => {
    void reload();
    void loadTenants();
  }, []);

  async function onSubmit(event: FormEvent): Promise<void> {
    event.preventDefault();
    const res = await api('POST', '/api/v1/asterisk/users', { kind, label, tenant_id: tenantId });
    if (!res.ok) {
      setError('Could not create user');
      return;
    }
    const user = res.data.user as Row | undefined;
    setSecret(user?.secret ?? null);
    setLabel('');
    toast.success(t('toast.ami_ari_user_created'));
    await reload();
  }

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={loading}
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {secret ? (
        <Alert tone="success">
          Secret (copy now): <code>{secret}</code>
        </Alert>
      ) : null}
      <FormBar onSubmit={onSubmit}>
        <label>
          {t('label.tenant')}
          <select value={tenantId} onChange={(e) => setTenantId(e.target.value)} required>
            {tenants.length === 0 ? <option value="">—</option> : null}
            {tenants.map((tenant) => (
              <option key={tenant.id} value={tenant.id}>
                {tenant.name || tenant.slug || tenant.id}
              </option>
            ))}
          </select>
        </label>
        <label>
          Kind
          <select value={kind} onChange={(e) => setKind(e.target.value)}>
            <option value="ami">AMI</option>
            <option value="ari">ARI</option>
          </select>
        </label>
        <label>
          Label
          <input
            value={label}
            onChange={(e) => setLabel(e.target.value)}
            placeholder={t('placeholder.crm')}
            required
            pattern="[a-z][a-z0-9]{1,31}"
          />
        </label>
        <Button type="submit" variant="primary" disabled={!tenantId}>{t('action.create')}</Button>
      </FormBar>
      <Table>
        <thead>
          <tr>
            <th>{t('label.tenant')}</th>
            <th>Kind</th>
            <th>Username</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          {rows.map((row) => (
            <tr key={row.id}>
              <td>{row.tenant_slug || '—'}</td>
              <td>{row.kind}</td>
              <td>{row.username}</td>
              <td>
                <Badge tone={row.status === 'active' ? 'ok' : 'muted'}>{row.status}</Badge>
              </td>
            </tr>
          ))}
        </tbody>
      </Table>
    </Page>
  );
}
