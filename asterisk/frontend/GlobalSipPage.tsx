import { useEffect, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { notifyApplyStateChanged } from '@captaincore/HeaderSyncApply';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Field, Fields, Page, TabPanel, Tabs, Toggle, usePageLoading, useToast } from '@captaincore/ui';
import './asterisk.css';

export const routePath = '/asterisk/global-sip';

type Settings = {
  ice_support: boolean;
  asterisk_stun: boolean;
  stun_addr: string;
  turn_addr: string;
  turn_username: string;
  turn_password_set: boolean;
  external_media_address: string;
  external_signaling_address: string;
  local_nets_text: string;
  rtp_start: number;
  rtp_end: number;
  sip_udp_port: number;
  sip_tcp_port: number;
  sip_tls_port: number;
  tls_cert_file: string;
  tls_privkey_file: string;
  tls_ready?: boolean;
  endpoint_identifier_order: string;
  resolved_media_address?: string;
  needs_apply?: boolean;
};

const empty: Settings = {
  ice_support: true,
  asterisk_stun: false,
  stun_addr: '',
  turn_addr: '',
  turn_username: '',
  turn_password_set: false,
  external_media_address: '',
  external_signaling_address: '',
  local_nets_text: '',
  rtp_start: 10000,
  rtp_end: 20000,
  sip_udp_port: 5060,
  sip_tcp_port: 5060,
  sip_tls_port: 5061,
  tls_cert_file: '',
  tls_privkey_file: '',
  tls_ready: false,
  endpoint_identifier_order: 'ip,username,anonymous,header,auth_username',
  resolved_media_address: '',
};

export function GlobalSipPage() {
  const t = useT('asterisk');
  const toast = useToast();
  const [form, setForm] = useState<Settings>(empty);
  const [turnPassword, setTurnPassword] = useState('');
  const [clearPassword, setClearPassword] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [tab, setTab] = useState('general');
  const [loading, finishLoading] = usePageLoading();

  function applySettings(s: Settings): void {
    setForm({
      ice_support: !!s.ice_support,
      asterisk_stun: !!s.asterisk_stun,
      stun_addr: String(s.stun_addr ?? ''),
      turn_addr: String(s.turn_addr ?? ''),
      turn_username: String(s.turn_username ?? ''),
      turn_password_set: !!s.turn_password_set,
      external_media_address: String(s.external_media_address ?? ''),
      external_signaling_address: String(s.external_signaling_address ?? ''),
      local_nets_text: String(s.local_nets_text ?? (Array.isArray((s as { local_nets?: string[] }).local_nets)
        ? (s as { local_nets: string[] }).local_nets.join('\n')
        : '')),
      rtp_start: Number(s.rtp_start ?? 10000),
      rtp_end: Number(s.rtp_end ?? 20000),
      sip_udp_port: Number(s.sip_udp_port ?? 5060),
      sip_tcp_port: Number(s.sip_tcp_port ?? 5060),
      sip_tls_port: Number(s.sip_tls_port ?? 5061),
      tls_cert_file: String(s.tls_cert_file ?? ''),
      tls_privkey_file: String(s.tls_privkey_file ?? ''),
      tls_ready: !!s.tls_ready,
      endpoint_identifier_order: String(s.endpoint_identifier_order ?? 'ip,username,anonymous,header,auth_username'),
      resolved_media_address: String(s.resolved_media_address ?? ''),
      needs_apply: !!s.needs_apply,
    });
  }

  async function reload(): Promise<void> {
    const res = await api('GET', '/api/v1/asterisk/global-sip');
    if (!res.ok) {
      setError(t('error.load_global_sip'));
      return;
    }
    setError(null);
    const s = res.data.settings as Settings | undefined;
    if (s) {
      applySettings(s);
    }
  }

  useEffect(() => {
    void (async () => {
      try {
        await reload();
      } finally {
        finishLoading();
      }
    })();
    // eslint-disable-next-line react-hooks/exhaustive-deps -- load once on mount
  }, [finishLoading]);

  async function onSave(event: FormEvent): Promise<void> {
    event.preventDefault();
    setSaving(true);
    setError(null);
    const body: Record<string, unknown> = {
      ice_support: form.ice_support,
      asterisk_stun: form.asterisk_stun,
      stun_addr: form.stun_addr.trim(),
      turn_addr: form.turn_addr.trim(),
      turn_username: form.turn_username.trim(),
      external_media_address: form.external_media_address.trim(),
      external_signaling_address: form.external_signaling_address.trim(),
      local_nets: form.local_nets_text,
      rtp_start: form.rtp_start,
      rtp_end: form.rtp_end,
      sip_udp_port: form.sip_udp_port,
      sip_tcp_port: form.sip_tcp_port,
      sip_tls_port: form.sip_tls_port,
      tls_cert_file: form.tls_cert_file.trim(),
      tls_privkey_file: form.tls_privkey_file.trim(),
      endpoint_identifier_order: form.endpoint_identifier_order.trim(),
    };
    if (clearPassword) {
      body.turn_password = '';
    } else if (turnPassword !== '') {
      body.turn_password = turnPassword;
    }
    const res = await api('PUT', '/api/v1/asterisk/global-sip', body);
    setSaving(false);
    if (!res.ok) {
      setError(String(res.data.message ?? res.data.error ?? t('error.save_global_sip')));
      return;
    }
    const s = res.data.settings as Settings | undefined;
    if (s) {
      applySettings(s);
    } else {
      setForm((f) => ({ ...f, needs_apply: true }));
    }
    setTurnPassword('');
    setClearPassword(false);
    toast.success(t('toast.global_sip_saved'));
    notifyApplyStateChanged();
  }

  const needsApply = !!form.needs_apply;
  const tabs = [
    { id: 'general', label: t('tab.general') },
    { id: 'sip', label: t('tab.sip') },
    { id: 'rtp', label: t('tab.rtp') },
    { id: 'nat', label: t('tab.nat') },
    { id: 'stun', label: t('tab.stun_turn') },
  ];

  return (
    <Page
      title={t('page.global_sip_title')}
      lede={t('page.global_sip_lede')}
      loading={loading}
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {needsApply ? <Alert tone="warning">{t('alert.needs_apply')}</Alert> : null}
      <form className="gsip-form" onSubmit={(e) => void onSave(e)}>
        <Tabs
          aria-label={t('aria-label.global_sip_sections')}
          tabs={tabs}
          current={tab}
          onChange={setTab}
        />
        <TabPanel id="general" current={tab} className="ax-panel">
          <Fields>
            <Field
              name="endpoint_identifier_order"
              label={t('label.endpoint_identifier_order')}
              help={t('help.endpoint_identifier_order')}
            >
              <input
                value={form.endpoint_identifier_order}
                onChange={(e) => setForm((f) => ({ ...f, endpoint_identifier_order: e.target.value }))}
                placeholder={t('placeholder.endpoint_identifier_order')}
                autoComplete="off"
                spellCheck={false}
              />
            </Field>
          </Fields>
        </TabPanel>
        <TabPanel id="sip" current={tab} className="ax-panel">
          <Fields>
            <Field name="sip_udp_port" label={t('label.sip_udp_port')} help={t('help.sip_ports')}>
              <input
                type="number"
                min={1}
                max={65535}
                value={form.sip_udp_port}
                onChange={(e) => setForm((f) => ({ ...f, sip_udp_port: Number(e.target.value) || 5060 }))}
              />
            </Field>
            <Field name="sip_tcp_port" label={t('label.sip_tcp_port')} help={t('help.sip_ports')}>
              <input
                type="number"
                min={1}
                max={65535}
                value={form.sip_tcp_port}
                onChange={(e) => setForm((f) => ({ ...f, sip_tcp_port: Number(e.target.value) || 5060 }))}
              />
            </Field>
            <Field name="sip_tls_port" label={t('label.sip_tls_port')} help={t('help.sip_tls')}>
              <input
                type="number"
                min={1}
                max={65535}
                value={form.sip_tls_port}
                onChange={(e) => setForm((f) => ({ ...f, sip_tls_port: Number(e.target.value) || 5061 }))}
              />
            </Field>
            <Field name="tls_cert_file" label={t('label.tls_cert_file')} help={t('help.sip_tls')}>
              <input
                value={form.tls_cert_file}
                onChange={(e) => setForm((f) => ({ ...f, tls_cert_file: e.target.value }))}
                placeholder={t('placeholder.tls_cert')}
                autoComplete="off"
                spellCheck={false}
              />
            </Field>
            <Field name="tls_privkey_file" label={t('label.tls_privkey_file')} help={t('help.sip_tls')}>
              <input
                value={form.tls_privkey_file}
                onChange={(e) => setForm((f) => ({ ...f, tls_privkey_file: e.target.value }))}
                placeholder={t('placeholder.tls_privkey')}
                autoComplete="off"
                spellCheck={false}
              />
            </Field>
          </Fields>
          <Alert tone={form.tls_ready ? 'info' : 'warning'}>
            {form.tls_ready ? t('help.sip_tls_ready') : t('help.sip_tls_not_ready')}
          </Alert>
        </TabPanel>
        <TabPanel id="rtp" current={tab} className="ax-panel">
          <Fields>
            <Field name="rtp_start" label={t('label.rtp_start')} help={t('help.rtp_ports')}>
              <input
                type="number"
                min={1024}
                max={65534}
                value={form.rtp_start}
                onChange={(e) => setForm((f) => ({ ...f, rtp_start: Number(e.target.value) || 10000 }))}
              />
            </Field>
            <Field name="rtp_end" label={t('label.rtp_end')} help={t('help.rtp_ports')}>
              <input
                type="number"
                min={1025}
                max={65535}
                value={form.rtp_end}
                onChange={(e) => setForm((f) => ({ ...f, rtp_end: Number(e.target.value) || 20000 }))}
              />
            </Field>
          </Fields>
          <Alert tone="info">{t('help.rtp_shield')}</Alert>
        </TabPanel>
        <TabPanel id="nat" current={tab} className="ax-panel">
          <Fields>
            <Field
              name="external_media_address"
              label={t('label.external_media_address')}
              help={
                form.resolved_media_address && !form.external_media_address
                  ? t('help.external_media_address_auto', { ip: form.resolved_media_address })
                  : t('help.external_media_address')
              }
            >
              <input
                value={form.external_media_address}
                onChange={(e) => setForm((f) => ({ ...f, external_media_address: e.target.value }))}
                placeholder={form.resolved_media_address || '192.168.1.10'}
                autoComplete="off"
              />
            </Field>
            <Field
              name="external_signaling_address"
              label={t('label.external_signaling_address')}
              help={t('help.external_signaling_address')}
            >
              <input
                value={form.external_signaling_address}
                onChange={(e) => setForm((f) => ({ ...f, external_signaling_address: e.target.value }))}
                placeholder={t('placeholder.optional_ipv4')}
                autoComplete="off"
              />
            </Field>
            <Field name="local_nets" label={t('label.local_nets')} help={t('help.local_nets')}>
              <textarea
                value={form.local_nets_text}
                onChange={(e) => setForm((f) => ({ ...f, local_nets_text: e.target.value }))}
                rows={4}
                spellCheck={false}
                autoComplete="off"
              />
            </Field>
          </Fields>
        </TabPanel>
        <TabPanel id="stun" current={tab} className="ax-panel">
          <Fields>
            <Field name="ice_support" label={t('label.ice_support')} help={t('help.ice_support')}>
              <Toggle
                checked={form.ice_support}
                onChange={(checked) => setForm((f) => ({ ...f, ice_support: checked }))}
                onLabel={t('toggle.on')}
                offLabel={t('toggle.off')}
              />
            </Field>
            <Field name="stun_addr" label={t('label.stun_addr')} help={t('help.stun_addr')}>
              <input
                value={form.stun_addr}
                onChange={(e) => setForm((f) => ({ ...f, stun_addr: e.target.value }))}
                placeholder={t('placeholder.optional_host_port')}
                autoComplete="off"
              />
            </Field>
            <Field name="asterisk_stun" label={t('label.asterisk_stun')} help={t('help.asterisk_stun')}>
              <Toggle
                checked={form.asterisk_stun}
                onChange={(checked) => setForm((f) => ({ ...f, asterisk_stun: checked }))}
                onLabel={t('toggle.on')}
                offLabel={t('toggle.off')}
              />
            </Field>
            <Field name="turn_addr" label={t('label.turn_addr')} help={t('help.turn_addr')}>
              <input
                value={form.turn_addr}
                onChange={(e) => setForm((f) => ({ ...f, turn_addr: e.target.value }))}
                placeholder={t('placeholder.optional_host_port')}
                autoComplete="off"
              />
            </Field>
            <Field name="turn_username" label={t('label.turn_username')}>
              <input
                value={form.turn_username}
                onChange={(e) => setForm((f) => ({ ...f, turn_username: e.target.value }))}
                autoComplete="off"
              />
            </Field>
            <Field
              name="turn_password"
              label={t('label.turn_password')}
              help={
                form.turn_password_set && !clearPassword
                  ? t('help.turn_password_set')
                  : t('help.turn_password')
              }
            >
              <input
                type="password"
                value={turnPassword}
                onChange={(e) => {
                  setTurnPassword(e.target.value);
                  if (e.target.value !== '') {
                    setClearPassword(false);
                  }
                }}
                placeholder={form.turn_password_set ? '••••••••' : ''}
                autoComplete="new-password"
                disabled={clearPassword}
              />
            </Field>
            {form.turn_password_set ? (
              <Field name="clear_turn_password" label={t('label.clear_turn_password')}>
                <Toggle
                  checked={clearPassword}
                  onChange={(checked) => {
                    setClearPassword(checked);
                    if (checked) {
                      setTurnPassword('');
                    }
                  }}
                  onLabel={t('toggle.on')}
                  offLabel={t('toggle.off')}
                />
              </Field>
            ) : null}
          </Fields>
        </TabPanel>
        <div className="ax-actions">
          <Button type="submit" variant="primary" disabled={saving}>
            {t('action.save_global_sip')}
          </Button>
        </div>
      </form>
    </Page>
  );
}
