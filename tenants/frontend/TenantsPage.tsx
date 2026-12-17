import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { api, type Tenant } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { askFirst, Alert, Badge, Button, CellTitle, Field, Fields, Modal, Page, Panel, PanelGrid, Stepper, Table, Toggle, Toolbar, usePageLoading, useToast, useViewOnly } from '@captaincore/ui';
import { notifyApplyStateChanged } from '@captaincore/HeaderSyncApply';

type Props = {
  onChanged?: () => void;
};

type FormState = {
  name: string;
  slug: string;
  sip_domain: string;
  short_code: string;
  accept_unidentified_sip: boolean;
  max_users: string;
  max_extensions: string;
  max_supervisors: string;
  max_devices: string;
  max_concurrent_calls: string;
  max_outbound_calls: string;
  voicemail_max_mb: string;
  cdr_records_days: string;
  recordings_days: string;
};

const WIZARD_STEPS = [
  { id: 'identity', titleKey: 'page.title_2', hintKey: 'wizard.identity_hint' },
  { id: 'license', titleKey: 'page.title_4', hintKey: 'wizard.license_hint' },
] as const;

const emptyForm = (): FormState => ({
  name: '',
  slug: '',
  sip_domain: '',
  short_code: '',
  accept_unidentified_sip: false,
  max_users: '20',
  max_extensions: '20',
  max_supervisors: '5',
  max_devices: '20',
  max_concurrent_calls: '4',
  max_outbound_calls: '0',
  voicemail_max_mb: '500',
  cdr_records_days: '',
  recordings_days: '',
});

function fromTenant(tenant: Tenant): FormState {
  return {
    name: tenant.name,
    slug: tenant.slug,
    sip_domain: tenant.sip_domain ?? '',
    short_code: tenant.short_code ?? '',
    accept_unidentified_sip: !!tenant.accept_unidentified_sip,
    max_users: String(tenant.max_users ?? 20),
    max_extensions: String(tenant.max_extensions ?? 20),
    max_supervisors: String(tenant.max_supervisors ?? 5),
    max_devices: String(tenant.max_devices ?? 20),
    max_concurrent_calls: String(tenant.max_concurrent_calls ?? 4),
    max_outbound_calls: String(tenant.max_outbound_calls ?? 0),
    voicemail_max_mb: String(tenant.voicemail_max_mb ?? 500),
    cdr_records_days: tenant.cdr_records_days != null ? String(tenant.cdr_records_days) : '',
    recordings_days: tenant.recordings_days != null ? String(tenant.recordings_days) : '',
  };
}

function slugFromName(name: string): string {
  return name
    .toLowerCase()
    .trim()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 63);
}

function payloadFromForm(form: FormState): Record<string, unknown> {
  return {
    name: form.name,
    slug: form.slug,
    sip_domain: form.sip_domain,
    short_code: form.short_code,
    accept_unidentified_sip: form.accept_unidentified_sip,
    max_users: Number(form.max_users),
    max_extensions: Number(form.max_extensions),
    max_supervisors: Number(form.max_supervisors),
    max_devices: Number(form.max_devices),
    max_concurrent_calls: Number(form.max_concurrent_calls),
    max_outbound_calls: Number(form.max_outbound_calls),
    voicemail_max_mb: Number(form.voicemail_max_mb),
    cdr_records_days: form.cdr_records_days === '' ? null : Number(form.cdr_records_days),
    recordings_days: form.recordings_days === '' ? null : Number(form.recordings_days),
  };
}

function explainError(fields: Record<string, string[]> | undefined, fallback: string): string {
  if (fields?.sip_domain) {
    return 'SIP domain must be unique and look like a hostname.';
  }
  if (fields?.short_code) {
    return 'Short code must be unique (2–4 digits).';
  }
  if (fields?.slug) {
    return 'Slug must be unique, start with a letter, and use only lowercase letters, digits, and hyphens.';
  }
  if (fields?.max_users || fields?.max_extensions || fields?.max_supervisors || fields?.max_devices) {
    return 'Cannot lower a license cap below current usage.';
  }
  return fallback;
}

function FormFields({
  form,
  sipBase,
  slugLocked,
  onPatch,
  onSlugLock,
  keys,
}: {
  form: FormState;
  sipBase: string;
  slugLocked: boolean;
  onPatch: <K extends keyof FormState>(key: K, value: FormState[K]) => void;
  onSlugLock?: () => void;
  keys: Array<keyof FormState>;
}) {
  const t = useT('tenants');
  const compact = keys.some((key) => key.startsWith('max_') || key.endsWith('_days'));
  return (
    <Fields compact={compact}>
      {keys.map((key) => {
        if (key === 'name') {
          return (
            <Field key={key} name={key} label={t('label.name')} help={t('help.name')}>
              <input
                value={form.name}
                required
                autoComplete="off"
                onChange={(e) => {
                  const name = e.target.value;
                  onPatch('name', name);
                  if (!slugLocked) {
                    onPatch('slug', slugFromName(name));
                  }
                }}
              />
            </Field>
          );
        }
        if (key === 'slug') {
          return (
            <Field key={key} name={key} label={t('label.slug')} help={t('help.slug')}>
              <input
                value={form.slug}
                required
                autoComplete="off"
                spellCheck={false}
                onChange={(e) => {
                  onSlugLock?.();
                  onPatch('slug', e.target.value.toLowerCase());
                }}
              />
            </Field>
          );
        }
        if (key === 'sip_domain') {
          return (
            <Field key={key} name={key} label={t('label.sip_domain')} help={t('help.sip_domain')}>
              <input
                value={form.sip_domain}
                autoComplete="off"
                spellCheck={false}
                placeholder={form.slug ? form.slug + '.' + sipBase : '{slug}.' + sipBase}
                onChange={(e) => onPatch('sip_domain', e.target.value.toLowerCase())}
              />
            </Field>
          );
        }
        if (key === 'short_code') {
          return (
            <Field key={key} name={key} label={t('label.short_code')} help={t('help.short_code')}>
              <input
                value={form.short_code}
                inputMode="numeric"
                placeholder="01"
                onChange={(e) => onPatch('short_code', e.target.value)}
              />
            </Field>
          );
        }
        if (key === 'accept_unidentified_sip') {
          return (
            <Field key={key} name={key} label={t('label.accept_unidentified_sip')} help={t('help.accept_unidentified_sip')}>
              <Toggle
                checked={form.accept_unidentified_sip}
                onChange={(on) => onPatch('accept_unidentified_sip', on)}
                onLabel={t('toggle.on')}
                offLabel={t('toggle.off')}
              />
            </Field>
          );
        }
        const min = key === 'max_outbound_calls' ? 0 : 1;
        const placeholder =
          key === 'cdr_records_days' || key === 'recordings_days' ? t('placeholder.platform_default') : undefined;
        return (
          <Field key={key} name={key} label={t(`label.${key}`)} help={t(`help.${key}`)}>
            <input
              type="number"
              min={min}
              value={form[key]}
              placeholder={placeholder}
              onChange={(e) => onPatch(key, e.target.value)}
            />
          </Field>
        );
      })}
    </Fields>
  );
}

export const routePath = '/tenants';

export function TenantsPage({ onChanged }: Props) {
  const t = useT('tenants');
  const toast = useToast();
  const viewOnly = useViewOnly();
  const [tenants, setTenants] = useState<Tenant[]>([]);
  const [error, setError] = useState<string | null>(null);
  const [query, setQuery] = useState('');
  const [openId, setOpenId] = useState<string | null>(null);
  const [wizardOpen, setWizardOpen] = useState(false);
  const sipBase = tenants[0]?.sip_base ?? '';
  const [loading, finishLoading] = usePageLoading();

  async function reload(): Promise<void> {
    try {
      const res = await api('GET', '/api/v1/tenants');
      if (!res.ok) {
        setError(t('error.load_failed'));
        return;
      }
      const list = res.data.tenants;
      setTenants(Array.isArray(list) ? (list as Tenant[]) : []);
      setError(null);
    } finally {
      finishLoading();
    }
  }

  useEffect(() => {
    void reload();
  }, []);

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    if (q === '') {
      return tenants;
    }
    return tenants.filter((tenant) => {
      const hay = [
        tenant.name,
        tenant.slug,
        tenant.sip_domain ?? '',
        tenant.short_code ?? '',
        tenant.status,
        tenant.timezone,
      ]
        .join(' ')
        .toLowerCase();
      return hay.includes(q);
    });
  }, [tenants, query]);

  async function toggle(tenant: Tenant): Promise<void> {
    if (viewOnly) {
      return;
    }
    const path = tenant.status === 'active' ? '/disable' : '/enable';
    const res = await api('POST', '/api/v1/tenants/' + tenant.id + path);
    if (!res.ok) {
      setError(t('error.status_failed'));
      return;
    }
    toast.success(tenant.status === 'active' ? t('toast.tenant_disabled') : t('toast.tenant_enabled'));
    await reload();
    onChanged?.();
  }

  async function remove(tenant: Tenant): Promise<void> {
    if (viewOnly) {
      return;
    }
    if (!(await askFirst(t('confirm.delete_organization')))) {
      return;
    }
    const res = await api('DELETE', '/api/v1/tenants/' + tenant.id);
    if (!res.ok) {
      setError(t('error.status_failed'));
      return;
    }
    if (openId === tenant.id) {
      setOpenId(null);
    }
    toast.success(t('toast.tenant_deleted'));
    await reload();
    onChanged?.();
  }

  return (
    <Page
      title={t('page.title')}
      lede={
        <>
          {t('page.lede_1')}{' '}
          <code>100@{'{slug}.' + sipBase}</code>. {t('page.lede_2')}
        </>
      }
      loading={loading}
      actions={
        <>
          <Button variant="primary" disabled={viewOnly} onClick={() => { if (!viewOnly) setWizardOpen(true); }}>
            {t('action.add')}
          </Button>
        </>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <Toolbar
        value={query}
        onChange={setQuery}
        placeholder={t('placeholder.search_name_slug_sip_domain_short_code')}
        count={filtered.length + ' of ' + tenants.length}
      />
      <Table>
        <thead>
          <tr>
            <th>Name</th>
            <th>Slug</th>
            <th>SIP domain</th>
            <th>Short code</th>
            <th>Status</th>
            <th className="is-end">View more</th>
          </tr>
        </thead>
        <tbody>
          {filtered.length === 0 ? (
            <tr>
              <td colSpan={6} className="ax-table-empty">
                {tenants.length === 0 ? t('empty.none') : t('empty.filtered')}
              </td>
            </tr>
          ) : (
            filtered.map((tenant) => (
              <TenantRow
                key={tenant.id}
                tenant={tenant}
                sipBase={sipBase}
                expanded={openId === tenant.id}
                onToggleExpand={() => setOpenId((id) => (id === tenant.id ? null : tenant.id))}
                onToggleStatus={() => void toggle(tenant)}
                onDelete={() => void remove(tenant)}
                onSaved={async () => {
                  await reload();
                  onChanged?.();
                }}
                onError={setError}
              />
            ))
          )}
        </tbody>
      </Table>
      {wizardOpen ? (
        <CreateTenantWizard
          sipBase={sipBase}
          onClose={() => setWizardOpen(false)}
          onCreated={async () => {
            setWizardOpen(false);
            toast.success(t('toast.tenant_created'));
            await reload();
            onChanged?.();
          }}
        />
      ) : null}
    </Page>
  );
}

function TenantRow({
  tenant,
  sipBase,
  expanded,
  onToggleExpand,
  onToggleStatus,
  onDelete,
  onSaved,
  onError,
}: {
  tenant: Tenant;
  sipBase: string;
  expanded: boolean;
  onToggleExpand: () => void;
  onToggleStatus: () => void;
  onDelete: () => void;
  onSaved: () => Promise<void>;
  onError: (message: string | null) => void;
}) {
  const t = useT('tenants');
  const toast = useToast();
  const viewOnly = useViewOnly();
  const [form, setForm] = useState<FormState>(() => fromTenant(tenant));
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    setForm(fromTenant(tenant));
  }, [tenant]);

  function patch<K extends keyof FormState>(key: K, value: FormState[K]): void {
    setForm((prev) => ({ ...prev, [key]: value }));
  }

  async function onSave(event: FormEvent): Promise<void> {
    event.preventDefault();
    if (viewOnly) {
      return;
    }
    setSaving(true);
    const res = await api('PATCH', '/api/v1/tenants/' + tenant.id, payloadFromForm(form));
    setSaving(false);
    if (!res.ok) {
      onError(explainError(res.data.fields as Record<string, string[]> | undefined, t('error.update_failed')));
      return;
    }
    onError(null);
    toast.success(t('toast.tenant_saved'));
    notifyApplyStateChanged();
    await onSaved();
  }

  return (
    <>
      <tr className={expanded ? 'is-open' : undefined}>
        <td>
          <CellTitle>{tenant.name}</CellTitle>
        </td>
        <td>
          <code>{tenant.slug}</code>
        </td>
        <td>
          <code>{tenant.sip_domain ?? '—'}</code>
        </td>
        <td>
          <code>{tenant.short_code ?? '—'}</code>
        </td>
        <td>
          <Badge tone={tenant.status === 'active' ? 'ok' : 'warn'}>{tenant.status}</Badge>
        </td>
        <td className="is-end">
          <Button variant="ghost" viewOk onClick={onToggleExpand} aria-expanded={expanded}>
            {expanded ? 'Hide details' : 'View more'}
          </Button>
        </td>
      </tr>
      {expanded ? (
        <tr>
          <td colSpan={6} className="ax-detail">
            <form className="ax-detail-body" onSubmit={(e) => void onSave(e)}>
              <PanelGrid>
                <Panel title={t('page.title_2')}>
                  <FormFields
                    form={form}
                    sipBase={sipBase}
                    slugLocked
                    onPatch={patch}
                    keys={['name', 'slug']}
                  />
                </Panel>
                <Panel title={t('page.title_3')}>
                  <FormFields
                    form={form}
                    sipBase={sipBase}
                    slugLocked
                    onPatch={patch}
                    keys={['sip_domain', 'short_code', 'accept_unidentified_sip']}
                  />
                </Panel>
                <Panel title={t('page.title_4')}>
                  <p className="ax-help-text">
                    In use: {tenant.users_used ?? 0}/{tenant.max_users ?? '—'} users ·                     {tenant.extensions_used ?? 0}/
                    {tenant.max_extensions ?? '—'} extensions · {tenant.supervisors_used ?? 0}/
                    {tenant.max_supervisors ?? '—'} supervisors · {tenant.devices_used ?? 0}/{tenant.max_devices ?? '—'}{' '}
                    devices · {tenant.max_concurrent_calls ?? '—'} concurrent calls ·{' '}
                    {tenant.voicemail_max_mb ?? 500} MB voicemail
                  </p>
                  <FormFields
                    form={form}
                    sipBase={sipBase}
                    slugLocked
                    onPatch={patch}
                    keys={[
                      'max_users',
                      'max_extensions',
                      'max_supervisors',
                      'max_devices',
                      'max_concurrent_calls',
                      'max_outbound_calls',
                      'voicemail_max_mb',
                    ]}
                  />
                </Panel>
              </PanelGrid>
              <div className="ax-actions">
                <Button type="submit" variant="primary" disabled={saving || viewOnly}>
                  {saving ? 'Saving…' : 'Save settings'}
                </Button>
                <Button variant="secondary" disabled={viewOnly} onClick={onToggleStatus}>
                  {tenant.status === 'active' ? t('action.disable') : t('action.enable')}
                </Button>
                <Button variant="secondary" disabled={viewOnly} onClick={onDelete}>
                  {t('action.delete')}
                </Button>
              </div>
            </form>
          </td>
        </tr>
      ) : null}
    </>
  );
}

function CreateTenantWizard({
  sipBase,
  onClose,
  onCreated,
}: {
  sipBase: string;
  onClose: () => void;
  onCreated: () => Promise<void>;
}) {
  const t = useT('tenants');
  const viewOnly = useViewOnly();
  const [step, setStep] = useState(0);
  const [form, setForm] = useState<FormState>(emptyForm);
  const [slugLocked, setSlugLocked] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  function patch<K extends keyof FormState>(key: K, value: FormState[K]): void {
    setForm((prev) => ({ ...prev, [key]: value }));
  }

  const steps = WIZARD_STEPS.map((row) => ({
    id: row.id,
    title: t(row.titleKey),
    hint: t(row.hintKey),
  }));
  const current = steps[step] ?? steps[0];
  const stepKeys: Array<Array<keyof FormState>> = [
    ['name', 'slug', 'sip_domain', 'short_code'],
    ['max_users', 'max_extensions', 'max_supervisors', 'max_devices', 'max_concurrent_calls', 'max_outbound_calls', 'voicemail_max_mb'],
  ];

  async function finish(): Promise<void> {
    if (viewOnly) {
      return;
    }
    setSaving(true);
    const res = await api('POST', '/api/v1/tenants', payloadFromForm(form));
    setSaving(false);
    if (!res.ok) {
      setError(explainError(res.data.fields as Record<string, string[]> | undefined, t('error.create_failed')));
      return;
    }
    await onCreated();
  }

  function next(event: FormEvent): void {
    event.preventDefault();
    setError(null);
    if (step < WIZARD_STEPS.length - 1) {
      setStep((s) => s + 1);
      return;
    }
    void finish();
  }

  return (
    <Modal
      title={t('action.add') + ' — ' + current.title}
      eyebrow={'Step ' + (step + 1) + ' of ' + WIZARD_STEPS.length}
      hint={current.hint}
      onClose={onClose}
    >
      <Stepper steps={steps} current={step} />
      <form onSubmit={next}>
        {error ? <Alert tone="danger">{error}</Alert> : null}
        <FormFields
          form={form}
          sipBase={sipBase}
          slugLocked={slugLocked}
          onPatch={patch}
          onSlugLock={() => setSlugLocked(true)}
          keys={stepKeys[step] ?? []}
        />
        {step === 0 ? (
          <p className="ax-help-text">
            Leave SIP domain empty to use{' '}
            <code>
              {form.slug || '{slug}'}.{sipBase}
            </code>
            . Leave short code empty to assign the next free keypad code.
          </p>
        ) : null}
        <div className="ax-modal-foot">
          <Button variant="secondary" viewOk onClick={step === 0 ? onClose : () => setStep((s) => s - 1)}>
            {step === 0 ? 'Cancel' : 'Back'}
          </Button>
          <Button type="submit" variant="primary" disabled={saving || viewOnly}>
            {step === WIZARD_STEPS.length - 1 ? (saving ? t('action.creating') : t('action.create')) : 'Next'}
          </Button>
        </div>
      </form>
    </Modal>
  );
}
