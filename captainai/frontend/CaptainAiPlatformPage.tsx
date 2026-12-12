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
import { UsageChecks } from './UsageChecks';
import { UsagePanel } from './UsagePanel';
import { VendorLogo } from './VendorLogos';
import './captainai.css';

export const routePath = '/captain-ai';

type CatalogVendor = {
  driver: string;
  name: string;
  blurb: string;
  available: boolean;
  stt?: boolean;
  speech?: boolean;
  voice_agents?: boolean;
  default_model: string;
  models: string[];
};

type AgentModels = { listen: string; think_provider: string; think: string };

type Vendor = {
  id: string;
  driver: string;
  label: string;
  enabled: boolean;
  model: string;
  language: string;
  is_default: boolean;
  price_minute: number | null;
  price_kchar: number | null;
  price_agent_minute: number | null;
  voice_agents: boolean;
  agent_models: AgentModels;
  currency: string;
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
  price_minute: string;
  price_kchar: string;
  price_agent_minute: string;
  voice_agents: boolean;
  agent_models: AgentModels;
  currency: string;
};

/** Which settings the vendor window shows. */
type Part = 'all' | 'account' | 'transcription' | 'agents';

const TRANSCRIPTION = ['transcription', 'speech'];
const AGENTS = ['voice_agent'];

function PartSetup({ vendor, rows, onEdit }: { vendor: Vendor; rows: Array<[string, string]>; onEdit: () => void }) {
  const t = useT('captainai');
  return (
    <div className="cai-part">
      <VendorLogo driver={vendor.driver} size={36} />
      <div className="cai-part__body">
        <strong>{vendor.label}</strong>
        {vendor.has_api_key ? null : <Badge tone="warn">{t('status.missing_key')}</Badge>}
        <dl className="cai-part__rows">
          {rows.map(([key, value]) => (
            <div key={key}>
              <dt>
                <ColHelp label={t(key)} help={t(key.replace('label.', 'help.'))} />
              </dt>
              <dd>{value}</dd>
            </div>
          ))}
        </dl>
      </div>
      <Button viewOk onClick={onEdit}>
        {t('action.edit')}
      </Button>
    </div>
  );
}

const emptyForm = (driver: string, name: string, model: string): VendorForm => ({
  driver,
  label: name,
  api_key: '',
  model,
  language: 'en',
  enabled: true,
  is_default: true,
  price_minute: '',
  price_kchar: '',
  price_agent_minute: '',
  voice_agents: false,
  agent_models: { listen: 'nova-3', think_provider: 'open_ai', think: 'gpt-4o-mini' },
  currency: 'USD',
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
  const [part, setPart] = useState<Part>('all');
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
    setPart('all');
    setForm(emptyForm(entry.driver, entry.name, entry.default_model));
  }

  function openEdit(v: Vendor, only: Part = 'all') {
    setPart(only);
    setForm({
      id: v.id,
      driver: v.driver,
      label: v.label,
      api_key: '',
      model: v.model,
      language: v.language,
      enabled: v.enabled,
      is_default: v.is_default,
      price_minute: v.price_minute === null ? '' : String(v.price_minute),
      price_kchar: v.price_kchar === null ? '' : String(v.price_kchar),
      price_agent_minute: v.price_agent_minute === null ? '' : String(v.price_agent_minute),
      voice_agents: v.voice_agents,
      agent_models: v.agent_models,
      currency: v.currency || 'USD',
    });
  }

  function setModels(patch: Partial<AgentModels>) {
    if (form) setForm({ ...form, agent_models: { ...form.agent_models, ...patch } });
  }

  async function testVendor(v: Vendor) {
    setBusy(true);
    const res = await api('POST', `/api/v1/captainai/platform/vendors/${v.id}/test`, {});
    setBusy(false);
    const status = res.ok ? (res.data as { status: string }).status : 'error';
    if (status === 'ok') toast.success(t('vendor_test.ok'));
    else toast.error(t(status === 'no_access' ? 'vendor_test.no_access' : 'vendor_test.error'));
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
      price_minute: form.price_minute,
      price_kchar: form.price_kchar,
      price_agent_minute: form.price_agent_minute,
      voice_agents: form.voice_agents,
      agent_models: form.agent_models,
      currency: form.currency,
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

  async function saveHardCap(row: Entitlement, hard: boolean) {
    const res = await api('PUT', `/api/v1/captainai/platform/entitlements/${row.tenant_id}`, {
      entitled: row.entitled,
      monthly_minute_cap: row.monthly_minute_cap,
      hard_cap: hard,
      notes: row.notes,
    });
    if (!res.ok) {
      toast.error(t('toast.cap_failed'));
      return;
    }
    setEnts((res.data as { entitlements: Entitlement[] }).entitlements ?? []);
  }

  const stt = vendors.find((v) => v.is_default && v.enabled) ?? vendors.find((v) => v.enabled) ?? null;
  const price = (n: number | null, currency: string): string => (n === null ? t('usage.no_price') : `${n} ${currency}`);
  const show = (p: Part): boolean => part === 'all' || part === p;
  const catalogEntry = form ? catalog.find((c) => c.driver === form.driver) : undefined;
  const models = catalogEntry?.models?.length ? catalogEntry.models : form?.model ? [form.model] : [];
  const can = (driver: string, feature: 'speech' | 'voice_agents'): boolean =>
    catalog.find((c) => c.driver === driver)?.[feature] !== false;
  const agentVendors = vendors.filter((v) => can(v.driver, 'voice_agents'));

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
            { id: 'transcription', label: t('tab.transcription') },
            { id: 'agents', label: t('tab.agents') },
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
                          <Button variant="ghost" disabled={busy} title={t('help.vendor_test')} onClick={() => void testVendor(configured)}>
                            {t('action.test_key')}
                          </Button>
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
                { key: 'hard', header: <ColHelp label={t('col.hard_cap')} help={t('help.col.hard_cap')} /> },
                { key: 'usage', header: <ColHelp label={t('col.usage')} help={t('help.col.usage')} /> },
                { key: 'actions', header: '' },
              ]}
              rows={ents.map((e) => ({
                key: e.tenant_id,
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
                hard: <Toggle checked={e.hard_cap} onChange={(v) => void saveHardCap(e, v)} />,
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

        <TabPanel id="transcription" current={tab}>
          {tab === 'transcription' ? (
            <>
              <Panel title={t('panel.transcription_setup')}>
                <p className="cai-hint">{t('hint.transcription_setup')}</p>
                {stt ? (
                  <PartSetup
                    vendor={stt}
                    rows={[
                      ['label.model', stt.model],
                      ['label.language', stt.language],
                      ['label.price_minute', price(stt.price_minute, stt.currency)],
                      ...(can(stt.driver, 'speech')
                        ? ([['label.price_kchar', price(stt.price_kchar, stt.currency)]] as [string, string][])
                        : []),
                    ]}
                    onEdit={() => openEdit(stt, 'transcription')}
                  />
                ) : (
                  <Alert tone="warning">{t('hint.transcription_none')}</Alert>
                )}
              </Panel>
              <UsageChecks features={TRANSCRIPTION} />
              <UsagePanel scope="platform" tenants={ents} features={TRANSCRIPTION} />
            </>
          ) : null}
        </TabPanel>

        <TabPanel id="agents" current={tab}>
          {tab === 'agents' ? (
            <>
              <Panel title={t('panel.agents_setup')}>
                <p className="cai-hint">{t('hint.agents_setup')}</p>
                {agentVendors.length === 0 ? <Alert tone="warning">{t('hint.agents_none')}</Alert> : null}
                {agentVendors.map((v) => (
                  <PartSetup
                    key={v.id}
                    vendor={v}
                    rows={[
                      ['label.voice_agents', t(v.voice_agents && v.enabled ? 'status.on' : 'status.off')],
                      ['label.think_model', v.agent_models.think],
                      ['label.listen_model', v.agent_models.listen],
                      ['label.price_agent_minute', price(v.price_agent_minute, v.currency)],
                    ]}
                    onEdit={() => openEdit(v, 'agents')}
                  />
                ))}
              </Panel>
              <UsageChecks features={AGENTS} />
              <UsagePanel scope="platform" tenants={ents} features={AGENTS} />
            </>
          ) : null}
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
            {show('account') ? (
              <section className="cai-form-part">
                <h3>{t('part.account')}</h3>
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
                  <Field name="currency" label={t('label.currency')} help={t('help.currency')}>
                    <input
                      maxLength={3}
                      value={form.currency}
                      onChange={(e) => setForm({ ...form, currency: e.target.value.toUpperCase() })}
                    />
                  </Field>
                  <Field name="enabled" label={t('label.enabled')} help={t('help.enabled')}>
                    <Toggle checked={form.enabled} onChange={(enabled) => setForm({ ...form, enabled })} />
                  </Field>
                </Fields>
              </section>
            ) : null}
            {show('transcription') ? (
              <section className="cai-form-part">
                <h3>{t('part.transcription')}</h3>
                <Fields>
                  <Field name="is_default" label={t('label.platform_default')} help={t('help.platform_default')}>
                    <Toggle
                      checked={form.is_default}
                      onChange={(is_default) => setForm({ ...form, is_default })}
                      onLabel={t('toggle.default')}
                      offLabel={t('toggle.not_default')}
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
                  <Field name="price_minute" label={t('label.price_minute')} help={t('help.price_minute')}>
                    <input
                      type="number"
                      min={0}
                      step="any"
                      value={form.price_minute}
                      onChange={(e) => setForm({ ...form, price_minute: e.target.value })}
                    />
                  </Field>
                  {can(form.driver, 'speech') ? (
                    <Field name="price_kchar" label={t('label.price_kchar')} help={t('help.price_kchar')}>
                      <input
                        type="number"
                        min={0}
                        step="any"
                        value={form.price_kchar}
                        onChange={(e) => setForm({ ...form, price_kchar: e.target.value })}
                      />
                    </Field>
                  ) : null}
                </Fields>
              </section>
            ) : null}
            {show('agents') && can(form.driver, 'voice_agents') ? (
              <section className="cai-form-part">
                <h3>{t('part.agents')}</h3>
                <Fields>
                  <Field name="voice_agents" label={t('label.voice_agents')} help={t('help.voice_agents')}>
                    <Toggle checked={form.voice_agents} onChange={(voice_agents) => setForm({ ...form, voice_agents })} />
                  </Field>
                  <Field name="think_provider" label={t('label.think_provider')} help={t('help.think_provider')}>
                    <select value={form.agent_models.think_provider} onChange={(e) => setModels({ think_provider: e.target.value })}>
                      <option value="open_ai">OpenAI</option>
                      <option value="anthropic">Anthropic</option>
                      <option value="google">Google</option>
                    </select>
                  </Field>
                  <Field name="think_model" label={t('label.think_model')} help={t('help.think_model')}>
                    <input value={form.agent_models.think} maxLength={64} onChange={(e) => setModels({ think: e.target.value })} />
                  </Field>
                  <Field name="listen_model" label={t('label.listen_model')} help={t('help.listen_model')}>
                    <input value={form.agent_models.listen} maxLength={64} onChange={(e) => setModels({ listen: e.target.value })} />
                  </Field>
                  <Field name="price_agent_minute" label={t('label.price_agent_minute')} help={t('help.price_agent_minute')}>
                    <input
                      type="number"
                      min={0}
                      step="any"
                      value={form.price_agent_minute}
                      onChange={(e) => setForm({ ...form, price_agent_minute: e.target.value })}
                    />
                  </Field>
                </Fields>
              </section>
            ) : null}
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
