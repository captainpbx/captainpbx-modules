import { useEffect, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, CellSub, CellTitle, EmptyState, Field, Fields, Modal, Page, Spinner, Table, useToast } from '@captaincore/ui';
import './certs.css';

export const routePath = '/certs';

type Cert = {
  id: string;
  name: string;
  primary_name: string;
  sans: string[];
  source: string;
  status: string;
  not_before?: string | null;
  not_after?: string | null;
  days_left?: number | null;
  is_default_https: boolean;
  fingerprint_sha256?: string | null;
  last_error?: string | null;
  auto_renew?: boolean;
  acme_provider?: string | null;
  challenge?: string | null;
};

type AcmeProvider = {
  id: string;
  label: string;
  directory: string;
  description: string;
};

type Active = {
  id?: string | null;
  source?: string | null;
  name?: string | null;
  primary_name?: string | null;
  not_after?: string | null;
  days_left?: number | null;
  warn?: boolean;
};

type Inventory = {
  certificates?: Cert[];
  active?: Active;
  agent?: { available?: boolean };
  hostname_hint?: string | null;
  acme?: {
    challenge?: string;
    providers?: AcmeProvider[];
    dns01_available?: boolean;
  };
};

function sourceLabel(source: string, provider?: string | null): string {
  if (source === 'self_signed') return 'Self-signed';
  if (source === 'uploaded') return 'Uploaded';
  if (source === 'acme') {
    if (provider === 'letsencrypt') return 'ACME · Let’s Encrypt';
    if (provider === 'letsencrypt-staging') return 'ACME · LE staging';
    if (provider === 'custom') return 'ACME · custom CA';
    return 'ACME';
  }
  return source;
}

function providerLabel(providers: AcmeProvider[] | undefined, id: string | null | undefined): string {
  if (!id) return '—';
  const found = providers?.find((p) => p.id === id);
  return found?.label ?? id;
}

function sourceTone(source: string): 'muted' | 'ok' | 'warn' {
  if (source === 'uploaded' || source === 'acme') return 'ok';
  if (source === 'self_signed') return 'warn';
  return 'muted';
}

function formatExpiry(iso: string | null | undefined): string {
  if (!iso) return '—';
  try {
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return iso;
    return new Intl.DateTimeFormat(undefined, {
      year: 'numeric',
      month: 'short',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      timeZoneName: 'short',
    }).format(d);
  } catch {
    return iso;
  }
}

function expiryTone(days: number | null | undefined): 'ok' | 'warn' | 'bad' | 'muted' {
  if (typeof days !== 'number') return 'muted';
  if (days < 0) return 'bad';
  if (days < 30) return 'warn';
  return 'ok';
}

function expiryLabel(days: number | null | undefined): string {
  if (typeof days !== 'number') return 'Unknown';
  if (days < 0) return `Expired ${Math.abs(days)}d ago`;
  if (days === 0) return 'Expires today';
  if (days === 1) return '1 day left';
  return `${days} days left`;
}

function errMessage(data: Record<string, unknown>, fallback: string): string {
  if (typeof data.message === 'string' && data.message !== '') return data.message;
  if (typeof data.error === 'string' && data.error !== '') return data.error;
  const fields = data.fields;
  if (fields && typeof fields === 'object') {
    for (const v of Object.values(fields as Record<string, unknown>)) {
      if (Array.isArray(v) && typeof v[0] === 'string') return v[0];
      if (typeof v === 'string') return v;
    }
  }
  return fallback;
}

export function CertsPage() {
  const t = useT('certs');
  const toast = useToast();
  const [data, setData] = useState<Inventory | null>(null);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [helpOpen, setHelpOpen] = useState(false);
  const [regenOpen, setRegenOpen] = useState(false);
  const [uploadOpen, setUploadOpen] = useState(false);
  const [acmeOpen, setAcmeOpen] = useState(false);
  const [viewCert, setViewCert] = useState<Cert | null>(null);
  const [cn, setCn] = useState('');
  const [sansText, setSansText] = useState('');
  const [uploadName, setUploadName] = useState('Uploaded certificate');
  const [certPem, setCertPem] = useState('');
  const [keyPem, setKeyPem] = useState('');
  const [chainPem, setChainPem] = useState('');
  const [makeActive, setMakeActive] = useState(true);
  const [cnSeeded, setCnSeeded] = useState(false);
  const [acmeDomains, setAcmeDomains] = useState('');
  const [acmeEmail, setAcmeEmail] = useState('');
  const [acmeProvider, setAcmeProvider] = useState('letsencrypt');
  const [acmeDirectory, setAcmeDirectory] = useState('');
  const [acmeName, setAcmeName] = useState('');
  const [acmeSetDefault, setAcmeSetDefault] = useState(true);
  const [acmeAutoRenew, setAcmeAutoRenew] = useState(true);

  async function load() {
    setLoading(true);
    try {
      const res = await api('GET', '/api/v1/certs');
      if (!res.ok) {
        throw new Error(errMessage(res.data, 'Failed to load certificates'));
      }
      const inv = res.data as Inventory;
      setData(inv);
      if (!cnSeeded) {
        const hint = inv.hostname_hint || 'localhost';
        setCn(hint);
        setSansText([hint, 'localhost', '127.0.0.1'].filter((v, i, a) => a.indexOf(v) === i).join(', '));
        setAcmeDomains(hint.includes('.') && hint !== 'localhost' ? hint : '');
        setCnSeeded(true);
      }
    } catch (e) {
      toast.error(e instanceof Error ? e.message : 'Failed to load certificates');
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    void load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  async function regenerate(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    try {
      const sans = sansText
        .split(',')
        .map((s) => s.trim())
        .filter(Boolean);
      const res = await api('POST', '/api/v1/certs/self-signed/regenerate', {
        common_name: cn.trim(),
        sans,
      });
      if (!res.ok) {
        throw new Error(errMessage(res.data, 'Regenerate failed'));
      }
      toast.success(t('toast.self_signed_certificate_regenerated_and_deployed'));
      setRegenOpen(false);
      await load();
    } catch (err) {
      toast.error(err instanceof Error ? err.message : 'Regenerate failed');
    } finally {
      setBusy(false);
    }
  }

  async function upload(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    try {
      const res = await api('POST', '/api/v1/certs/import', {
        name: uploadName.trim() || 'Uploaded certificate',
        certificate: certPem,
        private_key: keyPem,
        chain: chainPem || undefined,
        set_default: makeActive,
      });
      if (!res.ok) {
        throw new Error(errMessage(res.data, 'Import failed'));
      }
      toast.success(makeActive ? 'Certificate imported and set as default HTTPS' : 'Certificate imported');
      setUploadOpen(false);
      setCertPem('');
      setKeyPem('');
      setChainPem('');
      await load();
    } catch (err) {
      toast.error(err instanceof Error ? err.message : 'Import failed');
    } finally {
      setBusy(false);
    }
  }

  async function deploy(id: string) {
    setBusy(true);
    try {
      const res = await api('POST', `/api/v1/certs/${id}/deploy`, {});
      if (!res.ok) {
        throw new Error(errMessage(res.data, 'Deploy failed'));
      }
      toast.success(t('toast.certificate_deployed_as_default_https'));
      setViewCert(null);
      await load();
    } catch (err) {
      toast.error(err instanceof Error ? err.message : 'Deploy failed');
    } finally {
      setBusy(false);
    }
  }

  async function rollback() {
    setBusy(true);
    try {
      const res = await api('POST', '/api/v1/certs/rollback-self-signed', {});
      if (!res.ok) {
        throw new Error(errMessage(res.data, 'Rollback failed'));
      }
      toast.success(t('toast.rolled_back_to_self_signed_https'));
      await load();
    } catch (err) {
      toast.error(err instanceof Error ? err.message : 'Rollback failed');
    } finally {
      setBusy(false);
    }
  }

  async function issueAcme(e: FormEvent) {
    e.preventDefault();
    setBusy(true);
    try {
      const domains = acmeDomains
        .split(',')
        .map((s) => s.trim())
        .filter(Boolean);
      const body: Record<string, unknown> = {
        name: acmeName.trim() || undefined,
        domains,
        email: acmeEmail.trim(),
        provider: acmeProvider,
        set_default: acmeSetDefault,
        auto_renew: acmeAutoRenew,
      };
      if (acmeProvider === 'custom') {
        body.directory = acmeDirectory.trim();
      }
      const res = await api('POST', '/api/v1/certs/acme/issue', body);
      if (!res.ok) {
        throw new Error(errMessage(res.data, 'ACME issue failed'));
      }
      toast.success(acmeSetDefault ? 'ACME certificate issued and set as default HTTPS' : 'ACME certificate issued');
      setAcmeOpen(false);
      await load();
    } catch (err) {
      toast.error(err instanceof Error ? err.message : 'ACME issue failed');
    } finally {
      setBusy(false);
    }
  }

  function readFile(file: File | null, setter: (v: string) => void) {
    if (!file) return;
    const reader = new FileReader();
    reader.onload = () => setter(String(reader.result ?? ''));
    reader.readAsText(file);
  }

  const active = data?.active;
  const canApply = data?.agent?.available !== false;
  const certificates = data?.certificates ?? [];
  const activeCert = certificates.find((c) => c.is_default_https) ?? null;
  const hasUploadedDefault = active?.source === 'uploaded' || active?.source === 'acme';
  const acmeProviders = data?.acme?.providers ?? [];
  const selectedProvider = acmeProviders.find((p) => p.id === acmeProvider) ?? null;

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={loading && !data}
      actions={
        <>
          <Button variant="secondary" onClick={() => setHelpOpen(true)}>
            Help
          </Button>
          <Button variant="secondary" onClick={() => void load()} disabled={loading || busy}>
            Refresh
          </Button>
          <Button variant="secondary" onClick={() => setRegenOpen(true)} disabled={busy || !canApply}>
            Regenerate self-signed
          </Button>
          <Button variant="secondary" onClick={() => setUploadOpen(true)} disabled={busy || !canApply}>
            Upload certificate
          </Button>
          <Button variant="primary" onClick={() => setAcmeOpen(true)} disabled={busy || !canApply}>
            Issue ACME certificate
          </Button>
        </>
      }
    >
      <div className="certs-page">
        {!canApply ? (
          <Alert tone="warning">
            Certificate changes cannot be applied on this appliance right now. Check Alerts for how to restore
            deploy, regenerate, upload, and ACME issue.
          </Alert>
        ) : null}

        <section className="certs-status" aria-label={t('aria-label.active_https_certificate')}>
          <div className="certs-status-main">
            <span className="certs-status-kicker">Active HTTPS</span>
            <strong className="certs-status-name">
              {activeCert?.name || active?.name || 'No default certificate'}
            </strong>
            <span className="certs-status-detail">
              {sourceLabel(active?.source || '', activeCert?.acme_provider)}
              {active?.primary_name ? ` · ${active.primary_name}` : ''}
            </span>
          </div>
          <div className="certs-status-side">
            {activeCert || active?.not_after ? (
              <div className="certs-status-expiry">
                <Badge tone={expiryTone(active?.days_left)}>{expiryLabel(active?.days_left)}</Badge>
                <span className="certs-status-expiry-date">{formatExpiry(active?.not_after)}</span>
              </div>
            ) : null}
            {hasUploadedDefault ? (
              <Button type="button" variant="secondary" disabled={busy || !canApply} onClick={() => void rollback()}>
                Rollback to self-signed
              </Button>
            ) : null}
          </div>
        </section>

        <section className="certs-inventory">
          <div className="certs-inventory-head">
            <h3>Inventory</h3>
            <p className="certs-inventory-help">
              All certificates known to this appliance. Use <strong>View</strong> for names, fingerprint, and full expiry.
              <strong> Make default</strong> points nginx at that leaf and reloads HTTPS.
            </p>
          </div>

          {loading && !data ? (
            <Spinner block />
          ) : certificates.length === 0 ? (
            <EmptyState title={t('page.title_3')}>
              Issue an ACME certificate for a public FQDN, upload a PEM from IT, or regenerate a self-signed leaf for lab use.
            </EmptyState>
          ) : (
            <Table
              columns={[
                { key: 'name', header: 'Certificate' },
                { key: 'source', header: 'Type' },
                { key: 'names', header: 'Primary name / SANs' },
                { key: 'expiry', header: 'Expiry' },
                { key: 'def', header: 'HTTPS' },
                { key: 'actions', header: '' },
              ]}
              rows={certificates.map((c) => ({
                key: c.id,
                name: (
                  <>
                    <CellTitle>{c.name}</CellTitle>
                    {c.source === 'acme' && c.auto_renew ? <CellSub>Auto-renew</CellSub> : null}
                    {c.status && c.status !== 'deployed' && c.status !== 'issued' ? (
                      <CellSub>{c.status}</CellSub>
                    ) : null}
                  </>
                ),
                source: <Badge tone={sourceTone(c.source)}>{sourceLabel(c.source, c.acme_provider)}</Badge>,
                names: (
                  <CellSub>
                    <span className="certs-primary">{c.primary_name}</span>
                    {c.sans?.length ? (
                      <span className="certs-sans-count">
                        {' '}
                        · {c.sans.length} SAN{c.sans.length === 1 ? '' : 's'}
                      </span>
                    ) : null}
                  </CellSub>
                ),
                expiry: (
                  <div className="certs-expiry-cell">
                    <Badge tone={expiryTone(c.days_left)}>{expiryLabel(c.days_left)}</Badge>
                    <span className="certs-expiry-date">{formatExpiry(c.not_after)}</span>
                  </div>
                ),
                def: c.is_default_https ? <Badge tone="ok">Default</Badge> : <span className="certs-muted">—</span>,
                actions: (
                  <div className="certs-row-actions">
                    <Button type="button" variant="secondary" onClick={() => setViewCert(c)}>
                      View
                    </Button>
                    {!c.is_default_https ? (
                      <Button
                        type="button"
                        variant="primary"
                        disabled={busy || !canApply}
                        onClick={() => void deploy(c.id)}
                      >
                        Make default
                      </Button>
                    ) : null}
                  </div>
                ),
              }))}
            />
          )}
        </section>
      </div>

      {helpOpen ? (
        <Modal
          title={t('page.title_4')}
          hint="How TLS works on this appliance — and what ACME vs Let’s Encrypt mean."
          onClose={() => setHelpOpen(false)}
          size="lg"
          footer={
            <Button variant="primary" onClick={() => setHelpOpen(false)}>
              Close
            </Button>
          }
        >
          <div className="certs-help">
            <section>
              <h4>What this manages</h4>
              <p>
                Platform TLS for the appliance web UI and API on port 443 (nginx). Private keys stay on this appliance.
                Tenant admins do not manage certificates.
              </p>
            </section>
            <section>
              <h4>ACME vs Let’s Encrypt</h4>
              <p>
                <strong>ACME</strong> is the open protocol used to prove you control a domain and receive a certificate
                automatically. <strong>Let’s Encrypt</strong> is one free public certificate authority that speaks ACME —
                it is the default provider here, not the only option. You can also use Let’s Encrypt’s staging endpoint
                (untrusted test certs) or paste any other ACME v2 directory URL for a corporate or alternate CA.
              </p>
            </section>
            <section>
              <h4>Issue ACME (HTTP-01)</h4>
              <p>
                This build uses <strong>HTTP-01</strong> only: the CA must reach this appliance on port{' '}
                <strong>80</strong> at <code>/.well-known/acme-challenge/</code> for each domain you list. DNS for those
                names must point at this host (or be DNAT’d to it). Wildcards and DNS-01 are not available yet — for
                private CAs without HTTP-01, use Upload instead.
              </p>
            </section>
            <section>
              <h4>Self-signed</h4>
              <p>
                Best for labs and first boot. Regenerate after you set the appliance hostname so browsers and softphones
                match the name you type. Self-signed will show a browser warning — that is expected until you issue ACME
                or upload a trusted leaf.
              </p>
            </section>
            <section>
              <h4>Upload (corporate / IT PEMs)</h4>
              <p>
                Paste or choose certificate + private key PEMs from IT or your CA. Optional chain/intermediates. Check
                “Make active” to deploy as default HTTPS immediately. Prefer this when ACME HTTP-01 is not possible.
              </p>
            </section>
            <section>
              <h4>Renewal &amp; expiry</h4>
              <p>
                ACME rows with auto-renew are renewed by a platform job when fewer than 30 days remain. Each inventory
                row shows days remaining and calendar expiry. Open <strong>View</strong> for fingerprint, SANs, and
                provider.
              </p>
            </section>
          </div>
        </Modal>
      ) : null}

      {viewCert ? (
        <Modal
          title={viewCert.name}
          hint={`${sourceLabel(viewCert.source, viewCert.acme_provider)} · ${viewCert.status}`}
          onClose={() => setViewCert(null)}
          size="lg"
          footer={
            <>
              <Button variant="secondary" onClick={() => setViewCert(null)}>
                Close
              </Button>
              {!viewCert.is_default_https ? (
                <Button variant="primary" disabled={busy || !canApply} onClick={() => void deploy(viewCert.id)}>
                  Make default HTTPS
                </Button>
              ) : null}
            </>
          }
        >
          <div className="certs-detail">
            <dl>
              <div>
                <dt>Primary name</dt>
                <dd>{viewCert.primary_name || '—'}</dd>
              </div>
              <div>
                <dt>Subject alternative names</dt>
                <dd>
                  {viewCert.sans?.length ? (
                    <ul className="certs-san-list">
                      {viewCert.sans.map((s) => (
                        <li key={s}>{s}</li>
                      ))}
                    </ul>
                  ) : (
                    '—'
                  )}
                </dd>
              </div>
              {viewCert.source === 'acme' ? (
                <>
                  <div>
                    <dt>ACME provider</dt>
                    <dd>{providerLabel(acmeProviders, viewCert.acme_provider)}</dd>
                  </div>
                  <div>
                    <dt>Challenge</dt>
                    <dd>{viewCert.challenge || 'http-01'}</dd>
                  </div>
                  <div>
                    <dt>Auto-renew</dt>
                    <dd>{viewCert.auto_renew ? 'Yes — renewed when ≤30 days remain' : 'No'}</dd>
                  </div>
                </>
              ) : null}
              <div>
                <dt>Valid from</dt>
                <dd>{formatExpiry(viewCert.not_before)}</dd>
              </div>
              <div>
                <dt>Expires</dt>
                <dd>
                  <Badge tone={expiryTone(viewCert.days_left)}>{expiryLabel(viewCert.days_left)}</Badge>
                  <span className="certs-detail-expiry">{formatExpiry(viewCert.not_after)}</span>
                </dd>
              </div>
              <div>
                <dt>Fingerprint (SHA-256)</dt>
                <dd className="certs-mono">{viewCert.fingerprint_sha256 || '—'}</dd>
              </div>
              <div>
                <dt>HTTPS default</dt>
                <dd>{viewCert.is_default_https ? 'Yes — nginx is using this leaf' : 'No'}</dd>
              </div>
              {viewCert.last_error ? (
                <div>
                  <dt>Last error</dt>
                  <dd>{viewCert.last_error}</dd>
                </div>
              ) : null}
            </dl>
          </div>
        </Modal>
      ) : null}

      {regenOpen ? (
        <Modal
          title={t('page.title_5')}
          hint="Creates a new leaf, deploys it as default HTTPS, and reloads nginx."
          onClose={() => setRegenOpen(false)}
          footer={
            <>
              <Button variant="secondary" onClick={() => setRegenOpen(false)} disabled={busy}>
                Cancel
              </Button>
              <Button variant="primary" type="submit" form="certs-regen-form" disabled={busy}>
                {busy ? 'Working…' : 'Regenerate & deploy'}
              </Button>
            </>
          }
        >
          <form id="certs-regen-form" className="certs-form" onSubmit={(e) => void regenerate(e)}>
            <Fields>
              <Field
                name="cn"
                label={t('label.common_name')}
                help={t('help.usually_your_appliance_hostname_the_name_people_')}
              >
                <input value={cn} onChange={(e) => setCn(e.target.value)} required placeholder={t('placeholder.pbx_company_local')} />
              </Field>
              <Field
                name="sans"
                label={t('label.subject_alternative_names')}
                help={t('help.comma_separated_dns_names_and_ips_that_must_also')}
              >
                <input value={sansText} onChange={(e) => setSansText(e.target.value)} placeholder="host, localhost, 127.0.0.1" />
              </Field>
            </Fields>
          </form>
        </Modal>
      ) : null}

      {uploadOpen ? (
        <Modal
          title={t('page.title_6')}
          hint="Paste or choose PEM files from IT. The private key never leaves this appliance after upload."
          onClose={() => setUploadOpen(false)}
          size="lg"
          footer={
            <>
              <Button variant="secondary" onClick={() => setUploadOpen(false)} disabled={busy}>
                Cancel
              </Button>
              <Button variant="primary" type="submit" form="certs-upload-form" disabled={busy}>
                {busy ? 'Working…' : makeActive ? 'Import & make active' : 'Import'}
              </Button>
            </>
          }
        >
          <form id="certs-upload-form" className="certs-form" onSubmit={(e) => void upload(e)}>
            <Fields>
              <Field name="name" label={t('label.label')} help={t('help.admin_facing_name_in_the_inventory_list')}>
                <input value={uploadName} onChange={(e) => setUploadName(e.target.value)} />
              </Field>
              <Field
                name="certificate"
                label={t('label.certificate_pem')}
                help={t('help.leaf_certificate_paste_text_starting_with_begin_')}
              >
                <textarea
                  rows={6}
                  value={certPem}
                  onChange={(e) => setCertPem(e.target.value)}
                  required
                  placeholder="-----BEGIN CERTIFICATE-----"
                />
                <input type="file" accept=".pem,.crt,.cer,.txt" onChange={(e) => readFile(e.target.files?.[0] ?? null, setCertPem)} />
              </Field>
              <Field
                name="private_key"
                label={t('label.private_key_pem')}
                help={t('help.must_match_the_certificate_paste_or_upload_it_is')}
              >
                <textarea
                  rows={6}
                  value={keyPem}
                  onChange={(e) => setKeyPem(e.target.value)}
                  required
                  placeholder="-----BEGIN PRIVATE KEY-----"
                />
                <input type="file" accept=".pem,.key,.txt" onChange={(e) => readFile(e.target.files?.[0] ?? null, setKeyPem)} />
              </Field>
              <Field
                name="chain"
                label={t('label.chain_optional')}
                help={t('help.intermediate_ca_certificates_if_your_issuer_prov')}
              >
                <textarea
                  rows={4}
                  value={chainPem}
                  onChange={(e) => setChainPem(e.target.value)}
                  placeholder="-----BEGIN CERTIFICATE-----"
                />
                <input type="file" accept=".pem,.crt,.cer,.txt" onChange={(e) => readFile(e.target.files?.[0] ?? null, setChainPem)} />
              </Field>
              <label className="certs-check">
                <input type="checkbox" checked={makeActive} onChange={(e) => setMakeActive(e.target.checked)} />
                Make active default HTTPS (reload nginx)
              </label>
            </Fields>
          </form>
        </Modal>
      ) : null}

      {acmeOpen ? (
        <Modal
          title={t('page.title_7')}
          hint="ACME is the protocol; Let’s Encrypt is the default CA. HTTP-01 needs port 80 reachable for each domain."
          onClose={() => setAcmeOpen(false)}
          size="lg"
          footer={
            <>
              <Button variant="secondary" onClick={() => setAcmeOpen(false)} disabled={busy}>
                Cancel
              </Button>
              <Button variant="primary" type="submit" form="certs-acme-form" disabled={busy}>
                {busy ? 'Issuing…' : acmeSetDefault ? 'Issue & make default' : 'Issue certificate'}
              </Button>
            </>
          }
        >
          <form id="certs-acme-form" className="certs-form" onSubmit={(e) => void issueAcme(e)}>
            <Alert tone="info">
              DNS for every name below must resolve to this appliance, and inbound HTTP on port 80 must reach nginx’s
              ACME challenge path. Prefer Let’s Encrypt staging first if you are validating connectivity.
            </Alert>
            <Fields>
              <Field
                name="domains"
                label={t('label.domain_names')}
                help={t('help.comma_separated_fqdns_to_put_on_the_certificate_')}
              >
                <input
                  value={acmeDomains}
                  onChange={(e) => setAcmeDomains(e.target.value)}
                  required
                  placeholder="pbx.example.com, admin.example.com"
                />
              </Field>
              <Field
                name="email"
                label={t('label.account_contact_email')}
                help={t('help.registered_with_the_acme_ca_for_expiry_notices_a')}
              >
                <input
                  type="email"
                  value={acmeEmail}
                  onChange={(e) => setAcmeEmail(e.target.value)}
                  required
                  placeholder="ops@example.com"
                />
              </Field>
              <Field
                name="provider"
                label={t('label.acme_provider')}
                help={t('help.let_s_encrypt_is_the_default_free_public_ca_stag')}
              >
                <select value={acmeProvider} onChange={(e) => setAcmeProvider(e.target.value)}>
                  {(acmeProviders.length
                    ? acmeProviders
                    : [
                        { id: 'letsencrypt', label: 'Let’s Encrypt', directory: '', description: '' },
                        { id: 'letsencrypt-staging', label: 'Let’s Encrypt (staging)', directory: '', description: '' },
                        { id: 'custom', label: 'Custom ACME directory', directory: '', description: '' },
                      ]
                  ).map((p) => (
                    <option key={p.id} value={p.id}>
                      {p.label}
                    </option>
                  ))}
                </select>
              </Field>
              {selectedProvider?.description ? <p className="certs-provider-hint">{selectedProvider.description}</p> : null}
              {acmeProvider === 'custom' ? (
                <Field
                  name="directory"
                  label={t('label.acme_directory_url')}
                  help={t('help.full_https_url_of_the_ca_s_acme_v2_directory_sam')}
                >
                  <input
                    value={acmeDirectory}
                    onChange={(e) => setAcmeDirectory(e.target.value)}
                    required
                    placeholder="https://acme.example.com/directory"
                  />
                </Field>
              ) : null}
              <Field name="acme_name" label={t('label.label_optional')} help={t('help.admin_facing_name_in_inventory_defaults_to_acme_')}>
                <input value={acmeName} onChange={(e) => setAcmeName(e.target.value)} placeholder={t('placeholder.production_https')} />
              </Field>
              <label className="certs-check">
                <input type="checkbox" checked={acmeSetDefault} onChange={(e) => setAcmeSetDefault(e.target.checked)} />
                Make active default HTTPS after issue (reload nginx)
              </label>
              <label className="certs-check">
                <input type="checkbox" checked={acmeAutoRenew} onChange={(e) => setAcmeAutoRenew(e.target.checked)} />
                Auto-renew when ≤30 days remain
              </label>
            </Fields>
          </form>
        </Modal>
      ) : null}
    </Page>
  );
}
