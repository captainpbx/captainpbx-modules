import { useEffect, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { useI18n, useT } from '@captaincore/i18n';
import { Alert, Button, Field, Fields, Page, Panel, Tabs, Toggle, usePageLoading, useToast } from '@captaincore/ui';
import './captainsystem.css';

export const routePath = '/captain-system';

const TIMEZONES = [
  'UTC',
  'America/New_York',
  'America/Chicago',
  'America/Denver',
  'America/Los_Angeles',
  'Europe/London',
  'Europe/Berlin',
  'Europe/Paris',
  'Asia/Kolkata',
  'Asia/Dubai',
  'Asia/Singapore',
  'Australia/Sydney',
];

const TABS = [
  { id: 'locale', labelKey: 'tab.locale' },
  { id: 'network', labelKey: 'tab.network' },
  { id: 'email', labelKey: 'tab.email' },
] as const;

function isLocalMailHost(host: string): boolean {
  const h = host.trim().toLowerCase();
  return h === '' || h === '127.0.0.1' || h === 'localhost' || h === '::1';
}

type MailConfig = {
  enabled?: boolean;
  host?: string;
  port?: number;
  encryption?: string;
  from_address?: string;
  from_name?: string;
  username?: string;
  password_set?: boolean;
  source?: string;
};

type Locale = {
  timezone?: string;
  language?: string;
  os_timezone?: string | null;
  mail?: MailConfig;
  timezone_apply?: { queued?: boolean; applied?: boolean; message?: string };
};

type Nic = {
  name?: string;
  mac?: string;
  link?: string;
  ipv4?: string[];
  ipv6?: string[];
  method?: string;
};

type DesiredNic = {
  name?: string;
  method?: string;
  address?: string;
  prefix?: number;
  gateway?: string;
  dns?: string[];
  search?: string;
};

type NetworkState = {
  hostname?: string;
  interfaces?: Nic[];
  dns?: string[];
  search?: string;
  desired?: { hostname?: string; interfaces?: DesiredNic[] };
  apply?: { applied?: boolean; message?: string };
  hostname_apply?: { applied?: boolean; message?: string };
};

export function CaptainSystemPage() {
  const toast = useToast();
  const t = useT('captainsystem');
  const i18n = useI18n();
  const [tab, setTab] = useState<string>('locale');
  const [timezone, setTimezone] = useState('UTC');
  const [language, setLanguage] = useState('en');
  const [osTimezone, setOsTimezone] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [mailSaving, setMailSaving] = useState(false);
  const [testing, setTesting] = useState(false);
  const [loading, finishLoading] = usePageLoading();

  const [mailEnabled, setMailEnabled] = useState(true);
  const [mailHost, setMailHost] = useState('127.0.0.1');
  const [mailPort, setMailPort] = useState(25);
  const [mailEncryption, setMailEncryption] = useState('none');
  const [mailFrom, setMailFrom] = useState('noreply@captainpbx.local');
  const [mailFromName, setMailFromName] = useState('CaptainPBX');
  const [mailUser, setMailUser] = useState('');
  const [mailPassword, setMailPassword] = useState('');
  const [mailPasswordSet, setMailPasswordSet] = useState(false);
  const [mailSource, setMailSource] = useState('env');
  const [testTo, setTestTo] = useState('');

  const [nics, setNics] = useState<Nic[]>([]);
  const [selectedNic, setSelectedNic] = useState('');
  const [netHostname, setNetHostname] = useState('');
  const [netMethod, setNetMethod] = useState<'dhcp' | 'static'>('dhcp');
  const [netAddress, setNetAddress] = useState('');
  const [netPrefix, setNetPrefix] = useState(24);
  const [netGateway, setNetGateway] = useState('');
  const [netDns, setNetDns] = useState('1.1.1.1');
  const [netSearch, setNetSearch] = useState('');
  const [netSaving, setNetSaving] = useState(false);

  function applyMail(mail: MailConfig | undefined): void {
    if (!mail) {
      return;
    }
    setMailEnabled(Boolean(mail.enabled));
    setMailHost(mail.host ?? '127.0.0.1');
    setMailPort(typeof mail.port === 'number' ? mail.port : 25);
    setMailEncryption(mail.encryption ?? 'none');
    setMailFrom(mail.from_address ?? 'noreply@captainpbx.local');
    setMailFromName(mail.from_name ?? '');
    setMailUser(mail.username ?? '');
    setMailPasswordSet(Boolean(mail.password_set));
    setMailSource(mail.source ?? 'env');
    setMailPassword('');
  }

  useEffect(() => {
    void (async () => {
      try {
        const res = await api('GET', '/api/v1/captainsystem');
        const s = res.data.captainsystem as Locale | undefined;
        if (!s) {
          return;
        }
        if (s.timezone) {
          setTimezone(s.timezone);
        }
        if (s.language) {
          setLanguage(s.language);
        }
        setOsTimezone(typeof s.os_timezone === 'string' ? s.os_timezone : null);
        applyMail(s.mail);
        const net = await api('GET', '/api/v1/captainsystem/network');
        applyNetwork(net.data.network as NetworkState | undefined);
      } finally {
        finishLoading();
      }
    })();
  }, [finishLoading]);

  function applyNetwork(network: NetworkState | undefined): void {
    if (!network) {
      return;
    }
    const list = Array.isArray(network.interfaces) ? network.interfaces : [];
    setNics(list);
    const desiredIfaces = network.desired?.interfaces ?? [];
    const current =
      list.find((row) => row.name === selectedNic)?.name ||
      list[0]?.name ||
      desiredIfaces[0]?.name ||
      '';
    if (current) {
      setSelectedNic(current);
    }
    const desired = desiredIfaces.find((row) => row.name === current) ?? desiredIfaces[0];
    const live = list.find((row) => row.name === current);
    const method = (desired?.method || live?.method || 'dhcp') === 'static' ? 'static' : 'dhcp';
    setNetMethod(method);
    const liveAddr = (live?.ipv4?.[0] || '').split('/')[0] || '';
    const livePrefix = Number((live?.ipv4?.[0] || '').split('/')[1] || 24);
    setNetAddress(desired?.address || liveAddr);
    setNetPrefix(typeof desired?.prefix === 'number' ? desired.prefix : livePrefix || 24);
    setNetGateway(desired?.gateway || '');
    setNetDns((desired?.dns && desired.dns.length > 0 ? desired.dns : network.dns || []).join(' ') || '1.1.1.1');
    setNetSearch(desired?.search || network.search || '');
    setNetHostname(network.desired?.hostname || network.hostname || '');
  }

  function selectNic(name: string): void {
    setSelectedNic(name);
    const live = nics.find((row: Nic) => row.name === name);
    const method = (live?.method || 'dhcp') === 'static' ? 'static' : 'dhcp';
    setNetMethod(method);
    const liveAddr = (live?.ipv4?.[0] || '').split('/')[0] || '';
    const livePrefix = Number((live?.ipv4?.[0] || '').split('/')[1] || 24);
    setNetAddress(liveAddr);
    setNetPrefix(livePrefix || 24);
  }

  async function onSaveNetwork(event: FormEvent): Promise<void> {
    event.preventDefault();
    if (!selectedNic) {
      toast.error(t('toast.no_ethernet_interface_is_available'));
      return;
    }
    setNetSaving(true);
    const body: Record<string, unknown> = {
      iface: selectedNic,
      method: netMethod,
      hostname: netHostname.trim(),
    };
    if (netMethod === 'static') {
      if (!netGateway.trim()) {
        toast.error(t('toast.gateway_is_required_for_static_ipv4'));
        setNetSaving(false);
        return;
      }
      body.address = netAddress.trim();
      body.prefix = netPrefix;
      body.gateway = netGateway.trim();
      body.dns = netDns
        .split(/[\s,]+/)
        .map((part: string) => part.trim())
        .filter(Boolean);
      body.search = netSearch.trim();
    }
    const res = await api('PUT', '/api/v1/captainsystem/network', body);
    setNetSaving(false);
    if (!res.ok) {
      const msg =
        typeof res.data.message === 'string'
          ? res.data.message
          : typeof res.data.error === 'string'
            ? res.data.error
            : t('toast.networkFailed');
      toast.error(msg);
      return;
    }
    const network = res.data.network as NetworkState | undefined;
    applyNetwork(network);
    const apply = network?.apply;
    const hostApply = network?.hostname_apply;
    if (apply?.applied === false && apply.message) {
      toast.error(apply.message);
      return;
    }
    if (hostApply?.applied === false && hostApply.message && netHostname.trim() !== '') {
      toast.error(hostApply.message);
      return;
    }
    toast.success(apply?.message || t('toast.networkApplied'));
  }

  async function onSaveLocale(event: FormEvent): Promise<void> {
    event.preventDefault();
    setSaving(true);
    const res = await api('PUT', '/api/v1/captainsystem', { timezone, language });
    setSaving(false);
    if (!res.ok) {
      toast.error(t('toast.localeFailed'));
      return;
    }
    const s = res.data.captainsystem as Locale | undefined;
    if (s?.os_timezone) {
      setOsTimezone(s.os_timezone);
    }
    const apply = s?.timezone_apply;
    if (apply?.applied) {
      toast.success(t('toast.localeSaved', { timezone }));
      window.location.reload();
      return;
    }
    if (apply && apply.applied === false && apply.message) {
      toast.error(apply.message);
      return;
    }
    toast.success(t('toast.localeSavedSimple'));
    window.location.reload();
  }

  async function onSaveMail(event: FormEvent): Promise<void> {
    event.preventDefault();
    setMailSaving(true);
    const body: Record<string, unknown> = {
      enabled: mailEnabled,
      host: mailHost.trim(),
      port: mailPort,
      encryption: mailEncryption,
      from_address: mailFrom.trim(),
      from_name: mailFromName.trim(),
      username: mailUser.trim(),
    };
    if (mailPassword.trim() !== '') {
      body.password = mailPassword.trim();
    }
    const res = await api('PUT', '/api/v1/captainsystem/mail', body);
    setMailSaving(false);
    if (!res.ok) {
      const msg =
        typeof res.data.message === 'string'
          ? res.data.message
          : typeof res.data.error === 'string'
            ? res.data.error
            : t('toast.smtpFailed');
      toast.error(msg);
      return;
    }
    applyMail(res.data.mail as MailConfig);
    toast.success(t('toast.smtp_settings_saved'));
  }

  async function onTestMail(event: FormEvent): Promise<void> {
    event.preventDefault();
    const to = testTo.trim();
    if (!to) {
      toast.error(t('toast.enter_a_recipient_address_for_the_test_email'));
      return;
    }
    setTesting(true);
    const res = await api('POST', '/api/v1/captainsystem/mail/test', { to });
    setTesting(false);
    if (!res.ok) {
      const msg =
        typeof res.data.message === 'string'
          ? res.data.message
          : typeof res.data.error === 'string'
            ? res.data.error
            : t('toast.testMailFailed');
      toast.error(msg);
      return;
    }
    const result = res.data.result as { message?: string } | undefined;
    toast.success(result?.message ?? t('toast.testMailSent'));
  }

  const timezoneOptions = TIMEZONES.includes(timezone) ? TIMEZONES : [...TIMEZONES, timezone];
  const languageOptions = [
    ...i18n.locales.map((row) => ({
      value: row.id,
      label: row.native !== '' && row.native !== row.id ? `${row.native} (${row.id})` : row.id,
    })),
  ];
  if (language !== '' && !languageOptions.some((row) => row.value === language)) {
    languageOptions.push({ value: language, label: language });
  }
  const tabs = TABS.map((row) => ({ id: row.id, label: t(row.labelKey) }));

  return (
    <Page
      className="captainsystem-shell"
      title={t('page.title')}
      lede={t('page.lede')}
      loading={loading}
    >
      <Tabs tabs={tabs} current={tab} onChange={setTab} />

      {tab === 'locale' ? (
        <Panel title={t('page.title_2')}>
          <form onSubmit={(e) => void onSaveLocale(e)}>
            <Fields>
              <Field
                name="timezone"
                label={t('label.timezone')}
                help={t('help.iana_timezone_for_the_appliance_and_every_tenant')}
              >
                <select value={timezone} onChange={(e) => setTimezone(e.target.value)}>
                  {timezoneOptions.map((tz) => (
                    <option key={tz} value={tz}>
                      {tz}
                    </option>
                  ))}
                </select>
              </Field>
              <Field
                name="language"
                label={t('label.language')}
                help={t('language.help')}
              >
                <select value={language} onChange={(e) => setLanguage(e.target.value)}>
                  {languageOptions.map((lang) => (
                    <option key={lang.value} value={lang.value}>
                      {lang.label}
                    </option>
                  ))}
                </select>
              </Field>
            </Fields>
            {osTimezone ? (
              <p className="ax-help-text">{t('osTimezone', { tz: osTimezone })}</p>
            ) : null}
            <div className="ax-actions">
              <Button type="submit" variant="primary" disabled={saving}>{t('action.save_locale')}</Button>
            </div>
          </form>
        </Panel>
      ) : null}

      {tab === 'network' ? (
        <Panel title={t('page.title_3')}>
          <p className="ax-help-text">
            IPv4 on ethernet interfaces uses Debian ifupdown. PHP never writes <code>/etc/network</code>;
            the system agent applies DHCP or static and rolls back if the interface gets no address.
          </p>
          <Alert tone="warning">
            Applying a new address can drop this browser session. If that happens, open the new IP from
            the VM console (<code>ip addr</code>) or recover with{' '}
            <code>captain-system-agent --apply-desired</code>.
          </Alert>
          {nics.length === 0 ? (
            <p className="ax-help-text">No ethernet interfaces reported.</p>
          ) : (
            <div className="captainsystem-nic-list">
              {nics.map((nic: Nic) => {
                const name = nic.name || '';
                return (
                  <button
                    key={name}
                    type="button"
                    className="captainsystem-nic"
                    data-active={selectedNic === name ? 'true' : 'false'}
                    onClick={() => selectNic(name)}
                  >
                    <span>
                      <span className="captainsystem-nic-name">{name}</span>
                      <span className="captainsystem-nic-meta">
                        {' '}
                        {nic.link || 'unknown'} · {(nic.ipv4 && nic.ipv4[0]) || 'no IPv4'} · {nic.method || 'dhcp'}
                      </span>
                    </span>
                    <span className="captainsystem-nic-meta">{nic.mac || ''}</span>
                  </button>
                );
              })}
            </div>
          )}
          <form onSubmit={(e) => void onSaveNetwork(e)}>
            <Fields>
              <Field name="hostname" label={t('label.hostname')} help={t('help.short_name_or_fqdn_applied_with_hostnamectl_and_')}>
                <input value={netHostname} onChange={(e) => setNetHostname(e.target.value)} placeholder={t('placeholder.captain')} />
              </Field>
              <Field
                name="method"
                label={t('label.ipv4_method')}
                help={selectedNic ? `Configuration for ${selectedNic}.` : 'Select an interface.'}
              >
                <select
                  value={netMethod}
                  onChange={(e) => setNetMethod(e.target.value === 'static' ? 'static' : 'dhcp')}
                >
                  <option value="dhcp">DHCP</option>
                  <option value="static">Static</option>
                </select>
              </Field>
              {netMethod === 'static' ? (
                <>
                  <Field name="address" label={t('label.address')}>
                    <input value={netAddress} onChange={(e) => setNetAddress(e.target.value)} placeholder="192.168.1.10" />
                  </Field>
                  <Field name="prefix" label={t('label.prefix_length')} help={t('help.cidr_prefix_usually_24')}>
                    <input
                      type="number"
                      min={1}
                      max={32}
                      value={netPrefix}
                      onChange={(e) => setNetPrefix(Number(e.target.value) || 24)}
                    />
                  </Field>
                  <Field name="gateway" label={t('label.gateway')} help={t('help.required_default_route_must_be_on_the_same_subne')}>
                    <input
                      value={netGateway}
                      onChange={(e) => setNetGateway(e.target.value)}
                      placeholder="192.168.1.1"
                      required
                    />
                  </Field>
                  <Field name="dns" label={t('label.dns_servers')} help={t('help.one_to_three_ipv4_addresses_space_separated')}>
                    <input value={netDns} onChange={(e) => setNetDns(e.target.value)} placeholder="1.1.1.1 8.8.8.8" />
                  </Field>
                  <Field name="search" label={t('label.search_domain')} help={t('help.optional')}>
                    <input value={netSearch} onChange={(e) => setNetSearch(e.target.value)} placeholder={t('placeholder.local')} />
                  </Field>
                </>
              ) : (
                <p className="ax-help-text">
                  DHCP leaves resolvers to dhclient. The current lease is shown on the selected interface.
                </p>
              )}
            </Fields>
            <div className="ax-actions">
              <Button type="submit" variant="primary" disabled={netSaving || !selectedNic}>{t('action.apply_network')}</Button>
            </div>
          </form>
        </Panel>
      ) : null}

      {tab === 'email' ? (
        <>
          <Panel title={t('page.title_4')}>
            <p className="ax-help-text">
              Used for alerts, notifications, and later voicemail-to-email. The appliance ships a
              local mailer on <code>127.0.0.1:25</code> for on-box delivery. Public internet inboxes
              will not accept mail sent directly from this IP — save your provider SMTP relay
              (host, port 587 STARTTLS or 465 TLS, username, password, and a From address that
              provider allows), then send a test.
            </p>
            <p className="ax-help-text">
              Active source: {mailSource === 'database' ? 'saved in database' : 'appliance defaults (on-the-fly)'}
              {mailPasswordSet ? ' · password stored' : ''}
            </p>
            <form onSubmit={(e) => void onSaveMail(e)}>
              <Fields>
                <Field
                  name="mail_enabled"
                  label={t('label.outbound_email')}
                  help={t('help.when_disabled_captain_will_not_send_smtp_mail_voic')}
                >
                  <Toggle checked={mailEnabled} onChange={setMailEnabled} />
                </Field>
                <Field name="mail_host" label={t('label.smtp_host')} help={t('help.use_127_0_0_1_for_the_local_postfix_service')}>
                  <input
                    value={mailHost}
                    placeholder="smtp.example.com"
                    onChange={(e) => {
                      const next = e.target.value;
                      const wasLocal = isLocalMailHost(mailHost);
                      const nowLocal = isLocalMailHost(next);
                      setMailHost(next);
                      if (wasLocal && !nowLocal) {
                        if (mailPort === 25) {
                          setMailPort(587);
                        }
                        if (mailEncryption === 'none') {
                          setMailEncryption('starttls');
                        }
                      }
                      if (!wasLocal && nowLocal) {
                        setMailPort(25);
                        setMailEncryption('none');
                      }
                    }}
                  />
                </Field>
                <Field name="mail_port" label={t('label.port')}>
                  <input
                    type="number"
                    min={1}
                    max={65535}
                    value={mailPort}
                    onChange={(e) => setMailPort(Number(e.target.value) || 25)}
                  />
                </Field>
                <Field
                  name="mail_encryption"
                  label={t('label.encryption')}
                  help={t('help.none_for_local_postfix_starttls_for_port_587_tls')}
                >
                  <select value={mailEncryption} onChange={(e) => setMailEncryption(e.target.value)}>
                    <option value="none">None</option>
                    <option value="starttls">STARTTLS</option>
                    <option value="tls">TLS (SMTPS)</option>
                  </select>
                </Field>
                <Field name="mail_from" label={t('label.from_address')} help={t('help.from_address_provider')}>
                  <input
                    type="email"
                    value={mailFrom}
                    onChange={(e) => setMailFrom(e.target.value)}
                    placeholder="you@your-domain.com"
                  />
                </Field>
                <Field name="mail_from_name" label={t('label.from_name')} help={t('help.optional_display_name')}>
                  <input value={mailFromName} onChange={(e) => setMailFromName(e.target.value)} />
                </Field>
                <Field name="mail_user" label={t('label.username')} help={t('help.username_relay')}>
                  <input
                    autoComplete="off"
                    value={mailUser}
                    onChange={(e) => setMailUser(e.target.value)}
                  />
                </Field>
                <Field
                  name="mail_password"
                  label={t('label.password')}
                  help={
                    mailPasswordSet
                      ? 'Leave blank to keep the stored password.'
                      : 'Optional. Stored encrypted on the appliance.'
                  }
                >
                  <input
                    type="password"
                    autoComplete="new-password"
                    value={mailPassword}
                    onChange={(e) => setMailPassword(e.target.value)}
                    placeholder={mailPasswordSet ? '••••••••' : ''}
                  />
                </Field>
              </Fields>
              <div className="ax-actions">
                <Button type="submit" variant="primary" disabled={mailSaving}>{t('action.save_smtp')}</Button>
              </div>
            </form>
          </Panel>
          <Panel title={t('page.title_5')}>
            <p className="ax-help-text">
              Sends the fixed CaptainPBX test template using the current SMTP settings. A test to
              an internet inbox only succeeds after you save a provider relay (not 127.0.0.1).
            </p>
            {!mailEnabled ? (
              <Alert tone="warning">Turn on outbound email to send a test.</Alert>
            ) : null}
            <form onSubmit={(e) => void onTestMail(e)}>
              <Fields>
                <Field name="test_to" label={t('label.recipient')}>
                  <input
                    type="email"
                    value={testTo}
                    onChange={(e) => setTestTo(e.target.value)}
                    placeholder="you@example.com"
                  />
                </Field>
              </Fields>
              <div className="ax-actions">
                <Button type="submit" variant="primary" disabled={testing || !mailEnabled}>{t('page.title_5')}</Button>
              </div>
            </form>
          </Panel>
        </>
      ) : null}
    </Page>
  );
}
