import { useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  askFirst,
  Alert,
  Badge,
  Button,
  ColHelp,
  Field,
  Fields,
  Modal,
  Page,
  Panel,
  Tabs,
  TabPanel,
  Toggle,
  usePageLoading,
  useToast,
} from '@captaincore/ui';
import { PlatformUsage } from './PlatformUsage';
import { UsageChecks } from './UsageChecks';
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
  /** Voice agent settings this vendor offers; label and help are translation keys. */
  agent_settings: AgentSetting[];
};

type AgentSetting = {
  key: string;
  label: string;
  help: string;
  type: 'select' | 'text';
  default: string;
  choices?: Array<{ value: string; label: string }>;
};

type Vendor = {
  id: string;
  driver: string;
  label: string;
  enabled: boolean;
  model: string;
  language: string;
  is_default: boolean;
  voice_agents: boolean;
  agent_settings: Record<string, string>;
  has_api_key: boolean;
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
  voice_agents: boolean;
  agent_settings: Record<string, string>;
};

/** Which settings the vendor window shows. */
type Part = 'all' | 'account' | 'transcription' | 'agents';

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
  voice_agents: false,
  agent_settings: {},
});

export function CaptainAiPlatformPage() {
  const t = useT('captainai');
  const toast = useToast();
  const [loading, finish] = usePageLoading();
  const [tab, setTab] = useState('usage');
  const [error, setError] = useState<string | null>(null);
  const [queueDepth, setQueueDepth] = useState(0);
  const [catalog, setCatalog] = useState<CatalogVendor[]>([]);
  const [vendors, setVendors] = useState<Vendor[]>([]);
  const [form, setForm] = useState<VendorForm | null>(null);
  const [part, setPart] = useState<Part>('all');
  const [busy, setBusy] = useState(false);

  async function reload() {
    setError(null);
    const o = await api('GET', '/api/v1/captainai/platform/overview');
    if (!o.ok) {
      setError(o.status === 403 ? t('page.forbidden') : t('page.load_failed'));
      return;
    }
    const ov = o.data as { catalog?: CatalogVendor[]; vendors: Vendor[]; queue_depth: number };
    setCatalog(ov.catalog ?? []);
    setVendors(ov.vendors ?? []);
    setQueueDepth(ov.queue_depth ?? 0);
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
      voice_agents: v.voice_agents,
      agent_settings: v.agent_settings,
    });
  }

  function setSetting(key: string, value: string) {
    if (form) setForm({ ...form, agent_settings: { ...form.agent_settings, [key]: value } });
  }

  async function testVendor(v: Vendor) {
    setBusy(true);
    const res = await api('POST', `/api/v1/captainai/platform/vendors/${v.id}/test`, {});
    setBusy(false);
    const status = res.ok ? (res.data as { status: string }).status : 'error';
    if (status === 'ok') toast.success(t('vendor_test.ok'));
    else toast.error(t(`vendor_test.${['no_access', 'no_credits'].includes(status) ? status : 'error'}`));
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
      voice_agents: form.voice_agents,
      agent_settings: form.agent_settings,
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
    if (!(await askFirst(t('confirm.remove_vendor', { label: v.label }), { label: t('action.remove') }))) return;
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

  const stt = vendors.find((v) => v.is_default && v.enabled) ?? vendors.find((v) => v.enabled) ?? null;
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
        <Tabs
          aria-label={t('page.platform_title')}
          variant="bar"
          current={tab}
          onChange={setTab}
          tabs={[
            { id: 'usage', label: t('tab.usage_limits') },
            { id: 'vendors', label: t('tab.vendors') },
            { id: 'transcription', label: t('tab.transcription') },
            { id: 'agents', label: t('tab.agents') },
            { id: 'checks', label: t('tab.checks') },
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
                          {hasDefault ? <Badge>{t('badge.default')}</Badge> : null}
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
                            {t('vendor.transcribes', { model: configured.model, language: configured.language })}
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
                          <Button variant="danger" onClick={() => void removeVendor(configured)}>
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

        <TabPanel id="usage" current={tab}>
          <PlatformUsage />
        </TabPanel>

        <TabPanel id="transcription" current={tab}>
          <p className="cai-hint">{t('queue.waiting', { n: queueDepth })}</p>
          {tab === 'transcription' ? (
            <>
              <Panel title={t('panel.transcription_setup')}>
                <p className="cai-hint">{t('hint.transcription_setup')}</p>
                {stt ? (
                  <PartSetup
                    vendor={stt}
                    rows={[
                      ['label.model', stt.model],
                      ['label.stt_language', stt.language],
                    ]}
                    onEdit={() => openEdit(stt, 'transcription')}
                  />
                ) : (
                  <Alert tone="warning">{t('hint.transcription_none')}</Alert>
                )}
              </Panel>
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
                      ...(catalog.find((c) => c.driver === v.driver)?.agent_settings ?? []).map(
                        (f): [string, string] => [f.label, f.choices?.find((c) => c.value === v.agent_settings[f.key])?.label ?? v.agent_settings[f.key] ?? f.default],
                      ),
                    ]}
                    onEdit={() => openEdit(v, 'agents')}
                  />
                ))}
              </Panel>
            </>
          ) : null}
        </TabPanel>

        <TabPanel id="checks" current={tab}>
          <UsageChecks />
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
                  <Field name="language" label={t('label.stt_language')} help={t('help.stt_language')}>
                    <input value={form.language} onChange={(e) => setForm({ ...form, language: e.target.value })} />
                  </Field>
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
                  {(catalogEntry?.agent_settings ?? []).map((f) => (
                    <Field key={f.key} name={`agent_${f.key}`} label={t(f.label)} help={t(f.help)}>
                      {f.type === 'select' ? (
                        <select value={form.agent_settings[f.key] ?? f.default} onChange={(e) => setSetting(f.key, e.target.value)}>
                          {(f.choices ?? []).map((c) => (
                            <option key={c.value} value={c.value}>
                              {c.label}
                            </option>
                          ))}
                        </select>
                      ) : (
                        <input value={form.agent_settings[f.key] ?? ''} placeholder={f.default} maxLength={64} onChange={(e) => setSetting(f.key, e.target.value)} />
                      )}
                    </Field>
                  ))}
                </Fields>
              </section>
            ) : null}
            <div className="ax-form-foot">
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
