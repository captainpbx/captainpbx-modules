import { useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  Badge,
  Button,
  ColHelp,
  Field,
  Fields,
  Modal,
  Page,
  Panel,
  Table,
  Tabs,
  TabPanel,
  Toggle,
  usePageLoading,
  useToast,
  useViewOnly,
} from '@captaincore/ui';
import { VendorLogo } from './VendorLogos';
import './captainai.css';

export const routePath = '/captain-ai';

type CatalogVendor = {
  driver: string;
  name: string;
  blurb: string;
  available: boolean;
  default_model: string;
  models: string[];
};

type Vendor = {
  id: string;
  driver: string;
  label: string;
  enabled: boolean;
  model: string;
  language: string;
  is_default: boolean;
  has_api_key: boolean;
};

type Entitlement = {
  tenant_id: string;
  tenant_name: string;
  entitled: boolean;
  monthly_minute_cap: number;
  hard_cap: boolean;
  notes: string;
  usage_seconds: number;
};

type VendorForm = {
  id?: string;
  driver: string;
  label: string;
  api_key: string;
  model: string;
  language: string;
  enabled: boolean;
  is_default: boolean;
};

const emptyForm = (driver: string, name: string, model: string): VendorForm => ({
  driver,
  label: name,
  api_key: '',
  model: model || 'nova-3',
  language: 'en',
  enabled: true,
  is_default: true,
});

export function CaptainAiPlatformPage() {
  const t = useT('captainai');
  const toast = useToast();
  const viewOnly = useViewOnly();
  const [loading, finish] = usePageLoading();
  const [tab, setTab] = useState('vendors');
  const [error, setError] = useState<string | null>(null);
  const [queueDepth, setQueueDepth] = useState(0);
  const [catalog, setCatalog] = useState<CatalogVendor[]>([]);
  const [vendors, setVendors] = useState<Vendor[]>([]);
  const [ents, setEnts] = useState<Entitlement[]>([]);
  const [form, setForm] = useState<VendorForm | null>(null);
  const [busy, setBusy] = useState(false);

  async function reload() {
    setError(null);
    const [o, e] = await Promise.all([
      api('GET', '/api/v1/captainai/platform/overview'),
      api('GET', '/api/v1/captainai/platform/entitlements'),
    ]);
    if (!o.ok || !e.ok) {
      setError(!o.ok && o.status === 403 ? t('page.forbidden') : t('page.load_failed'));
      return;
    }
    const ov = o.data as { catalog?: CatalogVendor[]; vendors: Vendor[]; queue_depth: number };
    setCatalog(ov.catalog ?? []);
    setVendors(ov.vendors ?? []);
    setQueueDepth(ov.queue_depth ?? 0);
    setEnts((e.data as { entitlements: Entitlement[] }).entitlements ?? []);
  }

  useEffect(() => {
    void reload().finally(finish);
  }, []);

  function openCreate(entry: CatalogVendor) {
    if (!entry.available) return;
    setForm(emptyForm(entry.driver, entry.name, entry.default_model));
  }

  function openEdit(v: Vendor) {
    setForm({
      id: v.id,
      driver: v.driver,
      label: v.label,
      api_key: '',
      model: v.model,
      language: v.language,
      enabled: v.enabled,
      is_default: v.is_default,
    });
  }

  async function saveVendor() {
    if (!form) return;
    setBusy(true);
    const body = {
      driver: form.driver,
      label: form.label,
      model: form.model,
      language: form.language,
      enabled: form.enabled,
      is_default: form.is_default,
      ...(form.api_key.trim() !== '' ? { api_key: form.api_key.trim() } : {}),
    };
    const res = form.id
      ? await api('PATCH', `/api/v1/captainai/platform/vendors/${form.id}`, body)
      : await api('POST', '/api/v1/captainai/platform/vendors', body);
    setBusy(false);
    if (!res.ok) {
      toast.error(
        formatApiError(
          res.data,
          form.id ? t('toast.vendor_update_failed') : t('toast.vendor_save_failed'),
        ),
      );
      return;
    }
    toast.success(form.id ? t('toast.vendor_updated') : t('toast.vendor_saved'));
    setForm(null);
    await reload();
  }

  async function removeVendor(v: Vendor) {
    if (!window.confirm(t('confirm.remove_vendor', { label: v.label }))) return;
    const res = await api('DELETE', `/api/v1/captainai/platform/vendors/${v.id}`, {});
    if (!res.ok) {
      toast.error(t('toast.vendor_remove_failed'));
      return;
    }
    toast.success(t('toast.vendor_removed'));
    await reload();
  }

  async function setDefault(v: Vendor) {
    const res = await api('PATCH', `/api/v1/captainai/platform/vendors/${v.id}`, { is_default: true });
    if (!res.ok) {
      toast.error(t('toast.default_failed'));
      return;
    }
    toast.success(t('toast.vendor_default', { label: v.label }));
    await reload();
  }

  async function toggleEntitled(row: Entitlement) {
    const res = await api('PUT', `/api/v1/captainai/platform/entitlements/${row.tenant_id}`, {
      entitled: !row.entitled,
      monthly_minute_cap: row.monthly_minute_cap,
      hard_cap: row.hard_cap,
      notes: row.notes,
    });
    if (!res.ok) {
      toast.error(t('toast.entitlement_failed'));
      return;
    }
    setEnts((res.data as { entitlements: Entitlement[] }).entitlements ?? []);
    toast.success(row.entitled ? t('toast.tenant_disabled') : t('toast.entitled'));
  }

  async function saveCap(row: Entitlement, cap: number) {
    const res = await api('PUT', `/api/v1/captainai/platform/entitlements/${row.tenant_id}`, {
      entitled: row.entitled,
      monthly_minute_cap: cap,
      hard_cap: row.hard_cap,
      notes: row.notes,
    });
    if (!res.ok) {
      toast.error(t('toast.cap_failed'));
      return;
    }
    setEnts((res.data as { entitlements: Entitlement[] }).entitlements ?? []);
  }

  const catalogEntry = form ? catalog.find((c) => c.driver === form.driver) : undefined;
  const models = catalogEntry?.models?.length ? catalogEntry.models : [form?.model || 'nova-3'];

  return (
    <Page title={t('page.platform_title')} lede={t('page.platform_lede')} loading={loading}>
      <div className="cai-page">
        {error ? <Alert tone="danger">{error}</Alert> : null}
        <div className="cai-kpis">
          <div className="cai-kpi">
            <div className="cai-kpi__label">
              <ColHelp label={t('kpi.queue_depth')} help={t('help.kpi.queue_depth')} />
            </div>
            <div className="cai-kpi__value">{queueDepth}</div>
          </div>
          <div className="cai-kpi">
            <div className="cai-kpi__label">
              <ColHelp label={t('kpi.vendors')} help={t('help.kpi.vendors')} />
            </div>
            <div className="cai-kpi__value">{vendors.length}</div>
          </div>
          <div className="cai-kpi">
            <div className="cai-kpi__label">
              <ColHelp label={t('kpi.entitled')} help={t('help.kpi.entitled')} />
            </div>
            <div className="cai-kpi__value">{ents.filter((e) => e.entitled).length}</div>
          </div>
        </div>

        <Tabs
          aria-label={t('page.platform_title')}
          variant="bar"
          current={tab}
          onChange={setTab}
          tabs={[
            { id: 'vendors', label: t('tab.vendors') },
            { id: 'tenants', label: t('tab.tenants') },
          ]}
        />

        <TabPanel id="vendors" current={tab}>
          <Panel title={t('panel.vendor_catalog')}>
            <p className="cai-hint">{t('hint.vendor_catalog')}</p>
            <div className="cai-vendor-grid">
              {catalog.map((entry) => {
                const configured = vendors.find((v) => v.driver === entry.driver) ?? null;
                const hasDefault = !!configured?.is_default;
                return (
                  <article
                    key={entry.driver}
                    className={`cai-vendor-card${entry.available ? '' : ' is-soon'}${hasDefault ? ' is-default' : ''}`}
                  >
                    <div className="cai-vendor-card__head">
                      <VendorLogo driver={entry.driver} size={44} />
                      <div className="cai-vendor-card__titles">
                        <h3>{entry.name}</h3>
                        <div className="cai-vendor-card__badges">
                          {entry.available ? (
                            <Badge tone="ok">{t('badge.available')}</Badge>
                          ) : (
                            <Badge tone="muted">{t('badge.coming_soon')}</Badge>
                          )}
                          {hasDefault ? <Badge tone="ok">{t('badge.default')}</Badge> : null}
                          {configured ? <Badge tone="muted">{t('badge.configured')}</Badge> : null}
                        </div>
                      </div>
                    </div>
                    <p className="cai-vendor-card__blurb">{entry.blurb}</p>
                    <div className="cai-vendor-card__actions">
                      {entry.available ? (
                        configured ? (
                          <Button variant="primary" viewOk onClick={() => openEdit(configured)}>
                            {t('action.edit')}
                          </Button>
                        ) : (
                          <Button variant="primary" onClick={() => openCreate(entry)}>
                            {t('action.configure')}
                          </Button>
                        )
                      ) : (
                        <Button disabled>{t('action.not_available')}</Button>
                      )}
                    </div>
                    {configured ? (
                      <div className="cai-vendor-config">
                        <div className="cai-vendor-config__meta">
                          <strong>{configured.label}</strong>
                          <span>
                            {configured.model} · {configured.language}
                            {configured.enabled ? '' : ` · ${t('status.disabled')}`}
                            {configured.is_default ? ` · ${t('status.default')}` : ''}
                            {configured.has_api_key ? '' : ` · ${t('status.missing_key')}`}
                          </span>
                        </div>
                        <div className="cai-vendor-config__actions">
                          {!configured.is_default ? (
                            <Button variant="ghost" onClick={() => void setDefault(configured)}>
                              {t('action.make_default')}
                            </Button>
                          ) : null}
                          <Button variant="ghost" onClick={() => void removeVendor(configured)}>
                            {t('action.remove')}
                          </Button>
                        </div>
                      </div>
                    ) : null}
                  </article>
                );
              })}
            </div>
            {catalog.length === 0 && !error ? <p className="cai-hint">{t('hint.catalog_empty')}</p> : null}
          </Panel>
        </TabPanel>

        <TabPanel id="tenants" current={tab}>
          <Panel title={t('panel.entitlements')}>
            <p className="cai-hint">{t('hint.entitlements')}</p>
            <Table
              columns={[
                { key: 'name', header: <ColHelp label={t('col.tenant')} help={t('help.col.tenant')} /> },
                { key: 'entitled', header: <ColHelp label={t('col.entitled')} help={t('help.col.entitled')} /> },
                { key: 'cap', header: <ColHelp label={t('col.cap')} help={t('help.col.cap')} /> },
                { key: 'usage', header: <ColHelp label={t('col.usage')} help={t('help.col.usage')} /> },
                { key: 'actions', header: '' },
              ]}
              rows={ents.map((e) => ({
                id: e.tenant_id,
                name: e.tenant_name,
                entitled: e.entitled ? 'Yes' : 'No',
                cap: (
                  <input
                    type="number"
                    min={0}
                    defaultValue={e.monthly_minute_cap}
                    style={{ width: '5rem' }}
                    disabled={viewOnly}
                    onBlur={(ev) => {
                      if (viewOnly) return;
                      const n = Number(ev.target.value);
                      if (!Number.isNaN(n) && n !== e.monthly_minute_cap) void saveCap(e, n);
                    }}
                  />
                ),
                usage: (e.usage_seconds / 60).toFixed(1),
                actions: (
                  <Button variant="ghost" onClick={() => void toggleEntitled(e)}>
                    {e.entitled ? t('action.disable') : t('action.entitle')}
                  </Button>
                ),
              }))}
              empty={t('empty.tenants')}
            />
          </Panel>
        </TabPanel>

        {form ? (
          <Modal
            title={
              form.id
                ? t('modal.edit', { name: form.label })
                : t('modal.configure', { name: catalogEntry?.name ?? form.driver })
            }
            onClose={() => setForm(null)}
          >
            <div className="cai-vendor-modal-logo">
              <VendorLogo driver={form.driver} size={48} />
              <div>
                <strong>{catalogEntry?.name ?? form.driver}</strong>
                <div className="cai-hint" style={{ margin: 0 }}>
                  {t('hint.vendor_modal')}
                </div>
              </div>
            </div>
            <Fields>
              <Field name="label" label={t('label.display_label')} help={t('help.display_label')}>
                <input value={form.label} onChange={(e) => setForm({ ...form, label: e.target.value })} />
              </Field>
              <Field
                name="api_key"
                label={t('label.api_key')}
                help={form.id ? t('help.api_key_edit') : t('help.api_key')}
              >
                <input
                  type="password"
                  value={form.api_key}
                  onChange={(e) => setForm({ ...form, api_key: e.target.value })}
                  autoComplete="off"
                  placeholder={form.id ? '••••••••' : ''}
                />
              </Field>
              <Field name="model" label={t('label.model')} help={t('help.model')}>
                <select value={form.model} onChange={(e) => setForm({ ...form, model: e.target.value })}>
                  {models.map((m) => (
                    <option key={m} value={m}>
                      {m}
                    </option>
                  ))}
                  {!models.includes(form.model) ? <option value={form.model}>{form.model}</option> : null}
                </select>
              </Field>
              <Field name="language" label={t('label.language')} help={t('help.language')}>
                <input value={form.language} onChange={(e) => setForm({ ...form, language: e.target.value })} />
              </Field>
              <Field name="enabled" label={t('label.enabled')} help={t('help.enabled')}>
                <Toggle checked={form.enabled} onChange={(enabled) => setForm({ ...form, enabled })} />
              </Field>
              <Field name="is_default" label={t('label.platform_default')} help={t('help.platform_default')}>
                <Toggle
                  checked={form.is_default}
                  onChange={(is_default) => setForm({ ...form, is_default })}
                  onLabel={t('toggle.default')}
                  offLabel={t('toggle.not_default')}
                />
              </Field>
            </Fields>
            <div className="cai-modal-actions">
              <Button viewOk onClick={() => setForm(null)}>{t('action.cancel')}</Button>
              <Button
                variant="primary"
                disabled={busy || (!form.id && !form.api_key.trim()) || !form.label.trim()}
                onClick={() => void saveVendor()}
              >
                {t('action.save_vendor')}
              </Button>
            </div>
          </Modal>
        ) : null}
      </div>
    </Page>
  );
}
