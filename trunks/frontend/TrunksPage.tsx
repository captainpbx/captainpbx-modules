import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { notifyApplyStateChanged } from '@captaincore/HeaderSyncApply';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, CellSub, CellTitle, EmptyState, Field, Fields, Page, Table, Tabs, Toggle, useToast, usePageLoading } from '@captaincore/ui';
import './trunks.css';

type Row = Record<string, unknown> & {
  id: string;
  name: string;
  host: string;
  direction: string;
  enabled: boolean;
  transport: string;
  secret?: string | null;
};

type Form = Record<string, string | boolean>;
type TrunkView = { kind: 'list' } | { kind: 'new' } | { kind: 'edit'; id: string };

const MODE_TABS = [
  { id: 'express', label: 'Express' },
  { id: 'advanced', label: 'Advanced' },
];

const ADV_TABS = [
  { id: 'proxy', label: 'Proxy' },
  { id: 'auth', label: 'Auth extras' },
  { id: 'registration', label: 'Registration extras' },
  { id: 'callerid', label: 'Caller ID' },
  { id: 'media', label: 'Media' },
  { id: 'identify', label: 'Identify extras' },
  { id: 'nat', label: 'NAT & qualify' },
  { id: 'notes', label: 'Notes' },
];

const EMPTY: Form = {
  name: '',
  direction: 'both',
  enabled: true,
  notes: '',
  host: '',
  port: '5060',
  transport: 'udp',
  outbound_proxy: '',
  outbound_proxy_hide: false,
  auth_mode: 'outbound',
  username: '',
  auth_username: '',
  secret: '',
  realm: '',
  registration: 'send',
  contact_user: '',
  client_uri_user: '',
  server_uri: '',
  expiration: '3600',
  retry_interval: '60',
  max_retries: '10',
  auth_rejection_permanent: false,
  line: true,
  support_path: false,
  from_user: '',
  from_domain: '',
  outbound_cid: '',
  send_rpid: true,
  send_pai: true,
  trust_id_inbound: true,
  trust_id_outbound: false,
  send_connected_line: true,
  callerid_as_received: false,
  codecs: 'ulaw,alaw',
  dtmf_mode: 'rfc4733',
  direct_media: false,
  force_rport: true,
  rewrite_contact: true,
  rtp_symmetric: true,
  media_encryption: 'no',
  media_encryption_optimistic: false,
  max_channels: '0',
  match_hosts: '',
  match_header: '',
  identify_by: 'username',
  did_style: 'as_received',
  qualify_frequency: '60',
  qualify_timeout_ms: '3000',
};

export const routePath = '/trunks';

type LiveUsage = {
  current?: number;
  inbound?: number;
  outbound?: number;
};

type LiveTrunk = LiveUsage & { id?: string };

function currentPath(): string {
  return window.location.pathname.replace(/\/+$/, '') || '/trunks';
}

function parseTrunkPath(path: string): TrunkView {
  const parts = path.replace(/\/+$/, '').split('/').filter(Boolean);
  if (parts[0] !== 'trunks' || parts.length === 1) {
    return { kind: 'list' };
  }
  if (parts[1] === 'new' && parts.length === 2) {
    return { kind: 'new' };
  }
  const id = parts[1] ? decodeURIComponent(parts[1]) : '';
  if (id !== '' && parts.length === 2) {
    return { kind: 'edit', id };
  }
  return { kind: 'list' };
}

function goPath(path: string): void {
  const next = path.startsWith('/') ? path : `/${path}`;
  if (`${window.location.pathname}${window.location.search}` === next) {
    return;
  }
  window.history.pushState(null, '', next);
  window.dispatchEvent(new PopStateEvent('popstate'));
}

function goTrunk(path: string): void {
  goPath(path.replace(/\/+$/, '') || '/trunks');
}

function formFromRow(row: Row): Form {
  return {
    ...EMPTY,
    ...Object.fromEntries(
      Object.entries(row).map(([k, v]) => [k, Array.isArray(v) ? v.join('\n') : ((v ?? '') as string | boolean)]),
    ),
  };
}

export function TrunksPage() {
  const t = useT('trunks');
  const toast = useToast();
  const [path, setPath] = useState(currentPath);
  const [rows, setRows] = useState<Row[]>([]);
  const [form, setForm] = useState<Form>(EMPTY);
  const [mode, setMode] = useState('express');
  const [advTab, setAdvTab] = useState('proxy');
  const [pageError, setPageError] = useState('');
  const [formError, setFormError] = useState('');
  const [usage, setUsage] = useState<{ overall: LiveUsage; byId: Record<string, LiveTrunk> }>({
    overall: {},
    byId: {},
  });
  const [loading, finishLoading] = usePageLoading();
  const view = parseTrunkPath(path);
  const editing = view.kind === 'edit' ? rows.find((row) => row.id === view.id) : null;

  useEffect(() => {
    function onPop(): void {
      setPath(currentPath());
    }
    window.addEventListener('popstate', onPop);
    return () => window.removeEventListener('popstate', onPop);
  }, []);

  async function reload(): Promise<void> {
    try {
      const res = await api('GET', '/api/v1/trunks');
      if (!res.ok) {
        setPageError(t('error.load_failed'));
        return;
      }
      setRows(Array.isArray(res.data.trunks) ? (res.data.trunks as Row[]) : []);
      setPageError('');
      const live = await api('GET', '/api/v1/endpointwatch/trunks/live');
      if (live.ok) {
        const overall = (live.data.overall as LiveUsage | undefined) ?? {};
        const byId: Record<string, LiveTrunk> = {};
        for (const item of Array.isArray(live.data.trunks) ? (live.data.trunks as LiveTrunk[]) : []) {
          if (item.id) {
            byId[item.id] = item;
          }
        }
        setUsage({ overall, byId });
      }
    } finally {
      finishLoading();
    }
  }

  useEffect(() => {
    void reload();
  }, []);

  const editId = view.kind === 'edit' ? view.id : '';

  useEffect(() => {
    setFormError('');
    setMode('express');
    setAdvTab('proxy');
    if (view.kind === 'new') {
      setForm(EMPTY);
    }
  }, [view.kind, editId]);

  useEffect(() => {
    if (view.kind !== 'edit') {
      return;
    }
    const row = rows.find((item) => item.id === view.id);
    if (row) {
      setForm(formFromRow(row));
    }
  }, [view.kind, editId, rows]);

  function set(key: string, value: string | boolean): void {
    setFormError('');
    setForm((old) => ({ ...old, [key]: value }));
  }

  function backToList(): void {
    setFormError('');
    goTrunk('/trunks');
  }

  function saveError(res: { status: number; data: Record<string, unknown> }): string {
    const fields = res.data.fields;
    const codes = (key: string): string[] => {
      if (!fields || typeof fields !== 'object' || Array.isArray(fields)) {
        return [];
      }
      const raw = (fields as Record<string, unknown>)[key];
      return Array.isArray(raw) ? raw.map(String) : [];
    };
    if (codes('name').includes('required')) {
      return t('error.name_required');
    }
    if (codes('host').includes('required')) {
      return t('error.host_required');
    }
    if (codes('username').includes('required')) {
      return t('error.username_required');
    }
    if (codes('secret').includes('required')) {
      return t('error.secret_required');
    }
    if (codes('match_hosts').includes('required_for_ip_auth')) {
      return t('error.match_hosts_required');
    }
    if (codes('match_hosts').includes('format')) {
      return t('error.match_hosts_format');
    }
    if (codes('outbound_proxy').includes('format')) {
      return t('error.outbound_proxy_format');
    }
    return formatApiError(res.data, t('error.save_failed'));
  }

  function text(key: string, label: string, help: string, type = 'text', placeholder = ''): ReactNode {
    return (
      <Field name={key} label={label} help={help}>
        <input type={type} value={String(form[key] ?? '')} placeholder={placeholder} onChange={(e) => set(key, e.target.value)} />
      </Field>
    );
  }

  function select(key: string, label: string, help: string, values: { value: string; label: string }[]): ReactNode {
    return (
      <Field name={key} label={label} help={help}>
        <select value={String(form[key])} onChange={(e) => set(key, e.target.value)}>
          {values.map((v) => (
            <option key={v.value} value={v.value}>
              {v.label}
            </option>
          ))}
        </select>
      </Field>
    );
  }

  function toggle(key: string, label: string, help: string, disabled = false): ReactNode {
    return (
      <Field name={key} label={label} help={help}>
        <Toggle checked={Boolean(form[key])} disabled={disabled} onChange={(next) => set(key, next)} />
      </Field>
    );
  }

  async function save(event: FormEvent): Promise<void> {
    event.preventDefault();
    const payload: Record<string, unknown> = {
      ...form,
      match_hosts: String(form.match_hosts)
        .split(/\r?\n|,/)
        .map((v) => v.trim())
        .filter(Boolean),
    };
    for (const key of ['port', 'expiration', 'retry_interval', 'max_retries', 'max_channels', 'qualify_frequency', 'qualify_timeout_ms']) {
      payload[key] = Number(form[key]);
    }
    if (sendsRegister) {
      payload.line = true;
    }
    const res = await api(view.kind === 'edit' ? 'PATCH' : 'POST', view.kind === 'edit' ? `/api/v1/trunks/${view.id}` : '/api/v1/trunks', payload);
    if (!res.ok) {
      setFormError(saveError(res));
      window.scrollTo({ top: 0, behavior: 'smooth' });
      return;
    }
    toast.success(view.kind === 'edit' ? t('toast.trunk_updated') : t('toast.trunk_created'));
    notifyApplyStateChanged();
    goTrunk('/trunks');
    await reload();
  }

  async function reveal(): Promise<void> {
    if (view.kind !== 'edit') {
      return;
    }
    const res = await api('GET', `/api/v1/trunks/${view.id}?reveal=1`);
    const row = res.data.trunk as Row | undefined;
    if (res.ok && row) {
      set('secret', String(row.secret ?? ''));
    }
  }

  async function rotate(): Promise<void> {
    if (view.kind !== 'edit') {
      return;
    }
    const res = await api('POST', `/api/v1/trunks/${view.id}/secret`, {});
    if (res.ok) {
      set('secret', String(res.data.secret ?? ''));
      toast.success(t('toast.trunk_secret_rotated'));
      notifyApplyStateChanged();
      return;
    }
    setFormError(formatApiError(res.data, t('error.save_failed')));
  }

  async function remove(row: Row): Promise<void> {
    if (!window.confirm(`Delete trunk ${row.name}?`)) {
      return;
    }
    const res = await api('DELETE', `/api/v1/trunks/${row.id}`, {});
    if (res.ok) {
      toast.success(t('toast.trunk_deleted'));
      notifyApplyStateChanged();
      await reload();
      return;
    }
    toast.error(formatApiError(res.data, t('error.delete_failed')));
  }

  const ipAuth = String(form.auth_mode) === 'none';
  const sendsRegister =
    String(form.registration) === 'send' ||
    (String(form.registration) !== 'receive' && ['outbound', 'both'].includes(String(form.auth_mode)));
  const missingTrunk = view.kind === 'edit' && !loading && rows.length > 0 && !editing;

  if (view.kind === 'new' || view.kind === 'edit') {
    return (
      <Page
        title={view.kind === 'new' ? t('editor.new_title') : editing?.name ? t('editor.edit_title', { name: editing.name }) : t('editor.edit_fallback')}
        lede={view.kind === 'new' ? t('editor.new_lede') : t('editor.edit_lede')}
        loading={loading}
        actions={
          <Button type="button" variant="secondary" viewOk onClick={backToList}>
            {t('action.back')}
          </Button>
        }
      >
        {formError ? <Alert tone="danger">{formError}</Alert> : null}
        {missingTrunk ? (
          <Alert tone="danger">{t('error.trunk_missing')}</Alert>
        ) : (
          <div className="trunks-editor">
            <form onSubmit={(event) => void save(event)} className="trunks-form">
              <Tabs tabs={MODE_TABS} current={mode} onChange={setMode} />

              {mode === 'express' ? (
                <>
                  <p className="trunks-lede">{t('editor.express_hint')}</p>
                  <Fields compact>
                    {text('name', 'Name', 'Label shown in the trunks list and when picking this trunk on outbound routes.')}
                    {select('direction', 'Direction', 'Both allows inbound and outbound. Use inbound-only or outbound-only to restrict the peer.', [
                      { value: 'both', label: 'Both' },
                      { value: 'inbound', label: 'Inbound only' },
                      { value: 'outbound', label: 'Outbound only' },
                    ])}
                    {toggle('enabled', 'Status', 'Disabled trunks are not compiled into Asterisk until you enable them again.')}
                    {text('host', 'SIP server', 'Provider hostname or IP from their trunk documentation.', 'text', 'sip.provider.example.com')}
                    {text('port', 'Port', 'Usually 5060 for UDP/TCP or 5061 for TLS.', 'number')}
                    {select('transport', 'Transport', 'Must match what the carrier accepts on this trunk.', [
                      { value: 'udp', label: 'UDP' },
                      { value: 'tcp', label: 'TCP' },
                      { value: 'tls', label: 'TLS' },
                    ])}
                    <Field name="auth_mode" label="Authentication" help="Outbound = we authenticate to them. None = IP authentication (you must list their IPs under Identify).">
                      <select
                        value={String(form.auth_mode)}
                        onChange={(e) => {
                          const value = e.target.value;
                          setFormError('');
                          setForm((old) => {
                            const registration = value === 'none' ? 'none' : old.registration === 'none' ? 'send' : old.registration;
                            return {
                              ...old,
                              auth_mode: value,
                              registration,
                              line: registration === 'send' || ['outbound', 'both'].includes(value) ? true : old.line,
                              identify_by: value === 'none' ? 'ip' : old.identify_by === 'ip' ? 'username' : old.identify_by,
                            };
                          });
                        }}
                      >
                        <option value="outbound">Outbound (username / secret)</option>
                        <option value="none">None (IP auth)</option>
                        <option value="inbound">Inbound</option>
                        <option value="both">Both directions</option>
                      </select>
                    </Field>
                    {!ipAuth ? (
                      <>
                        {text('username', 'SIP username', 'Account or trunk username from the carrier.')}
                        <Field name="secret" label={t('label.secret')} help={t('help.sip_password_stored_encrypted_never_shown_in_the')}>
                          <input
                            type="password"
                            value={String(form.secret)}
                            onChange={(e) => set('secret', e.target.value)}
                            autoComplete="new-password"
                          />
                        </Field>
                      </>
                    ) : null}
                    <Field
                      name="registration"
                      label="Registration"
                      help="Send = this system registers to the provider. Provider registers to us = the provider or a gateway signs in here with this trunk's username and password. None = fixed IP peer (typical for IP auth)."
                    >
                      <select
                        value={String(form.registration)}
                        onChange={(e) => {
                          const value = e.target.value;
                          setFormError('');
                          setForm((old) => ({
                            ...old,
                            registration: value,
                            line: value === 'send' ? true : old.line,
                          }));
                        }}
                      >
                        <option value="none">None</option>
                        <option value="send">Send REGISTER</option>
                        <option value="receive">Provider registers to us</option>
                      </select>
                    </Field>
                    {ipAuth || String(form.identify_by) === 'ip' ? (
                      <Field
                        name="match_hosts"
                        label={t('label.provider_ips_cidrs')}
                        help={t('help.required_for_ip_auth_one_ip_or_cidr_per_line_so_')}
                      >
                        <textarea
                          rows={4}
                          value={String(form.match_hosts)}
                          onChange={(e) => set('match_hosts', e.target.value)}
                          placeholder={'203.0.113.10\n198.51.100.0/24'}
                        />
                      </Field>
                    ) : null}
                  </Fields>
                </>
              ) : (
                <>
                  <p className="trunks-lede">{t('editor.advanced_hint')}</p>
                  <Tabs tabs={ADV_TABS} current={advTab} onChange={setAdvTab} />
                  {advTab === 'proxy' ? (
                    <Fields compact>
                      {text(
                        'outbound_proxy',
                        'Outbound proxy',
                        'Optional SBC host or SIP URI. A bare IP is stored as sip:…. Outbound INVITEs are sent to this hop with the dialed number in the Request-URI. Leave empty if you dial the SIP server directly.',
                        'text',
                        'sip:sbc.example.com:5060',
                      )}
                      {toggle('outbound_proxy_hide', 'Hide proxy in URI', 'Stored on the trunk. PJSIP config cannot carry URI parameters, so this is not written to Asterisk.')}
                    </Fields>
                  ) : null}
                  {advTab === 'auth' ? (
                    <Fields compact>
                      {text('auth_username', 'Digest username', 'Leave blank to use SIP username. Set only if the carrier gives a different digest user.')}
                      {text('realm', 'Realm', 'Optional digest realm when the provider requires a specific value.')}
                      {view.kind === 'edit' ? (
                        <Field name="secret_tools" label={t('label.secret_tools')} help={t('help.reveal_the_stored_secret_or_rotate_to_a_new_rand')}>
                          <div className="trunks-secret">
                            <input type="password" value={String(form.secret)} readOnly placeholder={t('placeholder.use_reveal_or_rotate')} />
                            <Button type="button" variant="secondary" onClick={() => void reveal()}>
                              Reveal
                            </Button>
                            <Button type="button" variant="secondary" onClick={() => void rotate()}>
                              Rotate
                            </Button>
                          </div>
                        </Field>
                      ) : (
                        <Alert tone="info">{t('editor.secret_after_create')}</Alert>
                      )}
                    </Fields>
                  ) : null}
                  {advTab === 'registration' ? (
                    <Fields compact>
                      {text('contact_user', 'Contact user', 'Optional Contact user (some carriers want your DID here).')}
                      {text('client_uri_user', 'Client URI user', 'Override for client_uri user part; defaults to SIP username.')}
                      {text('server_uri', 'Server URI', 'Override registration server_uri; defaults to sip:host:port.')}
                      {text('expiration', 'Expiration (seconds)', 'REGISTER refresh interval requested from the provider.', 'number')}
                      {text('retry_interval', 'Retry interval (seconds)', 'Wait time between failed registration attempts.', 'number')}
                      {text('max_retries', 'Max retries', 'How many times to retry registration before giving up.', 'number')}
                      {toggle('auth_rejection_permanent', 'Permanent auth rejection', 'Treat auth failures as permanent (stop retrying until edited).')}
                      <Field
                        name="line"
                        label="Line support"
                        help={sendsRegister ? t('help.line_required_for_register') : t('help.line_optional')}
                      >
                        <Toggle
                          checked={sendsRegister || Boolean(form.line)}
                          disabled={sendsRegister}
                          onChange={(next) => set('line', next)}
                        />
                      </Field>
                      {toggle('support_path', 'SIP Path', 'Advertise and honor SIP Path headers.')}
                    </Fields>
                  ) : null}
                  {advTab === 'callerid' ? (
                    <Fields compact>
                      {text('from_user', 'From user', 'Force SIP From user when the carrier requires a specific value.')}
                      {text('from_domain', 'From domain', 'Force SIP From domain (often the provider hostname).')}
                      {text('outbound_cid', 'Default outbound CID', 'Used when an outbound route chooses “trunk default” caller ID.')}
                      {toggle('send_rpid', 'Send RPID', 'Send Remote-Party-ID for outbound caller ID.')}
                      {toggle('send_pai', 'Send PAI', 'Send P-Asserted-Identity for outbound caller ID (preferred by many carriers).')}
                      {toggle('trust_id_inbound', 'Trust inbound identity', 'Trust PAI/RPID from the provider on inbound calls.')}
                      {toggle('trust_id_outbound', 'Trust outbound identity', 'Trust identity headers we send outbound (rarely needed).')}
                      {toggle('send_connected_line', 'Send connected line', 'Update connected-line identity during the call when supported.')}
                      {toggle('callerid_as_received', 'Caller ID as received', 'Pass through inbound caller ID presentation without rewriting.')}
                    </Fields>
                  ) : null}
                  {advTab === 'media' ? (
                    <Fields compact>
                      {text('codecs', 'Codecs', 'Comma-separated allow list. Keep short for best interop (e.g. ulaw,alaw).')}
                      {select('dtmf_mode', 'DTMF', 'How keypad tones are sent. rfc4733 is recommended for IVR and queues.', [
                        { value: 'rfc4733', label: 'RFC 4733' },
                        { value: 'inband', label: 'Inband' },
                        { value: 'info', label: 'SIP INFO' },
                        { value: 'auto', label: 'Auto' },
                      ])}
                      {select('media_encryption', 'Media encryption', 'SDES encrypts RTP when the carrier supports it. Leave off unless required.', [
                        { value: 'no', label: 'None' },
                        { value: 'sdes', label: 'SDES' },
                      ])}
                      {text('max_channels', 'Max channels', '0 = unlimited on this trunk (tenant call caps still apply).', 'number')}
                      {toggle('direct_media', 'Direct media', 'Off (recommended) keeps RTP through the PBX for NAT and recording.')}
                      {toggle('rtp_symmetric', 'Symmetric RTP', 'Prefer the RTP address seen in packets (helpful behind NAT).')}
                      {toggle('media_encryption_optimistic', 'Optimistic encryption', 'Offer encryption without requiring it end-to-end.')}
                    </Fields>
                  ) : null}
                  {advTab === 'identify' ? (
                    <Fields compact>
                      {text('match_header', 'Header match', 'Optional SIP header match when the carrier cannot be identified by IP alone. Provider IPs stay on Express.')}
                      {select('identify_by', 'Identify by', 'How Asterisk matches inbound requests to this trunk endpoint.', [
                        { value: 'ip', label: 'IP' },
                        { value: 'username', label: 'Username' },
                        { value: 'auth_username', label: 'Auth username' },
                        { value: 'header', label: 'Header' },
                      ])}
                      {select('did_style', 'DID style', 'How called numbers from this trunk are normalized before inbound matching.', [
                        { value: 'as_received', label: 'As received' },
                        { value: 'e164', label: 'E.164' },
                        { value: 'national', label: 'National' },
                      ])}
                    </Fields>
                  ) : null}
                  {advTab === 'nat' ? (
                    <Fields compact>
                      {toggle('force_rport', 'Force rport', 'Force symmetric signaling response port (usual default behind NAT).')}
                      {toggle('rewrite_contact', 'Rewrite contact', 'Rewrite Contact to the source address. Often on behind NAT; some IP trunks need it off.')}
                      {text('qualify_frequency', 'Qualify frequency (seconds)', 'OPTIONS ping interval. 0 disables qualify.', 'number')}
                      {text('qualify_timeout_ms', 'Qualify timeout (ms)', 'How long to wait for an OPTIONS reply before marking the trunk unreachable.', 'number')}
                    </Fields>
                  ) : null}
                  {advTab === 'notes' ? (
                    <Fields>
                      <Field name="notes" label={t('label.notes')} help={t('help.internal_memo_for_operators_not_sent_to_the_carr')}>
                        <textarea rows={6} value={String(form.notes)} onChange={(e) => set('notes', e.target.value)} />
                      </Field>
                    </Fields>
                  ) : null}
                </>
              )}

              <div className="trunks-foot">
                {formError ? <Alert tone="danger">{formError}</Alert> : null}
                <div className="trunks-foot-actions">
                  <Button type="button" variant="secondary" viewOk onClick={backToList}>
                    {t('action.cancel')}
                  </Button>
                  <Button type="submit" variant="primary">
                    {t('action.save_trunk')}
                  </Button>
                </div>
              </div>
            </form>
          </div>
        )}
      </Page>
    );
  }

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={loading}
      actions={
        <Button variant="primary" onClick={() => goTrunk('/trunks/new')}>
          {t('action.add_trunk')}
        </Button>
      }
    >
      {pageError ? <Alert tone="danger">{pageError}</Alert> : null}
      {rows.length === 0 ? (
        <EmptyState
          title={t('page.title_2')}
          action={
            <Button variant="primary" onClick={() => goTrunk('/trunks/new')}>
              {t('action.add_trunk')}
            </Button>
          }
        >
          {t('page.empty')}
        </EmptyState>
      ) : (
        <div className="trunks-card">
          <div className="trunks-usage" aria-label={t('usage.on_a_call')}>
            <div>
              <span>{t('usage.on_a_call')}</span>
              <strong>{usage.overall.current ?? 0}</strong>
            </div>
            <div>
              <span>{t('usage.in')}</span>
              <strong>{usage.overall.inbound ?? 0}</strong>
            </div>
            <div>
              <span>{t('usage.out')}</span>
              <strong>{usage.overall.outbound ?? 0}</strong>
            </div>
            <button type="button" className="trunks-usage-link" onClick={() => goPath('/endpointwatch?tab=trunks')}>
              {t('usage.see_history')}
            </button>
          </div>
          <Table>
            <thead>
              <tr>
                <th>Name</th>
                <th>Server</th>
                <th>Direction</th>
                <th>Status</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {rows.map((row) => (
                <tr key={row.id}>
                  <td>
                    <CellTitle>{row.name}</CellTitle>
                    <CellSub>
                      {String(row.auth_mode ?? '')} · {String(row.registration ?? 'none')}
                    </CellSub>
                  </td>
                  <td>
                    <CellTitle>
                      {row.host}:{String(row.port)}
                    </CellTitle>
                    <CellSub>{row.transport}</CellSub>
                  </td>
                  <td>{row.direction}</td>
                  <td>
                    <Badge tone={row.enabled ? 'ok' : 'muted'}>{row.enabled ? 'Enabled' : 'Disabled'}</Badge>
                  </td>
                  <td className="trunks-actions">
                    <span className="trunks-usage-cell">
                      {usage.byId[row.id]?.current ?? 0} {t('usage.on_a_call_short')}
                    </span>
                    <button
                      type="button"
                      className="trunks-usage-link"
                      onClick={() => goPath(`/endpointwatch?tab=trunks&trunk=${encodeURIComponent(row.id)}`)}
                    >
                      {t('usage.history')}
                    </button>
                    <Button variant="secondary" viewOk onClick={() => goTrunk(`/trunks/${row.id}`)}>
                      {t('action.edit')}
                    </Button>
                    <Button variant="danger" onClick={() => void remove(row)}>
                      {t('action.delete')}
                    </Button>
                  </td>
                </tr>
              ))}
            </tbody>
          </Table>
        </div>
      )}
    </Page>
  );
}
