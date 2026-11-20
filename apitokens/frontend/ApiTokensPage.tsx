import { useEffect, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, Confirm, Field, Fields, Modal, Page, Tabs, usePageLoading, useToast } from '@captaincore/ui';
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
        setError(typeof listRes.data.error === 'string' ? listRes.data.error : 'Unable to load API tokens');
        setTokens([]);
        return;
      }
      if (!catalogRes.ok) {
        setError('Unable to load access catalog');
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
            Generate new token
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

      {tab !== 'tokens' && tab !== '' ? null : tokens.length === 0 ? (
        <p className="apitokens-empty">No active tokens for this tenant yet. Use Generate new token to create one.</p>
      ) : (
        <div className="apitokens-table-wrap">
          <table className="apitokens-table">
            <thead>
              <tr>
                <th>Name</th>
                <th>Access</th>
                <th>Prefix</th>
                <th>Last used</th>
                <th>Status</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {tokens.map((t) => (
                <tr key={t.id}>
                  <td>
                    <strong>{t.name}</strong>
                    {t.notes ? <div className="apitokens-notes">{t.notes}</div> : null}
                  </td>
                  <td className="apitokens-summary">{t.access_summary}</td>
                  <td>
                    <code>{t.token_prefix}</code>
                  </td>
                  <td>{t.last_used_at ?? '—'}</td>
                  <td>
                    <Badge tone={t.enabled ? 'ok' : 'muted'}>{t.enabled ? 'Enabled' : 'Disabled'}</Badge>
                  </td>
                  <td>
                    <Button type="button" variant="danger" onClick={() => setRevokeId(t.id)}>
                      Revoke
                    </Button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {creating ? (
        <Modal title={t('page.title_2')} size="lg" onClose={() => setCreating(false)}>
          <form className="apitokens-form" onSubmit={onCreate}>
            <Fields>
              <Field name="name" label={t('label.name')}>
                <input
                  value={name}
                  onChange={(e) => setName(e.target.value)}
                  required
                  maxLength={128}
                  placeholder={t('placeholder.billing_sync')}
                />
              </Field>
              <Field name="notes" label={t('label.notes_optional')}>
                <input
                  value={notes}
                  onChange={(e) => setNotes(e.target.value)}
                  maxLength={255}
                  placeholder={t('placeholder.used_by_the_nightly_billing_job')}
                />
              </Field>
            </Fields>

            <div className="apitokens-presets">
              <span>Presets</span>
              <Button type="button" variant="ghost" onClick={() => applyPreset('reporter')}>
                Read-only reporter
              </Button>
              <Button type="button" variant="ghost" onClick={() => applyPreset('provisioning')}>
                Provisioning
              </Button>
              <Button type="button" variant="ghost" onClick={() => applyPreset('routes')}>
                Routes sync
              </Button>
              <Button type="button" variant="ghost" onClick={() => applyPreset('voice')}>
                Voice apps
              </Button>
            </div>

            <div className="apitokens-full">
              <Field name="full" label={t('label.full_tenant_access_type_full_access')}>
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
              Grant only what this integration needs. Write includes read. Admin is for privileged actions such as
              applying dialplan or rotating SIP secrets.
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

            <div className="apitokens-form-actions">
              <Button type="submit" variant="primary" disabled={saving || !name.trim()}>
                {saving ? 'Creating…' : 'Generate token'}
              </Button>
              <Button type="button" variant="ghost" onClick={() => setCreating(false)}>
                Cancel
              </Button>
            </div>
          </form>
        </Modal>
      ) : null}

      {secrets ? (
        <Modal title={t('page.title_3')} onClose={() => setSecrets(null)}>
          <div className="apitokens-secrets">
            <Alert tone="warning">
              The refresh token is shown once. Store it in your secrets manager — it cannot be retrieved again.
            </Alert>
            <Field name="refresh" label={t('label.refresh_token')}>
              <div className="apitokens-secret-row">
                <textarea readOnly rows={3} value={secrets.refresh_token} />
                <Button type="button" onClick={() => void copyText('Refresh token', secrets.refresh_token)}>
                  Copy
                </Button>
              </div>
            </Field>
            <Field name="access" label={t('label.access_token_jwt')}>
              <div className="apitokens-secret-row">
                <textarea readOnly rows={4} value={secrets.access_token} />
                <Button type="button" onClick={() => void copyText('Access token', secrets.access_token)}>
                  Copy
                </Button>
              </div>
            </Field>
            <p className="apitokens-help">
              Access JWT expires in {secrets.expires_in}s. Call <code>POST /api/v1/auth/token/refresh</code> with the
              refresh token to rotate.
            </p>
            <Button type="button" variant="primary" onClick={() => setSecrets(null)}>
              Done
            </Button>
          </div>
        </Modal>
      ) : null}

      {revokeId ? (
        <Confirm
          title={t('page.title_4')}
          body="Integrations using this refresh token will stop working immediately."
          confirmLabel="Revoke"
          danger
          onCancel={() => setRevokeId(null)}
          onConfirm={() => void onRevoke()}
        />
      ) : null}
    </Page>
  );
}
