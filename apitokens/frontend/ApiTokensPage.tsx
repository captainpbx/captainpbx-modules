import { useEffect, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  Badge,
  Button,
  CellSub,
  CellTitle,
  Confirm,
  DataTable,
  Field,
  Fields,
  Modal,
  Page,
  Tabs,
  usePageLoading,
  useToast,
} from '@captaincore/ui';
import './apitokens.css';
import { SystemApiReference, SystemApiStart } from './SystemApiGuide';

export const routePath = '/settings/api';

type AccessLevel = 'none' | 'read' | 'write' | 'admin';

type ResourceDef = {
  id: string;
  label: string;
  levels: string[];
};

type TokenRow = {
  id: string;
  name: string;
  notes?: string | null;
  token_prefix: string;
  access_summary: string;
  enabled: boolean;
  expires_at?: string | null;
  last_used_at?: string | null;
  created_at?: string | null;
};

type CreatedSecrets = {
  refresh_token: string;
  access_token: string;
  expires_in: number;
  name: string;
};

const LEVEL_LABEL: Record<AccessLevel, string> = {
  none: 'No access',
  read: 'Read-only',
  write: 'Read and write',
  admin: 'Admin',
};

const PRESETS: Record<string, Record<string, AccessLevel>> = {
  // reporter is applied dynamically: every resource that offers Read → read
  // (except api_tokens - machine tokens should not manage other tokens).
  provisioning: {
    users: 'write',
    extensions: 'write',
    devices: 'write',
    groups: 'write',
  },
  routes: {
    trunks: 'write',
    inbound: 'write',
    outbound: 'write',
    businesshours: 'write',
  },
  voice: {
    ivr: 'write',
    voicemail: 'write',
    announcements: 'write',
    prompts: 'write',
  },
};

function emptyAccess(resources: ResourceDef[]): Record<string, AccessLevel> {
  const out: Record<string, AccessLevel> = {};
  for (const r of resources) {
    out[r.id] = 'none';
  }
  return out;
}

/** Read-only reporter: all resources with a read level → read; leave admin-only rows at none. */
function readOnlyReporterAccess(resources: ResourceDef[]): Record<string, AccessLevel> {
  const next = emptyAccess(resources);
  for (const r of resources) {
    if (r.id === 'api_tokens') {
      continue;
    }
    if (r.levels.includes('read')) {
      next[r.id] = 'read';
    }
  }
  return next;
}

export function ApiTokensPage() {
  const t = useT('apitokens');
  const toast = useToast();
  const [tokens, setTokens] = useState<TokenRow[]>([]);
  const [resources, setResources] = useState<ResourceDef[]>([]);
  const [loading, finishLoading] = usePageLoading();
  const [error, setError] = useState<string | null>(null);
  const [creating, setCreating] = useState(false);
  const [name, setName] = useState('');
  const [notes, setNotes] = useState('');
  const [access, setAccess] = useState<Record<string, AccessLevel>>({});
  const [saving, setSaving] = useState(false);
  const [secrets, setSecrets] = useState<CreatedSecrets | null>(null);
  const [revokeId, setRevokeId] = useState<string | null>(null);
  const [fullConfirm, setFullConfirm] = useState('');
  const [tab, setTab] = useState<string>('');

  async function reload() {
    setError(null);
    try {
      const [listRes, catalogRes] = await Promise.all([
        api('GET', '/api/v1/api-tokens'),
        api('GET', '/api/v1/api-tokens/access-catalog'),
      ]);
      if (!listRes.ok) {
        setError(typeof listRes.data.error === 'string' ? listRes.data.error : t('msg.unable_to_load_api_tokens'));
        setTokens([]);
        return;
      }
      if (!catalogRes.ok) {
        setError(t('msg.unable_to_load_access_catalog'));
        return;
      }
      const catalog = Array.isArray(catalogRes.data.resources) ? (catalogRes.data.resources as ResourceDef[]) : [];
      setResources(catalog);
      setAccess((prev) => (Object.keys(prev).length ? prev : emptyAccess(catalog)));
      const list = Array.isArray(listRes.data.tokens) ? (listRes.data.tokens as TokenRow[]) : [];
      setTokens(list);
      setTab((cur) => cur || (list.length ? 'tokens' : 'start'));
    } finally {
      finishLoading();
    }
  }

  useEffect(() => {
    void reload();
  }, []);

  function applyPreset(key: string) {
    if (key === 'reporter') {
      setAccess(readOnlyReporterAccess(resources));
      return;
    }
    const preset = PRESETS[key];
    if (!preset) {
      return;
    }
    setAccess(() => {
      const next = emptyAccess(resources);
      for (const [id, level] of Object.entries(preset)) {
        if (resources.some((r) => r.id === id && r.levels.includes(level))) {
          next[id] = level;
        }
      }
      return next;
    });
  }

  function applyFullTenant() {
    if (fullConfirm.trim().toLowerCase() !== 'full access') {
      toast.error(t('toast.type_full_access_to_confirm_the_dangerous_preset'));
      return;
    }
    setAccess(() => {
      const next = emptyAccess(resources);
      for (const r of resources) {
        if (r.id === 'api_tokens') {
          next[r.id] = 'none';
          continue;
        }
        if (r.levels.includes('admin')) {
          next[r.id] = 'admin';
        } else if (r.levels.includes('write')) {
          next[r.id] = 'write';
        } else if (r.levels.includes('read')) {
          next[r.id] = 'read';
        }
      }
      return next;
    });
    setFullConfirm('');
    toast.success(t('toast.matrix_filled_review_before_creating'));
  }

  async function onCreate(e: FormEvent) {
    e.preventDefault();
    setSaving(true);
    const res = await api('POST', '/api/v1/api-tokens', {
      name: name.trim(),
      notes: notes.trim() || null,
      access,
    });
    setSaving(false);
    if (!res.ok) {
      const msg =
        typeof res.data.message === 'string'
          ? res.data.message
          : res.data.error === 'validation'
            ? 'Check the access matrix and name'
            : 'Could not create token';
      toast.error(msg);
      return;
    }
    setSecrets({
      refresh_token: String(res.data.refresh_token ?? ''),
      access_token: String(res.data.access_token ?? ''),
      expires_in: typeof res.data.expires_in === 'number' ? res.data.expires_in : 3600,
      name: name.trim(),
    });
    setCreating(false);
    setName('');
    setNotes('');
    setAccess(emptyAccess(resources));
    await reload();
  }

  async function onRevoke() {
    if (!revokeId) {
      return;
    }
    const id = revokeId;
    setRevokeId(null);
    const res = await api('DELETE', `/api/v1/api-tokens/${id}`);
    if (!res.ok) {
      toast.error(t('toast.could_not_revoke_token'));
      return;
    }
    toast.success(t('toast.token_revoked'));
    await reload();
  }

  async function copyText(label: string, value: string) {
    try {
      await navigator.clipboard.writeText(value);
      toast.success(`${label} copied`);
    } catch {
      toast.error(t('toast.copy_failed_select_the_value_manually'));
    }
  }

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={loading}
      actions={
        <>
          <Button
            type="button"
            variant="primary"
            onClick={() => {
              setCreating(true);
              setAccess(emptyAccess(resources));
            }}
          >
            {t('page.title_2')}
          </Button>
        </>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}

      <Tabs
        tabs={['tokens', 'start', 'reference'].map((x) => ({ id: x, label: t(`tab.${x}`) }))}
        current={tab || 'tokens'}
        onChange={setTab}
        fullWidth
      />
      {tab === 'start' ? <SystemApiStart /> : null}
      {tab === 'reference' ? <SystemApiReference /> : null}

      {tab !== 'tokens' && tab !== '' ? null : (
        <DataTable
          label={t('page.title')}
          rows={tokens}
          rowKey={(row) => row.id}
          empty={<p>{t('text.no_active_tokens_for_this_tenant_yet_use_gen')}</p>}
          columns={[
            {
              key: 'name',
              label: t('label.name'),
              render: (row) => (
                <>
                  <CellTitle>{row.name}</CellTitle>
                  {row.notes ? <CellSub>{row.notes}</CellSub> : null}
                </>
              ),
            },
            { key: 'access', label: t('text.access'), render: (row) => row.access_summary },
            { key: 'prefix', label: t('text.prefix'), help: t('help.prefix'), render: (row) => row.token_prefix },
            { key: 'used', label: t('text.last_used'), render: (row) => when(row.last_used_at) },
            {
              key: 'status',
              label: t('text.status'),
              render: (row) => <Badge tone={row.enabled ? 'ok' : 'muted'}>{row.enabled ? t('status.on') : t('status.off')}</Badge>,
            },
            {
              key: 'actions',
              label: t('confirmlabel.revoke'),
              hideLabel: true,
              align: 'end',
              render: (row) => (
                <Button variant="danger" onClick={() => setRevokeId(row.id)}>
                  {t('confirmlabel.revoke')}
                </Button>
              ),
            },
          ]}
        />
      )}

      {creating ? (
        <Modal title={t('page.title_2')} size="lg" onClose={() => setCreating(false)}>
          <form className="apitokens-form" onSubmit={onCreate}>
            <Fields>
              <Field name="name" label={t('label.name')} help={t('help.name')}>
                <input
                  value={name}
                  onChange={(e) => setName(e.target.value)}
                  required
                  maxLength={128}
                  placeholder={t('placeholder.billing_sync')}
                />
              </Field>
              <Field name="notes" label={t('label.notes_optional')} help={t('help.notes')}>
                <input
                  value={notes}
                  onChange={(e) => setNotes(e.target.value)}
                  maxLength={255}
                  placeholder={t('placeholder.used_by_the_nightly_billing_job')}
                />
              </Field>
            </Fields>

            <div className="apitokens-presets">
              <span>{t('text.presets')}</span>
              <Button type="button" onClick={() => applyPreset('reporter')}>
                {t('text.read_only_reporter')}
              </Button>
              <Button type="button" onClick={() => applyPreset('provisioning')}>
                {t('text.provisioning')}
              </Button>
              <Button type="button" onClick={() => applyPreset('routes')}>
                {t('text.routes_sync')}
              </Button>
              <Button type="button" onClick={() => applyPreset('voice')}>
                {t('text.voice_apps')}
              </Button>
            </div>

            <div className="apitokens-full">
              <Field name="full" label={t('label.full_tenant_access_type_full_access')} help={t('help.full')}>
                <input
                  value={fullConfirm}
                  onChange={(e) => setFullConfirm(e.target.value)}
                  placeholder={t('placeholder.full_access')}
                  autoComplete="off"
                />
              </Field>
              <Button type="button" variant="danger" onClick={applyFullTenant}>{t('action.fill_matrix')}</Button>
            </div>

            <p className="apitokens-help">
              {t('text.grant_only_what_this_integration_needs_write')}
            </p>

            <div className="apitokens-matrix">
              {resources.map((r) => (
                <div key={r.id} className="apitokens-matrix-row">
                  <div className="apitokens-matrix-label">{r.label}</div>
                  <div className="apitokens-matrix-levels" role="radiogroup" aria-label={r.label}>
                    {(['none', 'read', 'write', 'admin'] as AccessLevel[])
                      .filter((level) => level === 'none' || r.levels.includes(level))
                      .map((level) => (
                        <label key={level} className={access[r.id] === level ? 'is-active' : undefined}>
                          <input
                            type="radio"
                            name={`access-${r.id}`}
                            checked={access[r.id] === level}
                            onChange={() => setAccess((prev) => ({ ...prev, [r.id]: level }))}
                          />
                          {LEVEL_LABEL[level]}
                        </label>
                      ))}
                  </div>
                </div>
              ))}
            </div>

            <div className="ax-form-foot">
              <Button onClick={() => setCreating(false)}>{t('text.cancel')}</Button>
              <Button type="submit" variant="primary" disabled={saving || !name.trim()}>
                {saving ? t('text.creating') : t('text.generate_token')}
              </Button>
            </div>
          </form>
        </Modal>
      ) : null}

      {secrets ? (
        <Modal title={t('page.title_3')} onClose={() => setSecrets(null)}>
          <div className="apitokens-secrets">
            <Alert tone="warning">
              {t('text.the_refresh_token_is_shown_once_store_it_in')}
            </Alert>
            <Field name="refresh" label={t('label.refresh_token')}>
              <div className="apitokens-secret-row">
                <textarea readOnly rows={3} value={secrets.refresh_token} />
                <Button type="button" onClick={() => void copyText('Refresh token', secrets.refresh_token)}>
                  {t('text.copy')}
                </Button>
              </div>
            </Field>
            <Field name="access" label={t('label.access_token_jwt')}>
              <div className="apitokens-secret-row">
                <textarea readOnly rows={4} value={secrets.access_token} />
                <Button type="button" onClick={() => void copyText('Access token', secrets.access_token)}>
                  {t('text.copy')}
                </Button>
              </div>
            </Field>
            <p className="apitokens-help">
              {t('secret.expiry', { seconds: String(secrets.expires_in) })}
            </p>
            <Button type="button" variant="primary" onClick={() => setSecrets(null)}>
              {t('text.done')}
            </Button>
          </div>
        </Modal>
      ) : null}

      {revokeId ? (
        <Confirm
          title={t('page.title_4')}
          body={t('body.integrations_using_this_refresh_token_will_stop_')}
          confirmLabel={t('confirmlabel.revoke')}
          danger
          onCancel={() => setRevokeId(null)}
          onConfirm={() => void onRevoke()}
        />
      ) : null}
    </Page>
  );
}

function when(raw?: string | null): string {
  const d = raw ? new Date(raw.includes('T') ? raw : raw.replace(' ', 'T') + 'Z') : null;
  return d && !Number.isNaN(d.getTime()) ? d.toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—';
}
