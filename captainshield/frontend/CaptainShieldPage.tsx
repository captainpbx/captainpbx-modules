import { useCallback, useDeferredValue, useEffect, useMemo, useState, type FormEvent, type ReactNode } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, Confirm, Field, Fields, Page, Pagination, Panel, PanelGrid, Spinner, Stepper, Tabs, Toolbar, usePageLoading, useToast, useViewOnly } from '@captaincore/ui';
import './captainshield.css';

export const routePath = '/captain-shield';

type BanEntry = {
  ip?: string;
  reason?: string;
  until?: string;
  hours?: number;
  source?: string;
  by?: string;
  blocked_label?: string;
};

type ListEntry = {
  entry: string;
  kind: string;
  resolved: string[];
  blocked_source?: string;
  blocked_by?: string | null;
  blocked_at?: string | null;
  blocked_label?: string;
};

type ExposureRow = {
  service: string;
  ports: string[];
  exposure: string;
  detail: string;
};

type ExtraListenPort = {
  id?: string;
  label: string;
  proto: string;
  port: number;
  group: string;
  bind: string;
};

type ListenPortsDraft = {
  ssh: number;
  http: number;
  https: number;
  sip_udp: number;
  sip_tcp: number;
  sip_tls: number;
  extra: ExtraListenPort[];
};

type FirewallStatus = {
  engine?: string;
  mode?: string;
  sip_mode?: string;
  client_ip?: string | null;
  client_ip_allowed?: boolean;
  admin_allow?: string[];
  sip_allow?: string[];
  block_permanent?: string[];
  bans_active?: BanEntry[];
  list_counts?: {
    whitelist_admin?: number;
    whitelist_sip?: number;
    blocklist?: number;
    bans_active?: number;
  };
  geo?: { mode?: string; admin_countries?: string[]; sip_countries?: string[] };
  ids?: {
    ban_scope?: string;
    web_login?: { threshold?: number; window_minutes?: number; ban_hours?: number };
    sip_auth?: { threshold?: number; window_minutes?: number; ban_hours?: number };
    sip_scan?: { threshold?: number; window_minutes?: number; ban_hours?: number };
    ssh?: { threshold?: number; window_minutes?: number; ban_hours?: number };
  };
  rates?: { ssh_per_minute?: number; sip_per_second?: number };
  threat?: {
    enabled?: boolean;
    last_sync?: string | null;
    count?: number;
    provider?: string;
    key_configured?: boolean;
    last_error?: string | null;
  };
  countries?: string[];
  nftables_active?: boolean;
  apply_available?: boolean;
  ports?: { blocked?: string[]; admin?: string[]; sip?: string[]; rtp?: string[] };
  lists?: {
    whitelist_admin?: ListEntry[];
    whitelist_sip?: ListEntry[];
    blocklist?: ListEntry[];
  };
  internet_exposure?: {
    rows?: ExposureRow[];
    always_closed?: string[];
  };
  setup_needed?: boolean;
  sip_live?: {
    ok?: boolean | null;
    chain?: string;
    allow_accept?: boolean | null;
    drop_packets?: number;
    detail?: string;
  };
  geo_load?: {
    state?: 'off' | 'loading' | 'ok' | 'failed' | string;
    message?: string;
  };
  listen_ports?: ListenPortsDraft;
};

type ConfirmKind = 'lockdown' | 'reset' | null;

const ENTRY_HELP =
  'IP, subnet (CIDR e.g. 203.0.113.0/24), or hostname (FQDN). Hostnames resolve to every A/AAAA address and all of them are applied.';

const WIZARD_STEPS = [
  { id: 'welcome', title: 'Welcome' },
  { id: 'admin', title: 'Your access' },
  { id: 'sip', title: 'Phones / SIP' },
  { id: 'countries', title: 'Countries' },
  { id: 'finish', title: 'Apply' },
] as const;

const DASH_TABS = [
  { id: 'overview', label: 'Overview' },
  { id: 'ports', label: 'Ports' },
  { id: 'lists', label: 'Lists' },
  { id: 'access', label: 'Access' },
  { id: 'blocklist', label: 'Blocklist' },
  { id: 'apiban', label: 'APIBAN' },
  { id: 'countries', label: 'Countries' },
  { id: 'ids', label: 'IDS' },
] as const;

type IdsJailDraft = { threshold: number; window_minutes: number; ban_hours: number };

const DEFAULT_IDS: Record<string, IdsJailDraft> = {
  web_login: { threshold: 10, window_minutes: 10, ban_hours: 24 },
  sip_auth: { threshold: 10, window_minutes: 10, ban_hours: 24 },
  sip_scan: { threshold: 50, window_minutes: 1, ban_hours: 1 },
  ssh: { threshold: 10, window_minutes: 10, ban_hours: 24 },
};

function idsFromStatus(ids: FirewallStatus['ids']): Record<string, IdsJailDraft> {
  const out: Record<string, IdsJailDraft> = {};
  for (const [jail, defaults] of Object.entries(DEFAULT_IDS)) {
    const row = ids?.[jail as keyof NonNullable<FirewallStatus['ids']>];
    const conf = row && typeof row === 'object' && !Array.isArray(row) ? row : null;
    out[jail] = {
      threshold: typeof conf?.threshold === 'number' ? conf.threshold : defaults.threshold,
      window_minutes: typeof conf?.window_minutes === 'number' ? conf.window_minutes : defaults.window_minutes,
      ban_hours: typeof conf?.ban_hours === 'number' ? conf.ban_hours : defaults.ban_hours,
    };
  }
  return out;
}

function banScopeFromStatus(ids: FirewallStatus['ids']): 'ip' | 'subnet24' {
  return ids?.ban_scope === 'subnet24' ? 'subnet24' : 'ip';
}

export function CaptainShieldPage() {
  const t = useT('captainshield');
  const toast = useToast();
  const viewOnly = useViewOnly();
  const [fw, setFw] = useState<FirewallStatus | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [pageLoading, finishLoading] = usePageLoading();
  const [busy, setBusy] = useState(false);
  const [busyLabel, setBusyLabel] = useState<string | null>(null);
  const [forceWizard, setForceWizard] = useState(false);
  const [wizardKey, setWizardKey] = useState(0);
  const [step, setStep] = useState(0);
  const [tab, setTab] = useState<string>('overview');
  const [haveConsole, setHaveConsole] = useState(false);
  const [confirm, setConfirm] = useState<ConfirmKind>(null);
  const [adminInput, setAdminInput] = useState('');
  const [sipInput, setSipInput] = useState('');
  const [blockInput, setBlockInput] = useState('');
  const [geoMode, setGeoMode] = useState('off');
  const [adminCountries, setAdminCountries] = useState<string[]>([]);
  const [sipCountries, setSipCountries] = useState<string[]>([]);
  const [sshRate, setSshRate] = useState(30);
  const [sipRate, setSipRate] = useState(50);
  const [idsDraft, setIdsDraft] = useState<Record<string, IdsJailDraft>>(() => ({ ...DEFAULT_IDS }));
  const [banScope, setBanScope] = useState<'ip' | 'subnet24'>('ip');
  const [listEpoch, setListEpoch] = useState(0);

  const applyLocal = useCallback((next: FirewallStatus) => {
    setFw(next);
    setGeoMode(next.geo?.mode ?? 'off');
    setAdminCountries(next.geo?.admin_countries ?? []);
    setSipCountries(next.geo?.sip_countries ?? []);
    setSshRate(next.rates?.ssh_per_minute ?? 30);
    setSipRate(next.rates?.sip_per_second ?? 50);
    setIdsDraft(idsFromStatus(next.ids));
    setBanScope(banScopeFromStatus(next.ids));
    setListEpoch((n) => n + 1);
    if (next.setup_needed === false) {
      setForceWizard(false);
    }
  }, []);

  const load = useCallback(async () => {
    try {
      const res = await api('GET', '/api/v1/captainshield/status');
      if (res.ok && res.data.firewall) {
        applyLocal(res.data.firewall as FirewallStatus);
        setError(null);
      } else {
        setError(formatApiError(res.data, 'Unable to load Captain Shield status'));
      }
    } finally {
      finishLoading();
    }
  }, [applyLocal, finishLoading]);

  useEffect(() => {
    void load();
  }, [load]);

  async function mutate(
    method: string,
    url: string,
    body?: Record<string, unknown>,
    okMessage?: string,
    waitMessage = 'Updating firewall…',
    waitDetail = 'Applying nftables rules — this can take a few seconds.',
  ): Promise<boolean> {
    if (viewOnly) {
      return false;
    }
    setBusy(true);
    setBusyLabel(waitMessage);
    setError(null);
    const waitId = toast.info(waitMessage, waitDetail, {
      sticky: true,
    });
    try {
      const res = await api(method, url, body);
      if (res.ok && res.data.firewall) {
        applyLocal(res.data.firewall as FirewallStatus);
        if (okMessage) {
          toast.success(okMessage);
        }
        return true;
      }
      const msg = formatApiError(res.data, `Request failed (${res.status})`);
      setError(msg);
      toast.error(msg);
      await load();
      return false;
    } finally {
      toast.dismiss(waitId);
      setBusy(false);
      setBusyLabel(null);
    }
  }

  async function applyLiveFirewall(): Promise<boolean> {
    return mutate(
      'POST',
      '/api/v1/captainshield/apply',
      { have_console: haveConsole },
      t('toast.policy_applied'),
      t('toast.applying_captainshield'),
    );
  }

  function openRestartSetup(): void {
    if (viewOnly) {
      return;
    }
    setWizardKey((k) => k + 1);
    setStep(0);
    setForceWizard(true);
  }

  async function runLockdown(): Promise<void> {
    setConfirm(null);
    const ok = await mutate(
      'POST',
      '/api/v1/captainshield/lockdown',
      { have_console: haveConsole },
      'Emergency lockdown applied — UI & SSH whitelist-only, SIP locked',
    );
    if (ok) {
      setTab('overview');
    }
  }

  async function runReset(): Promise<void> {
    setConfirm(null);
    if (!haveConsole) {
      const msg = 'Check “I have console access” before Clear & start fresh';
      setError(msg);
      toast.error(msg);
      return;
    }
    const ok = await mutate(
      'POST',
      '/api/v1/captainshield/reset',
      { have_console: true },
      'Lists cleared — finish the setup wizard',
    );
    if (ok) {
      setWizardKey((k) => k + 1);
      setStep(0);
      setForceWizard(true);
    }
  }

  const showWizard = !viewOnly && (forceWizard || fw?.setup_needed === true);
  const sipLiveBad = fw?.sip_live?.ok === false;
  const protectedOk = Boolean(fw?.nftables_active && fw?.apply_available && !fw?.setup_needed && !sipLiveBad);
  const modeLabel = fw?.mode === 'trusted' ? 'UI & SSH locked' : 'UI & SSH open';
  const sipLabel = fw?.sip_mode === 'lock' ? 'SIP locked' : 'SIP open';

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={pageLoading}
      meta={
        fw ? (
          <div className="captainshield-status-row">
            <Badge tone={protectedOk ? 'ok' : fw.setup_needed ? 'warn' : 'muted'}>
              {fw.setup_needed ? 'Setup needed' : protectedOk ? 'Protected' : 'Check agent'}
            </Badge>
            <Badge tone={fw.mode === 'trusted' ? 'ok' : 'warn'}>{modeLabel}</Badge>
            <Badge tone={fw.sip_mode === 'lock' && !sipLiveBad ? 'ok' : 'warn'}>{sipLabel}</Badge>
            {sipLiveBad ? <Badge tone="warn">{t('badge.sip_firewall_blocked')}</Badge> : null}
          </div>
        ) : null
      }
      actions={
        <>
          {sipLiveBad ? (
            <Button variant="primary" disabled={busy} onClick={() => void applyLiveFirewall()}>
              {t('page.title_8')}
            </Button>
          ) : null}
          {showWizard ? null : (
            <Button variant="secondary" disabled={busy || viewOnly} onClick={openRestartSetup}>{t('page.title_10')}</Button>
          )}
        </>
      }
    >
      {busyLabel ? (
        <div className="captainshield-busy" role="status" aria-live="polite" aria-busy="true">
          <Spinner />
          <div>
            <strong>{busyLabel}</strong>
            <p className="ax-help-text">Waiting for the system agent to reload nftables.</p>
          </div>
        </div>
      ) : null}
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {sipLiveBad ? (
        <div className="captainshield-sip-live-fix">
          <Alert tone="danger">{t('alert.sip_chain_unhealthy')}</Alert>
          <Button variant="primary" disabled={busy} onClick={() => void applyLiveFirewall()}>
            {t('page.title_8')}
          </Button>
        </div>
      ) : null}
      {fw?.geo_load?.state === 'loading' ? <Alert tone="info">{t('alert.geo_loading')}</Alert> : null}
      {fw?.geo_load?.state === 'failed' ? <Alert tone="warning">{t('alert.geo_failed')}</Alert> : null}
      {!fw ? <p className="ax-help-text">Loading Captain Shield…</p> : null}

      {confirm === 'lockdown' ? (
        <Confirm
          title={t('page.title_2')}
          body="Immediately lock CaptainPBX UI & SSH and SIP to the allow lists. Your current IP is added if missing. Existing lists are kept — this does not wipe settings."
          confirmLabel="Lock down now"
          danger
          onCancel={() => setConfirm(null)}
          onConfirm={() => void runLockdown()}
        />
      ) : null}

      {confirm === 'reset' ? (
        <Confirm
          title={t('page.title_3')}
          body="Removes all UI & SSH, SIP, and permanent blocklist entries and turns country rules off. UI & SSH and SIP stay open until you finish the wizard again. Requires console access confirmation. Prefer Restart setup if you only want to re-walk the wizard without wiping."
          confirmLabel="Clear & start fresh"
          danger
          onCancel={() => setConfirm(null)}
          onConfirm={() => void runReset()}
        />
      ) : null}

      {fw && showWizard ? (
        <CaptainShieldWizard
          key={wizardKey}
          fw={fw}
          step={step}
          setStep={setStep}
          busy={busy}
          onBusy={(v, label) => {
            setBusy(v);
            setBusyLabel(v ? (label ?? 'Updating firewall…') : null);
          }}
          onError={setError}
          onApplied={(next) => {
            applyLocal(next);
            setForceWizard(false);
            toast.success(t('toast.captainshield_setup_applied'));
          }}
          onExit={() => setForceWizard(false)}
        />
      ) : null}

      {fw && !showWizard ? (
        <div className="captainshield-shell">
          <CaptainShieldDashboard
            fw={fw}
            tab={tab}
            setTab={setTab}
            busy={busy}
            haveConsole={haveConsole}
            setHaveConsole={setHaveConsole}
            adminInput={adminInput}
            setAdminInput={setAdminInput}
            sipInput={sipInput}
            setSipInput={setSipInput}
            blockInput={blockInput}
            setBlockInput={setBlockInput}
            geoMode={geoMode}
            setGeoMode={setGeoMode}
            adminCountries={adminCountries}
            setAdminCountries={setAdminCountries}
            sipCountries={sipCountries}
            setSipCountries={setSipCountries}
            sshRate={sshRate}
            setSshRate={setSshRate}
            sipRate={sipRate}
            setSipRate={setSipRate}
            idsDraft={idsDraft}
            setIdsDraft={setIdsDraft}
            banScope={banScope}
            setBanScope={setBanScope}
            listEpoch={listEpoch}
            mutate={mutate}
            onRestartSetup={openRestartSetup}
            onRequestLockdown={() => setConfirm('lockdown')}
            onRequestReset={() => setConfirm('reset')}
          />
        </div>
      ) : null}
    </Page>
  );
}

type Mutate = (
  method: string,
  url: string,
  body?: Record<string, unknown>,
  okMessage?: string,
  waitMessage?: string,
  waitDetail?: string,
) => Promise<boolean>;

function defaultListenPorts(): ListenPortsDraft {
  return {
    ssh: 22,
    http: 80,
    https: 443,
    sip_udp: 5060,
    sip_tcp: 5060,
    sip_tls: 5061,
    extra: [],
  };
}

function ListenPortsPanel({
  fw,
  busy,
  mutate,
}: {
  fw: FirewallStatus;
  busy: boolean;
  mutate: Mutate;
}) {
  const t = useT('captainshield');
  const [draft, setDraft] = useState<ListenPortsDraft>(() => fw.listen_ports ?? defaultListenPorts());

  useEffect(() => {
    setDraft(fw.listen_ports ?? defaultListenPorts());
  }, [fw.listen_ports]);

  function setCore(field: keyof Omit<ListenPortsDraft, 'extra'>, value: number): void {
    setDraft((d) => ({ ...d, [field]: value }));
  }

  function addExtra(): void {
    setDraft((d) => ({
      ...d,
      extra: [...d.extra, { label: '', proto: 'tcp', port: 8443, group: 'admin', bind: 'none' }],
    }));
  }

  function updateExtra(index: number, patch: Partial<ExtraListenPort>): void {
    setDraft((d) => ({
      ...d,
      extra: d.extra.map((row, i) => (i === index ? { ...row, ...patch } : row)),
    }));
  }

  function removeExtra(index: number): void {
    setDraft((d) => ({ ...d, extra: d.extra.filter((_, i) => i !== index) }));
  }

  return (
    <PanelGrid>
      <Panel title={t('page.title_ports')}>
        <p className="ax-help-text">{t('help.ports_section')}</p>
        <Fields>
          <Field name="ssh_port" label={t('label.port_ssh')} help={t('help.port_ssh')}>
            <input
              type="number"
              min={1}
              max={65535}
              value={draft.ssh}
              onChange={(e) => setCore('ssh', Number(e.target.value) || 22)}
            />
          </Field>
          <Field name="http_port" label={t('label.port_http')} help={t('help.port_http')}>
            <input
              type="number"
              min={1}
              max={65535}
              value={draft.http}
              onChange={(e) => setCore('http', Number(e.target.value) || 80)}
            />
          </Field>
          <Field name="https_port" label={t('label.port_https')} help={t('help.port_https')}>
            <input
              type="number"
              min={1}
              max={65535}
              value={draft.https}
              onChange={(e) => setCore('https', Number(e.target.value) || 443)}
            />
          </Field>
          <Field name="sip_udp_port" label={t('label.port_sip_udp')} help={t('help.port_sip')}>
            <input
              type="number"
              min={1}
              max={65535}
              value={draft.sip_udp}
              onChange={(e) => setCore('sip_udp', Number(e.target.value) || 5060)}
            />
          </Field>
          <Field name="sip_tcp_port" label={t('label.port_sip_tcp')} help={t('help.port_sip')}>
            <input
              type="number"
              min={1}
              max={65535}
              value={draft.sip_tcp}
              onChange={(e) => setCore('sip_tcp', Number(e.target.value) || 5060)}
            />
          </Field>
          <Field name="sip_tls_port" label={t('label.port_sip_tls')} help={t('help.port_sip_tls')}>
            <input
              type="number"
              min={1}
              max={65535}
              value={draft.sip_tls}
              onChange={(e) => setCore('sip_tls', Number(e.target.value) || 5061)}
            />
          </Field>
        </Fields>
        <h3 className="captainshield-ports-extra-title">{t('page.title_extra_ports')}</h3>
        <p className="ax-help-text">{t('help.extra_ports')}</p>
        {draft.extra.map((row, index) => (
          <div className="captainshield-port-extra" key={row.id ?? `new-${index}`}>
            <Field name={`extra_label_${index}`} label={t('label.extra_port_label')}>
              <input
                value={row.label}
                onChange={(e) => updateExtra(index, { label: e.target.value })}
                placeholder={row.bind === 'none' ? t('placeholder.custom') : t('placeholder.provisioning')}
              />
            </Field>
            <Field name={`extra_proto_${index}`} label={t('label.extra_port_proto')}>
              <select
                value={row.proto}
                onChange={(e) => updateExtra(index, { proto: e.target.value })}
              >
                <option value="tcp">TCP</option>
                <option value="udp">UDP</option>
                <option value="tls">TLS</option>
              </select>
            </Field>
            <Field name={`extra_port_${index}`} label={t('label.extra_port_number')}>
              <input
                type="number"
                min={1}
                max={65535}
                value={row.port}
                onChange={(e) => updateExtra(index, { port: Number(e.target.value) || 1 })}
              />
            </Field>
            <Field name={`extra_group_${index}`} label={t('label.extra_port_group')}>
              <select
                value={row.group}
                onChange={(e) => updateExtra(index, { group: e.target.value })}
              >
                <option value="admin">{t('label.group_admin')}</option>
                <option value="sip">{t('label.group_sip')}</option>
              </select>
            </Field>
            <Field name={`extra_bind_${index}`} label={t('label.extra_port_bind')}>
              <select
                value={row.bind === 'none' ? 'none' : 'service'}
                onChange={(e) => updateExtra(index, { bind: e.target.value })}
              >
                <option value="none">{t('label.bind_none')}</option>
                <option value="service">{row.group === 'sip' ? t('label.bind_pjsip') : t('label.bind_https')}</option>
              </select>
            </Field>
            <Button variant="secondary" disabled={busy} onClick={() => removeExtra(index)}>
              {t('action.remove')}
            </Button>
          </div>
        ))}
        <div className="captainshield-port-actions">
          <Button variant="secondary" disabled={busy || draft.extra.length >= 16} onClick={addExtra}>
            {t('action.add_extra_port')}
          </Button>
          <Button
            variant="primary"
            disabled={busy}
            onClick={() =>
              void mutate(
                'PUT',
                '/api/v1/captainshield/ports',
                { ...draft },
                t('toast.ports_saved'),
                t('toast.applying_captainshield'),
                t('help.ports_apply_wait'),
              )
            }
          >
            {t('action.save_ports')}
          </Button>
        </div>
      </Panel>
    </PanelGrid>
  );
}

function CaptainShieldWizard({
  fw,
  step,
  setStep,
  busy,
  onBusy,
  onError,
  onApplied,
  onExit,
}: {
  fw: FirewallStatus;
  step: number;
  setStep: (n: number) => void;
  busy: boolean;
  onBusy: (v: boolean, label?: string) => void;
  onError: (msg: string | null) => void;
  onApplied: (fw: FirewallStatus) => void;
  onExit: () => void;
}) {
  const t = useT('captainshield');
  const toast = useToast();
  const [haveConsole, setHaveConsole] = useState(false);
  const [adminInput, setAdminInput] = useState('');
  const [sipInput, setSipInput] = useState('');
  const [draftAdmin, setDraftAdmin] = useState<string[]>(() => [...(fw.admin_allow ?? [])]);
  const [draftSip, setDraftSip] = useState<string[]>(() => [...(fw.sip_allow ?? [])]);
  const [geoMode, setGeoMode] = useState(fw.geo?.mode ?? 'off');
  const [adminCountries, setAdminCountries] = useState<string[]>([
    ...(fw.geo?.admin_countries ?? []),
  ]);
  const [sipCountries, setSipCountries] = useState<string[]>([...(fw.geo?.sip_countries ?? [])]);

  function addToDraft(
    list: string[],
    setList: (next: string[]) => void,
    value: string,
  ): void {
    const entry = value.trim().toLowerCase();
    if (!entry) return;
    if (list.includes(entry)) {
      toast.warning(t('toast.already_in_the_list'));
      return;
    }
    setList([...list, entry]);
  }

  function allowMineLocal(): void {
    const ip = (fw.client_ip ?? '').trim().toLowerCase();
    if (!ip) {
      toast.error(t('toast.could_not_determine_your_ip'));
      return;
    }
    if (!draftAdmin.includes(ip)) {
      setDraftAdmin([...draftAdmin, ip]);
    }
    toast.success(t('toast.your_ip_added_to_the_draft_nothing_applied_yet'));
    setStep(2);
  }

  function addAdmin(e: FormEvent): void {
    e.preventDefault();
    addToDraft(draftAdmin, setDraftAdmin, adminInput);
    setAdminInput('');
  }

  function addSip(e: FormEvent): void {
    e.preventDefault();
    addToDraft(draftSip, setDraftSip, sipInput);
    setSipInput('');
  }

  async function finish(): Promise<void> {
    if (draftAdmin.length === 0) {
      onError('Add at least one CaptainPBX UI & SSH whitelist entry before applying');
      return;
    }
    onBusy(true, 'Applying Captain Shield…');
    onError(null);
    const waitId = toast.info(t('toast.applying_captainshield'), 'Applying nftables rules — this can take a few seconds.', {
      sticky: true,
    });
    try {
      const res = await api('POST', '/api/v1/captainshield/setup', {
        have_console: haveConsole,
        admin_allow: draftAdmin,
        sip_allow: draftSip,
        geo: {
          mode: geoMode,
          admin_countries: adminCountries,
          sip_countries: sipCountries,
        },
      });
      if (res.ok && res.data.firewall) {
        onApplied(res.data.firewall as FirewallStatus);
        return;
      }
      const msg = formatApiError(res.data, `Setup failed (${res.status})`);
      onError(msg);
      toast.error(msg);
    } finally {
      toast.dismiss(waitId);
      onBusy(false);
    }
  }

  return (
    <Panel>
      <Stepper steps={WIZARD_STEPS} current={step} />
      <div className="captainshield-wizard-body">
        {step === 0 ? (
          <>
            <h3 className="captainshield-step-title">Protect this appliance</h3>
            <p className="ax-help-text">
              Choices stay in this browser until the last step. Apply Captain Shield then writes the lists and
              reloads the live firewall in one request. Until then, nothing is saved.
            </p>
            <ul className="captainshield-bullet">
              <li>Allow your current IP so you cannot lock yourself out</li>
              <li>Add trunk or phone IPs / hostnames for SIP</li>
              <li>Optionally limit countries, then apply once</li>
            </ul>
            <div className="captainshield-step-actions">
              <Button variant="primary" onClick={() => setStep(1)}>
                Start setup
              </Button>
              {!fw.setup_needed ? (
                <Button variant="secondary" onClick={onExit}>{t('action.cancel')}</Button>
              ) : null}
            </div>
          </>
        ) : null}

        {step === 1 ? (
          <>
            <h3 className="captainshield-step-title">Step 1 — CaptainPBX UI &amp; SSH access</h3>
            <p className="ax-help-text">
              Your client IP is <code>{fw.client_ip ?? 'unknown'}</code>
              {draftAdmin.includes((fw.client_ip ?? '').toLowerCase()) ? ' (in draft)' : ''}. Add it
              to the draft before locking CaptainPBX UI & SSH.
            </p>
            <div className="captainshield-step-actions">
              <Button variant="primary" disabled={busy || !fw.client_ip} onClick={allowMineLocal}>{t('page.title_7')}</Button>
            </div>
            <form className="captainshield-inline-form" onSubmit={addAdmin}>
              <Field name="admin_entry" label={t('label.or_add_another_ui_ssh_ip_cidr_hostname')} help={ENTRY_HELP}>
                <input
                  value={adminInput}
                  onChange={(e) => setAdminInput(e.target.value)}
                  placeholder="203.0.113.0/24 or office.example.com"
                />
              </Field>
              <Button type="submit" variant="secondary" disabled={busy}>{t('action.add')}</Button>
            </form>
            <EntryChips
              entries={draftAdmin}
              busy={busy}
              onRemove={(entry) => setDraftAdmin(draftAdmin.filter((row) => row !== entry))}
              empty="No UI & SSH whitelist entries in draft yet"
            />
            <ConsoleCheck
              checked={haveConsole}
              onChange={setHaveConsole}
              clientIp={fw.client_ip}
            />
            <div className="captainshield-step-actions">
              <Button variant="secondary" onClick={() => setStep(0)}>
                Back
              </Button>
              <Button
                variant="primary"
                disabled={busy || draftAdmin.length === 0}
                onClick={() => setStep(2)}
              >
                Continue
              </Button>
            </div>
          </>
        ) : null}

        {step === 2 ? (
          <>
            <h3 className="captainshield-step-title">Step 2 — Phones and trunks</h3>
            <p className="ax-help-text">
              Add SIP signaling sources (IP, CIDR, or hostname). Optional — you can skip and add
              trunks later from the dashboard.
            </p>
            <form className="captainshield-inline-form" onSubmit={addSip}>
              <Field name="sip_entry" label={t('label.sip_allow_entry')} help={ENTRY_HELP}>
                <input
                  value={sipInput}
                  onChange={(e) => setSipInput(e.target.value)}
                  placeholder={t('placeholder.trunk_ip_cidr_or_sip_provider_example')}
                />
              </Field>
              <Button type="submit" variant="primary" disabled={busy}>{t('action.add')}</Button>
            </form>
            <EntryChips
              entries={draftSip}
              busy={busy}
              onRemove={(entry) => setDraftSip(draftSip.filter((row) => row !== entry))}
              empty="No SIP allows in draft — optional for now"
            />
            <div className="captainshield-step-actions">
              <Button variant="secondary" onClick={() => setStep(1)}>
                Back
              </Button>
              <Button variant="secondary" onClick={() => setStep(3)}>
                Skip
              </Button>
              <Button variant="primary" onClick={() => setStep(3)}>
                Continue
              </Button>
            </div>
          </>
        ) : null}

        {step === 3 ? (
          <>
            <h3 className="captainshield-step-title">Step 3 — Countries (optional)</h3>
            <p className="ax-help-text">
              Restrict new CaptainPBX UI &amp; SSH or SIP connections by country. Whitelist entries always skip
              geo rules.
            </p>
            <GeoModePick value={geoMode} onChange={setGeoMode} />
            {geoMode !== 'off' ? (
              <>
                <CountryPick
                  label={t('label.captain_ui_ssh_countries')}
                  countries={fw.countries ?? []}
                  selected={adminCountries}
                  onChange={setAdminCountries}
                />
                <div className="captainshield-country-tools">
                  <Button
                    variant="secondary"
                    disabled={adminCountries.length === 0}
                    onClick={() => setSipCountries([...adminCountries])}
                  >
                    Copy UI &amp; SSH selection → SIP
                  </Button>
                </div>
                <CountryPick
                  label={t('label.sip_countries')}
                  countries={fw.countries ?? []}
                  selected={sipCountries}
                  onChange={setSipCountries}
                />
              </>
            ) : (
              <p className="ax-help-text">Country filter is off — skip or pick a mode above.</p>
            )}
            <div className="captainshield-step-actions">
              <Button variant="secondary" onClick={() => setStep(2)}>
                Back
              </Button>
              <Button variant="secondary" onClick={() => setStep(4)}>
                Skip
              </Button>
              <Button variant="primary" onClick={() => setStep(4)}>
                Continue
              </Button>
            </div>
          </>
        ) : null}

        {step === 4 ? (
          <>
            <h3 className="captainshield-step-title">Step 4 — Apply policy</h3>
            <p className="ax-help-text">
              This is the only save. Apply Captain Shield writes the draft to disk and reloads nftables once.
              UI & SSH: {draftAdmin.length}. SIP: {draftSip.length}. Geo: {geoMode}. Modes become UI & SSH
              whitelist-only and SIP whitelist-only.
            </p>
            {draftAdmin.length > 0 ? (
              <p className="ax-help-text">
                UI & SSH draft: <code>{draftAdmin.join(', ')}</code>
              </p>
            ) : null}
            {draftSip.length > 0 ? (
              <p className="ax-help-text">
                SIP draft: <code>{draftSip.join(', ')}</code>
              </p>
            ) : null}
            <ConsoleCheck
              checked={haveConsole}
              onChange={setHaveConsole}
              clientIp={fw.client_ip}
            />
            <div className="captainshield-step-actions">
              <Button variant="secondary" onClick={() => setStep(3)}>
                Back
              </Button>
              <Button
                variant="primary"
                disabled={busy || draftAdmin.length === 0}
                onClick={() => void finish()}
              >
                {busy ? (
                  <>
                    <Spinner />
                    Applying…
                  </>
                ) : (
                  'Apply Captain Shield'
                )}
              </Button>
            </div>
          </>
        ) : null}
      </div>
    </Panel>
  );
}

function CaptainShieldDashboard({
  fw,
  tab,
  setTab,
  busy,
  haveConsole,
  setHaveConsole,
  adminInput,
  setAdminInput,
  sipInput,
  setSipInput,
  blockInput,
  setBlockInput,
  geoMode,
  setGeoMode,
  adminCountries,
  setAdminCountries,
  sipCountries,
  setSipCountries,
  sshRate,
  setSshRate,
  sipRate,
  setSipRate,
  idsDraft,
  setIdsDraft,
  banScope,
  setBanScope,
  listEpoch,
  mutate,
  onRestartSetup,
  onRequestLockdown,
  onRequestReset,
}: {
  fw: FirewallStatus;
  tab: string;
  setTab: (id: string) => void;
  busy: boolean;
  haveConsole: boolean;
  setHaveConsole: (v: boolean) => void;
  adminInput: string;
  setAdminInput: (v: string) => void;
  sipInput: string;
  setSipInput: (v: string) => void;
  blockInput: string;
  setBlockInput: (v: string) => void;
  geoMode: string;
  setGeoMode: (v: string) => void;
  adminCountries: string[];
  setAdminCountries: (v: string[]) => void;
  sipCountries: string[];
  setSipCountries: (v: string[]) => void;
  sshRate: number;
  setSshRate: (n: number) => void;
  sipRate: number;
  setSipRate: (n: number) => void;
  idsDraft: Record<string, IdsJailDraft>;
  setIdsDraft: (next: Record<string, IdsJailDraft>) => void;
  banScope: 'ip' | 'subnet24';
  setBanScope: (v: 'ip' | 'subnet24') => void;
  listEpoch: number;
  mutate: Mutate;
  onRestartSetup: () => void;
  onRequestLockdown: () => void;
  onRequestReset: () => void;
}) {
  const t = useT('captainshield');
  const toast = useToast();
  const viewOnly = useViewOnly();
  const [apibanKey, setApibanKey] = useState('');

  return (
    <>
      <Tabs tabs={DASH_TABS} current={tab} onChange={setTab} />

      {tab === 'overview' ? (
        <PanelGrid>
          <Panel title={t('page.title_4')}>
            <dl className="captainshield-dl">
              <div>
                <dt>Engine</dt>
                <dd>{fw.engine ?? 'nftables'}</dd>
              </div>
              <div>
                <dt>System agent</dt>
                <dd>{fw.apply_available ? 'Ready' : 'Unavailable'}</dd>
              </div>
              <div>
                <dt>Your IP</dt>
                <dd>
                  <code>{fw.client_ip ?? '—'}</code>
                  {fw.client_ip_allowed ? ' · on UI & SSH whitelist' : ' · not on UI & SSH whitelist'}
                </dd>
              </div>
              <div>
                <dt>UI &amp; SSH mode</dt>
                <dd>{fw.mode === 'trusted' ? 'Allowed only' : 'Open'}</dd>
              </div>
              <div>
                <dt>SIP mode</dt>
                <dd>{fw.sip_mode === 'lock' ? 'Allowed only' : 'Open'}</dd>
              </div>
              <div>
                <dt>UI &amp; SSH whitelist</dt>
                <dd>{fw.list_counts?.whitelist_admin ?? fw.admin_allow?.length ?? 0}</dd>
              </div>
              <div>
                <dt>SIP whitelist</dt>
                <dd>{fw.list_counts?.whitelist_sip ?? fw.sip_allow?.length ?? 0}</dd>
              </div>
              <div>
                <dt>Blocklist</dt>
                <dd>{fw.list_counts?.blocklist ?? fw.block_permanent?.length ?? 0}</dd>
              </div>
              <div>
                <dt>Temporary bans</dt>
                <dd>{fw.list_counts?.bans_active ?? 0}</dd>
              </div>
            </dl>
          </Panel>

          <Panel title={t('page.title_5')}>
            <ul className="captainshield-plain-list">
              {(fw.ports?.blocked ?? []).map((p) => (
                <li key={p}>{p}</li>
              ))}
            </ul>
            <p className="ax-help-text">
              These ports stay closed on the WAN. Tenants use the CaptainPBX API or a tunnel to localhost AMI.
              See Lists for CaptainPBX UI & SSH / SIP whitelists, blocklist, and which ports are open.
            </p>
          </Panel>

          <Panel title={t('page.title_6')}>
            <div className="captainshield-action-list">
              <ActionRow
                title={t('page.title_7')}
                help={t('help.saves_your_browser_ip_to_the_captain_ui_ssh_whitel')}
              >
                <Button
                  variant="primary"
                  disabled={busy || !fw.client_ip}
                  onClick={() =>
                    void mutate(
                      'POST',
                      '/api/v1/captainshield/allow-my-ip',
                      { have_console: haveConsole },
                      'Your IP allowed',
                    )
                  }
                >
                  Allow my IP
                </Button>
              </ActionRow>
              <ActionRow
                title={t('page.title_8')}
                help={t('help.optional_add_remove_enable_lockdown_and_clear_al')}
              >
                <Button
                  variant="secondary"
                  disabled={busy}
                  onClick={() =>
                    void mutate(
                      'POST',
                      '/api/v1/captainshield/apply',
                      { have_console: haveConsole },
                      t('toast.policy_applied'),
                      t('toast.applying_captainshield'),
                    )
                  }
                >
                  {t('action.reapply_now')}
                </Button>
              </ActionRow>
            </div>
          </Panel>

          <Panel title={t('page.title_9')}>
            <div className="captainshield-action-list">
              <ActionRow
                title={t('page.title_10')}
                help={t('help.opens_the_wizard_again_lists_stay_as_they_are_un')}
              >
                <Button variant="secondary" disabled={busy || viewOnly} onClick={onRestartSetup}>{t('page.title_10')}</Button>
              </ActionRow>
              <ActionRow
                title={t('page.title_11')}
                help={t('help.saves_and_applies_immediately_captain_ui_ssh_and_s')}
              >
                <Button variant="danger" disabled={busy} onClick={onRequestLockdown}>{t('page.title_11')}</Button>
              </ActionRow>
              <ActionRow
                title={t('page.title_12')}
                help={t('help.saves_empty_lists_and_applies_immediately_ui_ssh')}
              >
                <Button variant="danger" disabled={busy} onClick={onRequestReset}>{t('page.title_12')}</Button>
              </ActionRow>
            </div>
            <ConsoleCheck
              checked={haveConsole}
              onChange={setHaveConsole}
              clientIp={fw.client_ip}
            />
          </Panel>
        </PanelGrid>
      ) : null}

      {tab === 'lists' ? (
        <PanelGrid>
          <Panel title={t('page.title_13')}>
            <p className="ax-help-text">
              What the appliance currently exposes. Whitelist-only means only listed IPs, CIDRs, and
              FQDNs may connect.
            </p>
            <ul className="captainshield-exposure-list">
              {(fw.internet_exposure?.rows ?? []).map((row) => (
                <li key={row.service}>
                  <div className="captainshield-exposure-head">
                    <strong>{row.service}</strong>
                    <Badge tone={row.exposure === 'open_to_internet' ? 'warn' : 'ok'}>
                      {row.exposure === 'open_to_internet' ? 'Open to internet' : 'Whitelist only'}
                    </Badge>
                  </div>
                  <code>{row.ports.join(', ')}</code>
                  <p className="ax-help-text">{row.detail}</p>
                </li>
              ))}
            </ul>
            <p className="ax-help-text" style={{ marginTop: '0.85rem' }}>
              Always closed:{' '}
              {(fw.internet_exposure?.always_closed ?? fw.ports?.blocked ?? []).join(' · ')}
            </p>
          </Panel>

          <Panel title={t('page.title_14')}>
            <p className="ax-help-text">
              Who may reach the CaptainPBX web UI (HTTPS) and SSH. FQDNs show every resolved IP currently applied. Move to blocklist removes access and drops the source.
            </p>
            <ManagedFirewallList
              kind="admin"
              refreshKey={listEpoch}
              busy={busy}
              empty="No CaptainPBX UI & SSH whitelist entries"
              actions={(entry) => (
                <>
                  <Button
                    variant="secondary"
                    disabled={busy}
                    onClick={() =>
                      void mutate(
                        'POST',
                        '/api/v1/captainshield/move',
                        { entry, from: 'admin', to: 'sip', have_console: haveConsole },
                        'Moved to SIP whitelist',
                      )
                    }
                  >
                    → SIP whitelist
                  </Button>
                  <Button
                    variant="danger"
                    disabled={busy}
                    onClick={() =>
                      void mutate(
                        'POST',
                        '/api/v1/captainshield/move',
                        { entry, from: 'admin', to: 'block', have_console: haveConsole },
                        'Moved to blocklist',
                      )
                    }
                  >
                    → Blocklist
                  </Button>
                </>
              )}
            />
            <ConsoleCheck
              checked={haveConsole}
              onChange={setHaveConsole}
              clientIp={fw.client_ip}
            />
          </Panel>

          <Panel title={t('page.title_15')}>
            <p className="ax-help-text">
              Phones and trunks. Move to the CaptainPBX UI & SSH whitelist, or to blocklist to drop them.
            </p>
            <ManagedFirewallList
              kind="sip"
              refreshKey={listEpoch}
              busy={busy}
              empty="No SIP whitelist entries"
              actions={(entry) => (
                <>
                  <Button
                    variant="secondary"
                    disabled={busy}
                    onClick={() =>
                      void mutate(
                        'POST',
                        '/api/v1/captainshield/move',
                        { entry, from: 'sip', to: 'admin', have_console: haveConsole },
                        'Moved to CaptainPBX UI & SSH whitelist',
                      )
                    }
                  >
                    → UI & SSH whitelist
                  </Button>
                  <Button
                    variant="danger"
                    disabled={busy}
                    onClick={() =>
                      void mutate(
                        'POST',
                        '/api/v1/captainshield/move',
                        { entry, from: 'sip', to: 'block' },
                        'Moved to blocklist',
                      )
                    }
                  >
                    → Blocklist
                  </Button>
                </>
              )}
            />
          </Panel>

          <Panel title={t('page.title_16')}>
            <p className="ax-help-text">
              Permanent drops. Each entry shows who blocked it (login name). Move back to a whitelist
              to allow again (saves and applies in one click).
            </p>
            <ManagedFirewallList
              kind="block"
              refreshKey={listEpoch}
              busy={busy}
              empty="Blocklist is empty"
              actions={(entry) => (
                <>
                  <Button
                    variant="secondary"
                    disabled={busy}
                    onClick={() =>
                      void mutate(
                        'POST',
                        '/api/v1/captainshield/move',
                        { entry, from: 'block', to: 'admin', have_console: haveConsole },
                        'Moved to CaptainPBX UI & SSH whitelist',
                      )
                    }
                  >
                    → UI & SSH whitelist
                  </Button>
                  <Button
                    variant="secondary"
                    disabled={busy}
                    onClick={() =>
                      void mutate(
                        'POST',
                        '/api/v1/captainshield/move',
                        { entry, from: 'block', to: 'sip' },
                        'Moved to SIP whitelist',
                      )
                    }
                  >
                    → SIP whitelist
                  </Button>
                </>
              )}
            />
          </Panel>
        </PanelGrid>
      ) : null}

      {tab === 'access' ? (
        <PanelGrid>
          <Panel title={t('page.title_17')}>
            <p className="ax-help-text">
              Controls who may open the CaptainPBX web UI and SSH. Each Add, Remove, or mode change saves and applies live — no separate Apply.
            </p>
            <div className="captainshield-action-list">
              <ActionRow
                title={t('page.title_21')}
                help={t('help.only_captain_ui_ssh_whitelist_entries_may_use_ssh_')}
              >
                <Button
                  variant={fw.mode === 'trusted' ? 'primary' : 'secondary'}
                  disabled={busy || fw.mode === 'trusted'}
                  onClick={() =>
                    void mutate(
                      'POST',
                      '/api/v1/captainshield/mode',
                      { mode: 'trusted', have_console: haveConsole },
                      'CaptainPBX UI & SSH locked to whitelist',
                    )
                  }
                >
                  Allowed only
                </Button>
              </ActionRow>
              <ActionRow
                title={t('page.title_19')}
                help={t('help.temporarily_opens_captain_ui_ssh_ports_to_the_inte')}
              >
                <Button
                  variant={fw.mode === 'open' ? 'primary' : 'secondary'}
                  disabled={busy || viewOnly || fw.mode === 'open'}
                  onClick={() =>
                    void mutate('POST', '/api/v1/captainshield/mode', { mode: 'open' }, 'CaptainPBX UI & SSH open (break-glass)')
                  }
                >
                  Open
                </Button>
              </ActionRow>
            </div>
            <form
              className="captainshield-inline-form"
              onSubmit={(e) => {
                e.preventDefault();
                if (!adminInput.trim()) return;
                void mutate(
                  'POST',
                  '/api/v1/captainshield/admin-allow',
                  { entry: adminInput.trim(), have_console: haveConsole },
                  'UI & SSH whitelist entry added',
                ).then((ok) => {
                  if (ok) setAdminInput('');
                });
              }}
            >
              <Field name="admin_entry" label={t('label.add_ip_cidr_or_hostname')} help={ENTRY_HELP}>
                <input
                  value={adminInput}
                  onChange={(e) => setAdminInput(e.target.value)}
                  placeholder="203.0.113.0/24 or office.example.com"
                />
              </Field>
              <Button type="submit" variant="primary" disabled={busy}>{t('action.add')}</Button>
            </form>
            <ManagedFirewallList
              kind="admin"
              refreshKey={listEpoch}
              busy={busy}
              empty="No CaptainPBX UI & SSH whitelist entries"
              actions={(entry) => (
                <Button
                  variant="secondary"
                  disabled={busy}
                  onClick={() =>
                    void mutate('POST', '/api/v1/captainshield/admin-allow/revoke', { entry }, 'Removed')
                  }
                >
                  Remove
                </Button>
              )}
            />
            <ConsoleCheck
              checked={haveConsole}
              onChange={setHaveConsole}
              clientIp={fw.client_ip}
            />
          </Panel>
          <Panel title={t('page.title_20')}>
            <p className="ax-help-text">
              Each Add, Remove, or mode change is saved and applied live in the same click.
            </p>
            <div className="captainshield-action-list">
              <ActionRow
                title={t('page.title_21')}
                help={t('help.only_sip_whitelist_plus_ui_ssh_whitelist_sources')}
              >
                <Button
                  variant={fw.sip_mode === 'lock' ? 'primary' : 'secondary'}
                  disabled={busy || fw.sip_mode === 'lock'}
                  onClick={() =>
                    void mutate('POST', '/api/v1/captainshield/sip-mode', { mode: 'lock' }, 'SIP locked')
                  }
                >
                  Allowed only
                </Button>
              </ActionRow>
              <ActionRow
                title={t('page.title_22')}
                help={t('help.allows_sip_signaling_from_any_source_prefer_allo')}
              >
                <Button
                  variant={fw.sip_mode === 'open' ? 'primary' : 'secondary'}
                  disabled={busy || fw.sip_mode === 'open'}
                  onClick={() =>
                    void mutate('POST', '/api/v1/captainshield/sip-mode', { mode: 'open' }, 'SIP open')
                  }
                >
                  Open
                </Button>
              </ActionRow>
            </div>
            <form
              className="captainshield-inline-form"
              onSubmit={(e) => {
                e.preventDefault();
                if (!sipInput.trim()) return;
                void mutate(
                  'POST',
                  '/api/v1/captainshield/sip-allow',
                  { entry: sipInput.trim() },
                  'SIP entry added',
                ).then((ok) => {
                  if (ok) setSipInput('');
                });
              }}
            >
              <Field name="sip_entry" label={t('label.add_ip_cidr_or_hostname')} help={ENTRY_HELP}>
                <input
                  value={sipInput}
                  onChange={(e) => setSipInput(e.target.value)}
                  placeholder="sip.provider.example or 198.51.100.0/24"
                />
              </Field>
              <Button type="submit" variant="primary" disabled={busy}>{t('action.add')}</Button>
            </form>
            <ManagedFirewallList
              kind="sip"
              refreshKey={listEpoch}
              busy={busy}
              empty="No SIP allow entries"
              actions={(entry) => (
                <Button
                  variant="secondary"
                  disabled={busy}
                  onClick={() =>
                    void mutate('POST', '/api/v1/captainshield/sip-allow/revoke', { entry }, 'Removed')
                  }
                >
                  Remove
                </Button>
              )}
            />
          </Panel>
        </PanelGrid>
      ) : null}

      {tab === 'ports' ? (
        <ListenPortsPanel fw={fw} busy={busy} mutate={mutate} />
      ) : null}

      {tab === 'blocklist' ? (
        <PanelGrid>
          <Panel title={t('page.title_23')}>
            <p className="ax-help-text">
              Permanent drops before whitelist or country rules. Each entry shows who blocked it
              (login name). Temporary IDS bans are listed below. Saves and applies immediately.
            </p>
            <form
              className="captainshield-inline-form"
              onSubmit={(e) => {
                e.preventDefault();
                if (!blockInput.trim()) return;
                void mutate(
                  'POST',
                  '/api/v1/captainshield/block',
                  { entry: blockInput.trim() },
                  'Added to blocklist',
                ).then((ok) => {
                  if (ok) setBlockInput('');
                });
              }}
            >
              <Field name="block_entry" label={t('label.add_ip_cidr_or_hostname_to_blocklist')} help={ENTRY_HELP}>
                <input
                  value={blockInput}
                  onChange={(e) => setBlockInput(e.target.value)}
                  placeholder={t('placeholder.source_ip_subnet_or_hostname')}
                />
              </Field>
              <Button type="submit" variant="primary" disabled={busy}>{t('action.add_to_blocklist')}</Button>
            </form>
            <ManagedFirewallList
              kind="block"
              refreshKey={listEpoch}
              busy={busy}
              empty="Blocklist is empty"
              actions={(entry) => (
                <>
                  <Button
                    variant="secondary"
                    disabled={busy}
                    onClick={() =>
                      void mutate(
                        'POST',
                        '/api/v1/captainshield/move',
                        { entry, from: 'block', to: 'admin', have_console: haveConsole },
                        'Moved to CaptainPBX UI & SSH whitelist',
                      )
                    }
                  >
                    → UI & SSH whitelist
                  </Button>
                  <Button
                    variant="secondary"
                    disabled={busy}
                    onClick={() =>
                      void mutate(
                        'POST',
                        '/api/v1/captainshield/move',
                        { entry, from: 'block', to: 'sip' },
                        'Moved to SIP whitelist',
                      )
                    }
                  >
                    → SIP whitelist
                  </Button>
                  <Button
                    variant="secondary"
                    disabled={busy}
                    onClick={() =>
                      void mutate('POST', '/api/v1/captainshield/block/revoke', { entry }, 'Removed from blocklist')
                    }
                  >
                    Remove
                  </Button>
                </>
              )}
            />
            <ConsoleCheck
              checked={haveConsole}
              onChange={setHaveConsole}
              clientIp={fw.client_ip}
            />
          </Panel>
          <Panel title={t('page.title_24')}>
            <p className="ax-help-text">
              Temporary blocks from intrusion detection (IDS) or a manual ban. Each row shows who
              blocked the IP. Remove here to unban immediately. Tune IDS thresholds on the{' '}
              <button type="button" className="captainshield-linkish ax-view-ok" onClick={() => setTab('ids')}>
                IDS
              </button>{' '}
              tab.
            </p>
            <ManagedFirewallList
              kind="bans"
              refreshKey={listEpoch}
              busy={busy}
              empty="No active temporary bans"
              actions={(entry) => (
                <Button
                  variant="secondary"
                  disabled={busy}
                  onClick={() =>
                    void mutate('POST', '/api/v1/captainshield/unban', { ip: entry }, 'Removed from temporary blocklist')
                  }
                >
                  Remove
                </Button>
              )}
            />
          </Panel>
        </PanelGrid>
      ) : null}

      {tab === 'apiban' ? (
        <PanelGrid>
          <Panel title={t('page.title_25')}>
            <p className="ax-help-text">
              Optional add-on. Leave this off if you have no APIBAN key — CaptainPBX works fine without it.
              When enabled, it pulls known SIP/HTTP attacker IPs into nftables. Your CaptainPBX UI &amp; SSH and
              SIP whitelist entries always win over this list. Free key:{' '}
              <a href="https://apiban.org/" target="_blank" rel="noreferrer">
                apiban.org
              </a>
              .
            </p>
            {!fw.threat?.key_configured ? (
              <Alert tone="info">
                No API key yet. Paste a key below only if you want the community list. Skip this tab
                otherwise.
              </Alert>
            ) : null}
            <dl className="captainshield-dl">
              <div>
                <dt>Status</dt>
                <dd>{fw.threat?.enabled ? 'Enabled' : 'Disabled (optional)'}</dd>
              </div>
              <div>
                <dt>API key</dt>
                <dd>{fw.threat?.key_configured ? 'Configured' : 'Not set — optional'}</dd>
              </div>
              <div>
                <dt>Last sync</dt>
                <dd>{fw.threat?.last_sync ?? 'Not synced yet'}</dd>
              </div>
              <div>
                <dt>Listed IPs</dt>
                <dd>{typeof fw.threat?.count === 'number' ? fw.threat.count : '—'}</dd>
              </div>
              <div>
                <dt>Provider</dt>
                <dd>{fw.threat?.provider ?? 'apiban'}</dd>
              </div>
            </dl>
            {fw.threat?.last_error ? (
              <Alert tone="danger">{fw.threat.last_error}</Alert>
            ) : null}
            <form
              className="captainshield-inline-form"
              onSubmit={(e: FormEvent) => {
                e.preventDefault();
                const key = apibanKey.trim();
                if (!key) {
                  toast.error(t('toast.paste_your_apiban_api_key_first'));
                  return;
                }
                void mutate(
                  'POST',
                  '/api/v1/captainshield/threat',
                  { api_key: key, enabled: true, refresh: true },
                  'APIBAN key saved and list enabled',
                ).then((ok) => {
                  if (ok) setApibanKey('');
                });
              }}
            >
              <Field
                name="apiban_key"
                label={fw.threat?.key_configured ? 'Replace APIBAN API key' : 'APIBAN API key (optional)'}
                help={t('help.only_needed_if_you_want_the_community_threat_lis')}
              >
                <input
                  type="password"
                  autoComplete="off"
                  spellCheck={false}
                  value={apibanKey}
                  onChange={(e) => setApibanKey(e.target.value)}
                  placeholder={
                    fw.threat?.key_configured
                      ? 'Enter a new key to replace'
                      : 'Paste key only if you use APIBAN'
                  }
                />
              </Field>
              <Button type="submit" variant="primary" disabled={busy || apibanKey.trim() === ''}>{t('action.save_amp_enable')}</Button>
            </form>
            <div className="captainshield-action-list">
              <ActionRow
                title={t('page.title_26')}
                help={t('help.requires_a_saved_key_skip_if_you_are_not_using_a')}
              >
                <Button
                  variant={fw.threat?.enabled ? 'primary' : 'secondary'}
                  disabled={busy || fw.threat?.enabled || !fw.threat?.key_configured}
                  onClick={() =>
                    void mutate(
                      'POST',
                      '/api/v1/captainshield/threat',
                      { enabled: true, refresh: true },
                      'APIBAN enabled',
                    )
                  }
                >
                  Enable
                </Button>
              </ActionRow>
              <ActionRow
                title={t('page.title_27')}
                help={t('help.pull_the_latest_apiban_list_and_reload_the_firew')}
              >
                <Button
                  variant="primary"
                  disabled={busy || !fw.threat?.enabled || !fw.threat?.key_configured}
                  onClick={() =>
                    void mutate(
                      'POST',
                      '/api/v1/captainshield/threat',
                      { refresh: true },
                      'APIBAN list refreshed',
                    )
                  }
                >
                  Refresh
                </Button>
              </ActionRow>
              <ActionRow
                title={t('page.title_28')}
                help={t('help.turns_the_community_list_off_whitelists_are_unch')}
              >
                <Button
                  variant={!fw.threat?.enabled ? 'primary' : 'secondary'}
                  disabled={busy || !fw.threat?.enabled}
                  onClick={() =>
                    void mutate('POST', '/api/v1/captainshield/threat', { enabled: false }, 'APIBAN disabled')
                  }
                >
                  Disable
                </Button>
              </ActionRow>
            </div>
            <p className="captainshield-apiban-credit">
              Threat intelligence information provided by{' '}
              <a href="https://apiban.org/" target="_blank" rel="noreferrer">
                APIBAN
              </a>{' '}
              (free community service).
            </p>
          </Panel>
        </PanelGrid>
      ) : null}

      {tab === 'countries' ? (
        <Panel title={t('page.title_29')}>
          <p className="ax-help-text">
            Optional geo filter for new CaptainPBX UI &amp; SSH or SIP connections. Explicit whitelist entries
            always skip country rules. Saving reloads nftables and can take a few seconds.
          </p>
          <GeoModePick value={geoMode} onChange={setGeoMode} />
          {geoMode !== 'off' ? (
            <>
              <CountryPick
                label={t('label.captain_ui_ssh_countries')}
                countries={fw.countries ?? []}
                selected={adminCountries}
                onChange={setAdminCountries}
              />
              <div className="captainshield-country-tools">
                <Button
                  variant="secondary"
                  disabled={adminCountries.length === 0}
                  onClick={() => setSipCountries([...adminCountries])}
                >
                  Copy UI &amp; SSH selection → SIP
                </Button>
              </div>
              <CountryPick
                label={t('label.sip_countries')}
                countries={fw.countries ?? []}
                selected={sipCountries}
                onChange={setSipCountries}
              />
            </>
          ) : (
            <p className="ax-help-text">No countries needed while the filter is off.</p>
          )}
          <ConsoleCheck
            checked={haveConsole}
            onChange={setHaveConsole}
            clientIp={fw.client_ip}
          />
          <div className="captainshield-action-list">
            <ActionRow
              title={t('page.title_30')}
              help={t('help.writes_country_rules_and_reloads_the_live_firewa')}
            >
              <Button
                variant="primary"
                disabled={busy}
                onClick={() =>
                  void mutate(
                    'POST',
                    '/api/v1/captainshield/geo',
                    {
                      mode: geoMode,
                      admin_countries: adminCountries,
                      sip_countries: sipCountries,
                      have_console: haveConsole,
                    },
                    'Countries saved',
                    'Saving countries…',
                  )
                }
              >
                {busy ? (
                  <>
                    <Spinner />
                    Saving…
                  </>
                ) : (
                  'Save countries'
                )}
              </Button>
            </ActionRow>
          </div>
        </Panel>
      ) : null}

      {tab === 'ids' ? (
        <PanelGrid>
          <Panel title={t('page.title_31')}>
            <p className="ax-help-text">
              Counts failed logins from one source. When the count hits your limit, that source is
              temporarily banned. Whitelisted IPs are never auto-banned. By default only the single
              offending IP is banned — not the whole office subnet.
            </p>
            <div className="ax-alert ax-alert-info" role="status">
              Unban anytime:{' '}
              <button type="button" className="captainshield-linkish ax-view-ok" onClick={() => setTab('blocklist')}>
                Blocklist
              </button>{' '}
              → Temporary bans → Remove. Phones behind one shared public IP should be on the SIP
              whitelist, or one bad phone can ban that shared egress IP for everyone.
            </div>
            <Fields>
              <Field
                name="ban_scope"
                label={t('label.when_ids_bans_block')}
                help={t('help.recommended_this_ip_only_24_is_for_internet_scan')}
              >
                <select
                  value={banScope}
                  onChange={(e) => setBanScope(e.target.value === 'subnet24' ? 'subnet24' : 'ip')}
                >
                  <option value="ip">This IP only (recommended)</option>
                  <option value="subnet24">Entire /24 subnet (aggressive)</option>
                </select>
              </Field>
            </Fields>
            {banScope === 'subnet24' ? (
              <div className="ax-alert ax-alert-warning" role="status">
                /24 bans 256 addresses around the offender. Safe for random scanners; dangerous if a
                phone or admin shares a small provider range with others.
              </div>
            ) : null}
            <div className="captainshield-ids-jails">
              {(
                [
                  {
                    id: 'web_login',
                    title: 'Web (UI login)',
                    help: 'Failed CaptainPBX UI / API sign-ins from one IP.',
                  },
                  {
                    id: 'sip_auth',
                    title: 'SIP auth',
                    help: 'Failed phone/trunk REGISTER or auth. Bans that phone’s source IP only (unless /24 is selected above).',
                  },
                  {
                    id: 'ssh',
                    title: 'SSH',
                    help: 'Failed SSH password or invalid-user attempts.',
                  },
                ] as const
              ).map((jail) => {
                const row = idsDraft[jail.id] ?? DEFAULT_IDS[jail.id];
                return (
                  <div key={jail.id} className="captainshield-ids-jail">
                    <div className="captainshield-ids-jail-copy">
                      <strong>{jail.title}</strong>
                      <p className="ax-help-text">{jail.help}</p>
                    </div>
                    <Fields>
                      <Field
                        name={`${jail.id}_threshold`}
                        label={t('label.failed_attempts')}
                        help={t('help.ban_after_this_many_failures')}
                      >
                        <input
                          type="number"
                          min={1}
                          max={500}
                          value={row.threshold}
                          onChange={(e) =>
                            setIdsDraft({
                              ...idsDraft,
                              [jail.id]: { ...row, threshold: Number(e.target.value) },
                            })
                          }
                        />
                      </Field>
                      <Field
                        name={`${jail.id}_window`}
                        label={t('label.within_minutes')}
                        help={t('help.rolling_window_that_counts_those_failures')}
                      >
                        <input
                          type="number"
                          min={1}
                          max={1440}
                          value={row.window_minutes}
                          onChange={(e) =>
                            setIdsDraft({
                              ...idsDraft,
                              [jail.id]: { ...row, window_minutes: Number(e.target.value) },
                            })
                          }
                        />
                      </Field>
                      <Field
                        name={`${jail.id}_ban`}
                        label={t('label.ban_length_hours')}
                        help={t('help.how_long_the_temporary_ban_lasts')}
                      >
                        <input
                          type="number"
                          min={1}
                          max={168}
                          value={row.ban_hours}
                          onChange={(e) =>
                            setIdsDraft({
                              ...idsDraft,
                              [jail.id]: { ...row, ban_hours: Number(e.target.value) },
                            })
                          }
                        />
                      </Field>
                    </Fields>
                  </div>
                );
              })}
            </div>
            <div className="captainshield-action-list">
              <ActionRow
                title={t('page.title_32')}
                help={t('help.stores_these_numbers_and_ban_scope_they_take_eff')}
              >
                <Button
                  variant="primary"
                  disabled={busy}
                  onClick={() =>
                    void mutate(
                      'POST',
                      '/api/v1/captainshield/ids',
                      {
                        ban_scope: banScope,
                        web_login: idsDraft.web_login,
                        sip_auth: idsDraft.sip_auth,
                        ssh: idsDraft.ssh,
                      },
                      'IDS settings saved',
                      'Saving IDS settings…',
                      'Updating ban thresholds…',
                    )
                  }
                >
                  {busy ? (
                    <>
                      <Spinner />
                      Saving…
                    </>
                  ) : (
                    'Save IDS settings'
                  )}
                </Button>
              </ActionRow>
            </div>
          </Panel>

          <Panel title={t('page.title_33')}>
            <p className="ax-help-text">
              Separate from intrusion detection. These are nftables meters that slow connection floods
              — how many new SSH sessions per minute, or new SIP packets per second, from the
              internet. They do not count failed passwords and do not create Temporary bans. Lower
              values harden against scanners; raise them if legitimate phones or admins are dropped
              under load.
            </p>
            <Fields>
              <Field
                name="ssh_rate"
                label={t('label.ssh_new_connections_minute')}
                help={t('help.caps_brand_new_ssh_handshakes_does_not_cut_off_a')}
              >
                <input
                  type="number"
                  min={1}
                  max={600}
                  value={sshRate}
                  onChange={(e) => setSshRate(Number(e.target.value))}
                />
              </Field>
              <Field
                name="sip_rate"
                label={t('label.sip_new_packets_second')}
                help={t('help.caps_new_sip_signaling_packets_established_calls')}
              >
                <input
                  type="number"
                  min={1}
                  max={500}
                  value={sipRate}
                  onChange={(e) => setSipRate(Number(e.target.value))}
                />
              </Field>
            </Fields>
            <div className="captainshield-action-list">
              <ActionRow
                title={t('page.title_34')}
                help={t('help.writes_the_meters_and_reloads_the_live_firewall_')}
              >
                <Button
                  variant="primary"
                  disabled={busy}
                  onClick={() =>
                    void mutate(
                      'POST',
                      '/api/v1/captainshield/rates',
                      { ssh_per_minute: sshRate, sip_per_second: sipRate },
                      'Rate limits saved',
                      'Saving rate limits…',
                    )
                  }
                >
                  {busy ? (
                    <>
                      <Spinner />
                      Saving…
                    </>
                  ) : (
                    'Save rate limits'
                  )}
                </Button>
              </ActionRow>
            </div>
          </Panel>
        </PanelGrid>
      ) : null}
    </>
  );
}

const LIST_PAGE_SIZE = 25;

type ListKind = 'admin' | 'sip' | 'block' | 'bans';

type ListPage = {
  entries: Array<ListEntry & BanEntry & { ip?: string }>;
  total: number;
  page: number;
  page_count: number;
  per_page: number;
};

function ManagedFirewallList({
  kind,
  refreshKey,
  busy,
  empty,
  actions,
}: {
  kind: ListKind;
  refreshKey: number;
  busy: boolean;
  empty: string;
  actions: (entry: string) => ReactNode;
}) {
  const t = useT('captainshield');
  const [query, setQuery] = useState('');
  const deferredQuery = useDeferredValue(query);
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [data, setData] = useState<ListPage>({
    entries: [],
    total: 0,
    page: 1,
    page_count: 1,
    per_page: LIST_PAGE_SIZE,
  });

  useEffect(() => {
    setPage(1);
  }, [deferredQuery, kind]);

  useEffect(() => {
    let cancelled = false;
    const params = new URLSearchParams({
      kind,
      q: deferredQuery,
      page: String(page),
      per_page: String(LIST_PAGE_SIZE),
    });
    setLoading(true);
    setError(null);
    void (async () => {
      const res = await api('GET', `/api/v1/captainshield/lists?${params.toString()}`);
      if (cancelled) {
        return;
      }
      if (!res.ok) {
        setError(formatApiError(res.data, 'Unable to load list'));
        setLoading(false);
        return;
      }
      const entries = Array.isArray(res.data.entries) ? (res.data.entries as ListPage['entries']) : [];
      setData({
        entries,
        total: typeof res.data.total === 'number' ? res.data.total : entries.length,
        page: typeof res.data.page === 'number' ? res.data.page : page,
        page_count: typeof res.data.page_count === 'number' ? res.data.page_count : 1,
        per_page: typeof res.data.per_page === 'number' ? res.data.per_page : LIST_PAGE_SIZE,
      });
      setLoading(false);
    })();
    return () => {
      cancelled = true;
    };
  }, [kind, deferredQuery, page, refreshKey]);

  return (
    <div className="captainshield-managed-list">
      <Toolbar
        value={query}
        onChange={setQuery}
        placeholder={t('placeholder.search_ip_hostname_cidr_or_who_blocked')}
        label={t('label.search')}
        count={String(data.total)}
      />
      {loading ? (
        <p className="ax-help-text captainshield-list-loading">
          <Spinner /> Loading page…
        </p>
      ) : null}
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {!loading && data.total === 0 ? <p className="ax-help-text">{empty}</p> : null}
      {data.entries.length > 0 ? (
        <ul className="captainshield-list-entries">
          {data.entries.map((row) => {
            const key = row.entry || row.ip || '?';
            const isBan = kind === 'bans';
            return (
              <li key={key}>
                <div className="captainshield-list-entry-main">
                  <div className="captainshield-list-entry-title">
                    <code>{key}</code>
                    {isBan ? (
                      <Badge tone={row.source === 'ids' ? 'warn' : 'muted'}>
                        {row.source === 'ids' ? 'IDS' : 'User'}
                      </Badge>
                    ) : (
                      <Badge tone="muted">
                        {row.kind === 'fqdn' ? 'FQDN' : row.kind === 'cidr' ? 'CIDR' : 'IP'}
                      </Badge>
                    )}
                  </div>
                  {row.blocked_label ? (
                    <p className="ax-help-text">
                      Blocked by {row.blocked_label}
                      {row.blocked_at ? ` · ${formatWhen(row.blocked_at)}` : ''}
                      {row.until ? ` · until ${formatWhen(String(row.until))}` : ''}
                      {row.hours ? ` · ${row.hours}h` : ''}
                    </p>
                  ) : null}
                  {!isBan && row.kind === 'fqdn' ? (
                    <p className="ax-help-text">
                      Resolved:{' '}
                      {(row.resolved ?? []).length > 0
                        ? (row.resolved ?? []).join(', ')
                        : 'not resolved yet (applies on next reload)'}
                    </p>
                  ) : null}
                </div>
                <div className="captainshield-list-entry-actions">{actions(key)}</div>
              </li>
            );
          })}
        </ul>
      ) : null}
      <Pagination
        page={data.page}
        pageCount={data.page_count}
        onPage={setPage}
        total={data.total}
        perPage={data.per_page}
      />
      {busy ? <p className="ax-help-text">Waiting for firewall update…</p> : null}
    </div>
  );
}

function formatWhen(value: string): string {
  const ms = Date.parse(value);
  if (Number.isNaN(ms)) {
    return value;
  }
  try {
    return new Date(ms).toLocaleString();
  } catch {
    return value;
  }
}

function ActionRow({
  title,
  help,
  children,
}: {
  title: string;
  help: string;
  children: ReactNode;
}) {
  return (
    <div className="captainshield-action-row">
      <div className="captainshield-action-copy">
        <strong>{title}</strong>
        <p className="ax-help-text">{help}</p>
      </div>
      <div className="captainshield-action-controls">{children}</div>
    </div>
  );
}

function ConsoleCheck({
  checked,
  onChange,
  clientIp,
}: {
  checked: boolean;
  onChange: (v: boolean) => void;
  clientIp?: string | null;
}) {
  const viewOnly = useViewOnly();
  const ip = clientIp ? ` (${clientIp})` : '';
  return (
    <div className={`captainshield-console-field${checked ? ' is-on' : ''}${viewOnly ? ' is-locked' : ''}`}>
      <div className="captainshield-console-head">
        <strong>If this browser is locked out</strong>
        <p className="ax-help-text">
          This box is a safety switch. It is not saved by itself — it only travels with the next
          action you click.
        </p>
      </div>
      <label className="ax-check">
        <input
          type="checkbox"
          checked={checked}
          disabled={viewOnly}
          onChange={(e) => onChange(e.target.checked)}
        />
        <span>I can still reach this appliance from console (serial, VNC, or local keyboard)</span>
      </label>
      {checked ? (
        <p className="captainshield-console-outcome is-warn">
          <strong>Checked:</strong> the next action is allowed even if it would block this browser
          IP{ip} from the CaptainPBX UI and SSH. Use this only when you have another way in. Required for
          Clear &amp; start fresh.
        </p>
      ) : (
        <p className="captainshield-console-outcome">
          <strong>Not checked (safer):</strong> Captain Shield refuses any action that would lock this
          browser IP{ip} out of the CaptainPBX UI and SSH. Add your IP first, or leave this unchecked.
        </p>
      )}
    </div>
  );
}

function EntryChips({
  entries,
  busy,
  onRemove,
  empty,
  removeLabel = 'Remove',
}: {
  entries: string[];
  busy: boolean;
  onRemove: (entry: string) => void;
  empty: string;
  removeLabel?: string;
}) {
  const t = useT('captainshield');
  const [query, setQuery] = useState('');
  const deferredQuery = useDeferredValue(query);
  const [page, setPage] = useState(1);
  const filtered = useMemo(() => {
    const q = deferredQuery.trim().toLowerCase();
    if (q === '') {
      return entries;
    }
    return entries.filter((entry) => entry.toLowerCase().includes(q));
  }, [entries, deferredQuery]);
  const pageCount = Math.max(1, Math.ceil(filtered.length / LIST_PAGE_SIZE));
  const safePage = Math.min(page, pageCount);
  const slice = filtered.slice((safePage - 1) * LIST_PAGE_SIZE, safePage * LIST_PAGE_SIZE);

  useEffect(() => {
    setPage(1);
  }, [deferredQuery, entries.length]);

  if (entries.length === 0) {
    return <p className="ax-help-text">{empty}</p>;
  }

  return (
    <div className="captainshield-managed-list">
      <Toolbar
        value={query}
        onChange={setQuery}
        placeholder={t('placeholder.search_draft_entries')}
        label={t('label.search')}
        count={String(filtered.length)}
      />
      {slice.length === 0 ? (
        <p className="ax-help-text">No draft entries match “{deferredQuery.trim()}”.</p>
      ) : (
        <ul className="captainshield-chips">
          {slice.map((entry) => (
            <li key={entry}>
              <code>{entry}</code>
              <button type="button" disabled={busy} onClick={() => onRemove(entry)}>
                {removeLabel}
              </button>
            </li>
          ))}
        </ul>
      )}
      <Pagination
        page={safePage}
        pageCount={pageCount}
        onPage={setPage}
        total={filtered.length}
        perPage={LIST_PAGE_SIZE}
      />
    </div>
  );
}


function GeoModePick({ value, onChange }: { value: string; onChange: (v: string) => void }) {
  const t = useT('captainshield');
  const viewOnly = useViewOnly();
  const options = [
    {
      id: 'off',
      title: 'Off',
      help: 'No country filter. Whitelists still apply.',
    },
    {
      id: 'allow',
      title: 'Allow only selected',
      help: 'Block every country except the ones you select below.',
    },
    {
      id: 'deny',
      title: 'Deny selected',
      help: 'Block only the countries you select. All others stay allowed by geo.',
    },
  ] as const;

  return (
    <div className="captainshield-geo-modes" role="radiogroup" aria-label={t('aria-label.country_filter_mode')}>
      {options.map((opt) => (
        <button
          key={opt.id}
          type="button"
          role="radio"
          aria-checked={value === opt.id}
          className={`captainshield-geo-mode${value === opt.id ? ' is-active' : ''}`}
          disabled={viewOnly}
          onClick={() => onChange(opt.id)}
        >
          <strong>{opt.title}</strong>
          <span>{opt.help}</span>
        </button>
      ))}
    </div>
  );
}

const COUNTRY_NAMES: Record<string, string> = {
  AF: 'Afghanistan',
  AL: 'Albania',
  DZ: 'Algeria',
  AR: 'Argentina',
  AU: 'Australia',
  AT: 'Austria',
  BD: 'Bangladesh',
  BE: 'Belgium',
  BR: 'Brazil',
  BG: 'Bulgaria',
  CA: 'Canada',
  CL: 'Chile',
  CN: 'China',
  CO: 'Colombia',
  HR: 'Croatia',
  CZ: 'Czechia',
  DK: 'Denmark',
  EG: 'Egypt',
  EE: 'Estonia',
  FI: 'Finland',
  FR: 'France',
  DE: 'Germany',
  GH: 'Ghana',
  GR: 'Greece',
  HK: 'Hong Kong',
  HU: 'Hungary',
  IN: 'India',
  ID: 'Indonesia',
  IE: 'Ireland',
  IL: 'Israel',
  IT: 'Italy',
  JP: 'Japan',
  KE: 'Kenya',
  KR: 'South Korea',
  MY: 'Malaysia',
  MX: 'Mexico',
  NL: 'Netherlands',
  NZ: 'New Zealand',
  NG: 'Nigeria',
  NO: 'Norway',
  PK: 'Pakistan',
  PE: 'Peru',
  PH: 'Philippines',
  PL: 'Poland',
  PT: 'Portugal',
  RO: 'Romania',
  RU: 'Russia',
  SA: 'Saudi Arabia',
  SG: 'Singapore',
  ZA: 'South Africa',
  ES: 'Spain',
  SE: 'Sweden',
  CH: 'Switzerland',
  TW: 'Taiwan',
  TH: 'Thailand',
  TR: 'Türkiye',
  UA: 'Ukraine',
  AE: 'United Arab Emirates',
  GB: 'United Kingdom',
  US: 'United States',
  VN: 'Vietnam',
};

function countryLabel(code: string): string {
  return COUNTRY_NAMES[code] ?? code;
}

function CountryPick({
  label,
  countries,
  selected,
  onChange,
}: {
  label: string;
  countries: string[];
  selected: string[];
  onChange: (next: string[]) => void;
}) {
  const t = useT('captainshield');
  const viewOnly = useViewOnly();
  const [query, setQuery] = useState('');
  const selectedSet = useMemo(() => new Set(selected), [selected]);
  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    const rows = countries.filter((code) => {
      if (q === '') {
        return true;
      }
      const name = countryLabel(code).toLowerCase();
      return code.toLowerCase().includes(q) || name.includes(q);
    });
    return [...rows].sort((a, b) => countryLabel(a).localeCompare(countryLabel(b)));
  }, [countries, query]);

  function toggle(code: string): void {
    if (selectedSet.has(code)) {
      onChange(selected.filter((c) => c !== code));
    } else {
      onChange([...selected, code]);
    }
  }

  return (
    <div className="captainshield-country-pick">
      <div className="captainshield-country-pick-head">
        <strong>{label}</strong>
        <span>
          {selected.length} selected
          {selected.length > 0 ? (
            <>
              {' · '}
              <button type="button" className="captainshield-linkish" disabled={viewOnly} onClick={() => onChange([])}>
                Clear
              </button>
            </>
          ) : null}
        </span>
      </div>
      {selected.length > 0 ? (
        <div className="captainshield-country-selected" aria-label={t('aria-label.selected_countries')}>
          {selected.map((code) => (
            <button key={code} type="button" disabled={viewOnly} onClick={() => toggle(code)} title={`Remove ${code}`}>
              <span>{countryLabel(code)}</span>
              <code>{code}</code>
            </button>
          ))}
        </div>
      ) : (
        <p className="ax-help-text">None selected yet — search and click countries below.</p>
      )}
      <input
        type="search"
        className="captainshield-country-search"
        value={query}
        onChange={(e) => setQuery(e.target.value)}
        placeholder={t('placeholder.search_by_name_or_code_e_g_india_in')}
        aria-label={`Search ${label}`}
      />
      <div className="captainshield-countries" role="group" aria-label={label}>
        {filtered.map((code) => (
          <button
            key={code}
            type="button"
            className={selectedSet.has(code) ? 'is-active' : undefined}
            onClick={() => toggle(code)}
            aria-pressed={selectedSet.has(code)}
            disabled={viewOnly}
            title={countryLabel(code)}
          >
            <span className="captainshield-country-name">{countryLabel(code)}</span>
            <code className="captainshield-country-code">{code}</code>
          </button>
        ))}
      </div>
      {filtered.length === 0 ? <p className="ax-help-text">No countries match “{query.trim()}”.</p> : null}
    </div>
  );
}
