import { useEffect, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, CellTitle, DataTable, Field, Fields, Modal, Page, useToast, usePageLoading } from '@captaincore/ui';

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
  const [adding, setAdding] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [secret, setSecret] = useState<string | null>(null);

  const [loading, finishLoading] = usePageLoading();

  async function reload(): Promise<void> {
    try {
    const res = await api('GET', '/api/v1/asterisk/users');
    if (!res.ok) {
      setError(t('msg.unable_to_load_ami_ari_users'));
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
      setError(t('msg.could_not_create_user'));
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
      actions={
        <Button variant="primary" onClick={() => setAdding(true)}>
          {t('action.add_user')}
        </Button>
      }
    >
      {error && !adding ? <Alert tone="danger">{error}</Alert> : null}
      {secret ? (
        <Alert tone="success">
          {t('secret.once')} <code>{secret}</code>
        </Alert>
      ) : null}
      <DataTable
        label={t('page.title')}
        rows={rows}
        rowKey={(row) => row.id}
        empty={<p>{t('empty.users')}</p>}
        columns={[
          { key: 'username', label: t('col.username'), render: (row) => <CellTitle>{row.username}</CellTitle> },
          { key: 'kind', label: t('label.kind'), render: (row) => row.kind.toUpperCase() },
          { key: 'tenant', label: t('label.tenant'), render: (row) => row.tenant_slug || '—' },
          {
            key: 'status',
            label: t('col.status'),
            render: (row) => <Badge tone={row.status === 'active' ? 'ok' : 'muted'}>{row.status}</Badge>,
          },
        ]}
      />
      {adding ? (
        <Modal title={t('action.add_user')} hint={t('add.hint')} onClose={() => setAdding(false)}>
          <form onSubmit={(event) => void onSubmit(event)}>
            {error ? <Alert tone="danger">{error}</Alert> : null}
            <Fields>
              <Field name="tenant" label={t('label.tenant')} help={t('help.tenant')}>
                <select value={tenantId} onChange={(e) => setTenantId(e.target.value)} required>
                  {tenants.length === 0 ? <option value="">—</option> : null}
                  {tenants.map((tenant) => (
                    <option key={tenant.id} value={tenant.id}>
                      {tenant.name || tenant.slug || tenant.id}
                    </option>
                  ))}
                </select>
              </Field>
              <Field name="kind" label={t('label.kind')} help={t('help.kind')}>
                <select value={kind} onChange={(e) => setKind(e.target.value)}>
                  <option value="ami">AMI</option>
                  <option value="ari">ARI</option>
                </select>
              </Field>
              <Field name="label" label={t('label.label')} help={t('help.label')}>
                <input
                  value={label}
                  onChange={(e) => setLabel(e.target.value)}
                  placeholder={t('placeholder.crm')}
                  required
                  pattern="[a-z][a-z0-9]{1,31}"
                />
              </Field>
            </Fields>
            <div className="ax-form-foot">
              <Button viewOk onClick={() => setAdding(false)}>
                {t('action.cancel')}
              </Button>
              <Button type="submit" variant="primary" disabled={!tenantId}>
                {t('action.create')}
              </Button>
            </div>
          </form>
        </Modal>
      ) : null}
    </Page>
  );
}
