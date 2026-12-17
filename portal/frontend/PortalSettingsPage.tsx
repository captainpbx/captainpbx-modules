import { useEffect, useMemo, useRef, useState } from 'react';
import { api } from '@captaincore/api';
import { TextSizeSwitcher, ThemeSwitcher } from '@captaincore/Brand';
import { useI18n, useT } from '@captaincore/i18n';
import { applyPreferenceBag, type ThemePreference } from '@captaincore/theme';
import { Alert, Button, Field, Fields, Page, Panel, TabPanel, Tabs, Toggle, useToast } from '@captaincore/ui';
import { MfaEnrollWizard } from '@modules/auth/frontend/MfaGates';
import '@modules/auth/frontend/captain-auth.css';
import { defaultHomeLayout } from './portalHomeLayout';
import { defaultPhoneLayout } from './portalPhoneLayout';
import { testRingtone } from './ringtone';
import type { PortalDevice, PortalExtension } from './types';
import type { PresenceSnap, PresenceState } from './usePortalPresence';

type Props = {
  extension: PortalExtension | null;
  onToggle: (patch: Partial<PortalExtension>) => Promise<void> | void;
  presence?: PresenceSnap | null;
  savingPresence?: boolean;
  onPresence?: (payload: {
    state: PresenceState;
    custom_label?: string | null;
    note?: string | null;
  }) => Promise<boolean>;
};

type FwdState = {
  fwd_always: string;
  fwd_busy: string;
  fwd_noanswer: string;
  fwd_unavailable: string;
  fmfm_enabled: boolean;
  fmfm_strategy: string;
  fmfm_list: string;
};

type RingState = {
  device_ring_mode: 'together' | 'ordered';
  device_ring_order: string[];
  device_ring_delay: number;
};

type SettingsTab = 'call-handling' | 'presence' | 'account' | 'browser-phone' | 'captain-auth' | 'layout';

function fromExt(extension: PortalExtension | null): FwdState {
  return {
    fwd_always: extension?.fwd_always ?? '',
    fwd_busy: extension?.fwd_busy ?? '',
    fwd_noanswer: extension?.fwd_noanswer ?? '',
    fwd_unavailable: extension?.fwd_unavailable ?? '',
    fmfm_enabled: extension?.fmfm_enabled ?? false,
    fmfm_strategy: extension?.fmfm_strategy === 'ringall' ? 'ringall' : 'hunt',
    fmfm_list: extension?.fmfm_list ?? '',
  };
}

function clampRingDelay(value: number): number {
  if (!Number.isFinite(value)) return 5;
  return Math.min(15, Math.max(2, Math.round(value)));
}

function ringFromExt(extension: PortalExtension | null): RingState {
  const devices = extension?.devices ?? [];
  const known = devices.map((d) => d.id);
  const picked: string[] = [];
  for (const id of extension?.device_ring_order ?? []) {
    if (known.includes(id) && !picked.includes(id)) picked.push(id);
  }
  for (const id of known) {
    if (!picked.includes(id)) picked.push(id);
  }
  return {
    device_ring_mode: extension?.device_ring_mode === 'ordered' ? 'ordered' : 'together',
    device_ring_order: picked,
    device_ring_delay: clampRingDelay(extension?.device_ring_delay ?? 5),
  };
}

function orderedDevices(devices: PortalDevice[], order: string[]): PortalDevice[] {
  const byId = new Map(devices.map((d) => [d.id, d]));
  const out: PortalDevice[] = [];
  for (const id of order) {
    const row = byId.get(id);
    if (row) {
      out.push(row);
      byId.delete(id);
    }
  }
  for (const row of devices) {
    if (byId.has(row.id)) out.push(row);
  }
  return out;
}

function moveOrderId(order: string[], id: string, dir: -1 | 1): string[] {
  const i = order.indexOf(id);
  const j = i + dir;
  if (i < 0 || j < 0 || j >= order.length) return order;
  const next = order.slice();
  const swap = next[i];
  next[i] = next[j];
  next[j] = swap;
  return next;
}

function PortalCaptainAuthPanel({ onLogout }: { onLogout: () => void }) {
  const t = useT('auth');
  const portalT = useT('portal');
  const toast = useToast();
  const [enabled, setEnabled] = useState(false);
  const [showEnroll, setShowEnroll] = useState(false);
  const [regenCode, setRegenCode] = useState('');
  const [backupCodes, setBackupCodes] = useState<string[] | null>(null);
  const [savingRegen, setSavingRegen] = useState(false);

  useEffect(() => {
    void api('GET', '/api/v1/auth/mfa/status').then((res) => {
      if (res.ok) {
        setEnabled(Boolean(res.data.enabled));
      }
    });
  }, []);

  if (showEnroll) {
    return (
      <Panel title={t('mfa.settings.title')}>
        <MfaEnrollWizard
          surface="portal"
          onCancel={() => setShowEnroll(false)}
          onFinished={() => {
            setShowEnroll(false);
            onLogout();
          }}
        />
      </Panel>
    );
  }

  return (
    <Panel title={t('mfa.settings.title')}>
      <p className="ax-page-lede">{enabled ? t('mfa.settings.on') : t('mfa.settings.off')}</p>
      {!enabled ? (
        <Button variant="primary" onClick={() => setShowEnroll(true)}>
          {t('mfa.settings.setup')}
        </Button>
      ) : (
        <>
          <Button variant="secondary" onClick={() => setShowEnroll(true)}>
            {t('mfa.settings.replace')}
          </Button>
          <Fields>
            <Field name="regen" label={t('mfa.code')} help={t('mfa.settings.regen_help')}>
              <input
                value={regenCode}
                onChange={(e) => setRegenCode(e.target.value)}
                placeholder={t('mfa.code_placeholder')}
                disabled={savingRegen}
              />
            </Field>
          </Fields>
          <Button
            busy={savingRegen}
            disabled={savingRegen}
            onClick={() => {
              void (async () => {
                if (savingRegen) return;
                setSavingRegen(true);
                try {
                  const res = await api('POST', '/api/v1/auth/mfa/backup-codes/regenerate', {
                    code: regenCode.trim(),
                  });
                  if (!res.ok) {
                    toast.error(t('mfa.error.verify'));
                    return;
                  }
                  const codes = Array.isArray(res.data.backup_codes)
                    ? (res.data.backup_codes as unknown[]).filter((c): c is string => typeof c === 'string')
                    : [];
                  setBackupCodes(codes);
                  setRegenCode('');
                } finally {
                  setSavingRegen(false);
                }
              })();
            }}
          >
            {savingRegen ? portalT('settings.saving') : t('mfa.settings.regen')}
          </Button>
          {backupCodes ? (
            <ul className="captain-auth-backup-list">
              {backupCodes.map((c) => (
                <li key={c}>
                  <code>{c}</code>
                </li>
              ))}
            </ul>
          ) : null}
        </>
      )}
    </Panel>
  );
}

export function PortalSettingsPage({ extension, onToggle, presence, savingPresence = false, onPresence }: Props) {
  const t = useT('portal');
  const i18n = useI18n();
  const toast = useToast();
  const [tab, setTab] = useState<SettingsTab>('call-handling');
  const [current, setCurrent] = useState('');
  const [next, setNext] = useState('');
  const [status, setStatus] = useState<PresenceState>('available');
  const [customLabel, setCustomLabel] = useState('');
  const [note, setNote] = useState('');
  const [fwd, setFwd] = useState<FwdState>(() => fromExt(extension));
  const [ring, setRing] = useState<RingState>(() => ringFromExt(extension));
  const [held, setHeld] = useState({
    fwd_always: extension?.fwd_always ?? '',
    fwd_busy: extension?.fwd_busy ?? '',
    fwd_noanswer: extension?.fwd_noanswer ?? '',
    fwd_unavailable: extension?.fwd_unavailable ?? '',
    fmfm_list: extension?.fmfm_list ?? '',
  });
  const [cfOn, setCfOn] = useState({
    fwd_always: Boolean(extension?.fwd_always),
    fwd_busy: Boolean(extension?.fwd_busy),
    fwd_noanswer: Boolean(extension?.fwd_noanswer),
    fwd_unavailable: Boolean(extension?.fwd_unavailable),
  });
  const busyLock = useRef<Record<string, boolean>>({});
  const [busy, setBusy] = useState<Record<string, boolean>>({});

  async function runBusy(key: string, work: () => Promise<void>): Promise<void> {
    if (busyLock.current[key]) return;
    busyLock.current[key] = true;
    setBusy((prev) => ({ ...prev, [key]: true }));
    try {
      await work();
    } finally {
      busyLock.current[key] = false;
      setBusy((prev) => ({ ...prev, [key]: false }));
    }
  }

  useEffect(() => {
    setFwd(fromExt(extension));
    setRing(ringFromExt(extension));
    setCfOn({
      fwd_always: Boolean(extension?.fwd_always),
      fwd_busy: Boolean(extension?.fwd_busy),
      fwd_noanswer: Boolean(extension?.fwd_noanswer),
      fwd_unavailable: Boolean(extension?.fwd_unavailable),
    });
    setHeld((prev) => ({
      fwd_always: extension?.fwd_always || prev.fwd_always,
      fwd_busy: extension?.fwd_busy || prev.fwd_busy,
      fwd_noanswer: extension?.fwd_noanswer || prev.fwd_noanswer,
      fwd_unavailable: extension?.fwd_unavailable || prev.fwd_unavailable,
      fmfm_list: extension?.fmfm_list || prev.fmfm_list,
    }));
  }, [extension]);

  useEffect(() => {
    if (!presence) return;
    const s = String(presence.state || 'available');
    if (s === 'available' || s === 'away' || s === 'busy' || s === 'dnd' || s === 'offline') {
      setStatus(s);
    }
    setCustomLabel(presence.custom_label ? String(presence.custom_label) : '');
    setNote(presence.note ? String(presence.note) : '');
  }, [presence]);

  async function savePresence(): Promise<void> {
    if (!onPresence || savingPresence) return;
    const ok = await onPresence({
      state: status,
      custom_label: customLabel.trim() || null,
      note: note.trim() || null,
    });
    if (ok) toast.success(t('presence.saved'));
    else toast.error(t('presence.save_failed'));
  }

  async function persistTheme(preference: ThemePreference): Promise<void> {
    await runBusy('theme', async () => {
      const res = await api('PUT', '/api/v1/auth/preferences', { theme: preference });
      if (res.ok) {
        applyPreferenceBag(res.data.preferences);
      }
    });
  }

  async function persistLanguage(language: string): Promise<void> {
    await runBusy('language', async () => {
      const res = await api('PUT', '/api/v1/auth/preferences', { language });
      if (res.ok) {
        window.location.reload();
      }
    });
  }

  async function saveFwd(): Promise<void> {
    await runBusy('fwd', async () => {
      await onToggle({
        ...fwd,
        fwd_always: cfOn.fwd_always ? fwd.fwd_always || held.fwd_always : '',
        fwd_busy: cfOn.fwd_busy ? fwd.fwd_busy || held.fwd_busy : '',
        fwd_noanswer: cfOn.fwd_noanswer ? fwd.fwd_noanswer || held.fwd_noanswer : '',
        fwd_unavailable: cfOn.fwd_unavailable ? fwd.fwd_unavailable || held.fwd_unavailable : '',
      });
      toast.success(t('feat.saved'));
    });
  }

  async function saveRing(): Promise<void> {
    await runBusy('ring', async () => {
      await onToggle({
        device_ring_mode: ring.device_ring_mode,
        device_ring_order: ring.device_ring_order,
        device_ring_delay: clampRingDelay(ring.device_ring_delay),
      });
      toast.success(t('feat.saved'));
    });
  }

  async function changePassword(): Promise<void> {
    await runBusy('password', async () => {
      const res = await api('POST', '/api/v1/auth/password', {
        current_password: current,
        password: next,
      });
      if (res.ok) {
        setCurrent('');
        setNext('');
        toast.success(t('settings.password_ok'));
        return;
      }
      toast.error(t('settings.password_fail'));
    });
  }

  async function patchFeature(patch: Partial<PortalExtension>): Promise<void> {
    await runBusy('features', async () => {
      await onToggle(patch);
    });
  }

  async function resetHomeTiles(): Promise<void> {
    await runBusy('homeTiles', async () => {
      const res = await api('PUT', '/api/v1/auth/preferences', { portal_home_layout: defaultHomeLayout() });
      if (res.ok) {
        toast.success(t('feat.saved'));
      }
    });
  }

  async function resetPhoneTiles(): Promise<void> {
    await runBusy('phoneTiles', async () => {
      const res = await api('PUT', '/api/v1/auth/preferences', { portal_phone_layout: defaultPhoneLayout() });
      if (res.ok) {
        toast.success(t('feat.saved'));
      }
    });
  }

  async function playTestRing(): Promise<void> {
    await runBusy('ringtone', async () => {
      await testRingtone();
    });
  }

  function setFwdOn(key: 'fwd_always' | 'fwd_busy' | 'fwd_noanswer' | 'fwd_unavailable', on: boolean): void {
    setCfOn((prev) => ({ ...prev, [key]: on }));
    if (on) {
      setFwd((prev) => ({ ...prev, [key]: held[key] || prev[key] }));
      return;
    }
    setHeld((prev) => ({ ...prev, [key]: fwd[key] || prev[key] }));
  }

  const notify = typeof Notification === 'undefined' ? 'default' : Notification.permission;
  const notifyLabel =
    notify === 'granted' ? t('settings.notify_on') : notify === 'denied' ? t('settings.notify_no') : t('settings.notify_ask');

  const tabs = useMemo(
    () =>
      [
        { id: 'call-handling', label: t('settings.tab.call_handling') },
        { id: 'presence', label: t('settings.tab.presence') },
        { id: 'account', label: t('settings.tab.account') },
        { id: 'browser-phone', label: t('settings.tab.browser_phone') },
        { id: 'captain-auth', label: t('settings.tab.captain_auth') },
        { id: 'layout', label: t('settings.tab.layout') },
      ] as const,
    [t],
  );

  return (
    <Page title={t('page.settings')} lede={t('settings.lede')}>
      <Tabs
        aria-label={t('settings.tabs')}
        className="portal-settings-tabs"
        tabs={tabs}
        current={tab}
        onChange={(id) => setTab(id as SettingsTab)}
        size="sm"
        fullWidth={false}
      />

      <TabPanel id="call-handling" current={tab} className="portal-settings-tab">
        {extension ? (
          <>
            <Panel title={t('settings.features')}>
              <Fields>
                <Field name="dnd" label={t('feat.dnd')} help={t('feat.dnd_help')}>
                  <Toggle
                    checked={extension.dnd}
                    disabled={Boolean(busy.features)}
                    onChange={(v) => void patchFeature({ dnd: v })}
                    onLabel={t('toggle.on')}
                    offLabel={t('toggle.off')}
                  />
                </Field>
                <Field name="cw" label={t('feat.cw')} help={t('feat.cw_help')}>
                  <Toggle
                    checked={extension.call_waiting}
                    disabled={Boolean(busy.features)}
                    onChange={(v) => void patchFeature({ call_waiting: v })}
                    onLabel={t('toggle.on')}
                    offLabel={t('toggle.off')}
                  />
                </Field>
              </Fields>
            </Panel>
            <Panel title={t('feat.ring_strategy')}>
              {(extension.devices ?? []).length === 0 ? (
                <p className="ax-page-lede">{t('feat.ring_one')}</p>
              ) : (
                <div className="portal-ring-block">
                  {(extension.devices ?? []).length >= 2 ? (
                    <div className="portal-ring-toolbar">
                      <div className="portal-ring-modes" role="radiogroup" aria-label={t('feat.ring_strategy')}>
                        <button
                          type="button"
                          role="radio"
                          aria-checked={ring.device_ring_mode === 'together'}
                          className={ring.device_ring_mode === 'together' ? 'is-on' : undefined}
                          onClick={() => setRing({ ...ring, device_ring_mode: 'together' })}
                        >
                          {t('feat.ring_together')}
                        </button>
                        <button
                          type="button"
                          role="radio"
                          aria-checked={ring.device_ring_mode === 'ordered'}
                          className={ring.device_ring_mode === 'ordered' ? 'is-on' : undefined}
                          onClick={() => setRing({ ...ring, device_ring_mode: 'ordered' })}
                        >
                          {t('feat.ring_ordered')}
                        </button>
                      </div>
                      {ring.device_ring_mode === 'ordered' ? (
                        <label className="portal-ring-delay">
                          <span>{t('feat.ring_delay')}</span>
                          <input
                            type="number"
                            min={2}
                            max={15}
                            step={1}
                            value={ring.device_ring_delay}
                            onChange={(e) =>
                              setRing({
                                ...ring,
                                device_ring_delay: Number(e.target.value),
                              })
                            }
                          />
                          <span>{t('feat.ring_delay_unit')}</span>
                        </label>
                      ) : null}
                    </div>
                  ) : null}
                  <ol
                    className="portal-ring-list"
                    aria-label={
                      ring.device_ring_mode === 'ordered' ? t('feat.ring_ordered') : t('feat.ring_together')
                    }
                  >
                    {orderedDevices(extension.devices ?? [], ring.device_ring_order).map((device, index) => {
                      const title = device.label.trim() || t(`feat.device_${device.type}`);
                      const canReorder =
                        ring.device_ring_mode === 'ordered' && (extension.devices ?? []).length >= 2;
                      return (
                        <li key={device.id} className="portal-ring-item">
                          <span className="portal-ring-item-index">{index + 1}</span>
                          <span className="portal-ring-item-body">
                            <span className="portal-ring-item-name">{title}</span>
                            <span className="portal-ring-item-meta">
                              {t(`feat.device_${device.type}`)}
                              {device.sip_username ? ` · ${device.sip_username}` : ''}
                              {device.registered ? '' : ` · ${t('feat.device_offline')}`}
                            </span>
                          </span>
                          {canReorder ? (
                            <span className="portal-ring-item-actions">
                              <button
                                type="button"
                                disabled={index === 0}
                                aria-label={t('feat.ring_up')}
                                onClick={() =>
                                  setRing({
                                    ...ring,
                                    device_ring_order: moveOrderId(ring.device_ring_order, device.id, -1),
                                  })
                                }
                              >
                                ↑
                              </button>
                              <button
                                type="button"
                                disabled={index === ring.device_ring_order.length - 1}
                                aria-label={t('feat.ring_down')}
                                onClick={() =>
                                  setRing({
                                    ...ring,
                                    device_ring_order: moveOrderId(ring.device_ring_order, device.id, 1),
                                  })
                                }
                              >
                                ↓
                              </button>
                            </span>
                          ) : null}
                        </li>
                      );
                    })}
                  </ol>
                  <p className="portal-ring-hint">
                    {(extension.devices ?? []).length < 2
                      ? t('feat.ring_one')
                      : ring.device_ring_mode === 'ordered'
                        ? t('feat.ring_delay_help')
                        : t('feat.ring_devices_help')}
                  </p>
                  {(extension.devices ?? []).length >= 2 ? (
                    <div className="portal-ring-save">
                      <Button variant="primary" busy={Boolean(busy.ring)} onClick={() => void saveRing()}>
                        {busy.ring ? t('settings.saving') : t('feat.save')}
                      </Button>
                    </div>
                  ) : null}
                </div>
              )}
            </Panel>
            <Panel title={t('settings.forwarding')}>
              <Fields>
                {(['fwd_always', 'fwd_busy', 'fwd_noanswer', 'fwd_unavailable'] as const).map((key) => (
                  <div key={key} className="portal-fwd-block">
                    <Field name={`${key}_on`} label={t(`feat.${key}`)} help={t(`feat.${key}_help`)}>
                      <Toggle
                        checked={cfOn[key]}
                        onChange={(on) => setFwdOn(key, on)}
                        onLabel={t('toggle.on')}
                        offLabel={t('toggle.off')}
                      />
                    </Field>
                    {cfOn[key] ? (
                      <Field name={key} label={t('feat.fwd_dest')}>
                        <input
                          value={fwd[key] || held[key]}
                          onChange={(e) => {
                            const value = e.target.value;
                            setHeld((prev) => ({ ...prev, [key]: value }));
                            setFwd((prev) => ({ ...prev, [key]: value }));
                          }}
                          inputMode="tel"
                          placeholder={t('feat.fwd_ph')}
                        />
                      </Field>
                    ) : null}
                  </div>
                ))}
              </Fields>
              <div className="portal-ring-save">
                <Button variant="primary" busy={Boolean(busy.fwd)} onClick={() => void saveFwd()}>
                {busy.fwd ? t('settings.saving') : t('feat.save')}
              </Button>
              </div>
            </Panel>
            <Panel title={t('feat.fmfm')}>
              <Fields>
                <Field name="fmfm_enabled" label={t('feat.fmfm')} help={t('feat.fmfm_help')}>
                  <Toggle
                    checked={fwd.fmfm_enabled}
                    onChange={(v) => setFwd({ ...fwd, fmfm_enabled: v })}
                    onLabel={t('toggle.on')}
                    offLabel={t('toggle.off')}
                  />
                </Field>
                {fwd.fmfm_enabled ? (
                  <>
                    <Field name="fmfm_strategy" label={t('feat.fmfm_strategy')} help={t('feat.fmfm_strategy_help')}>
                      <select
                        value={fwd.fmfm_strategy}
                        onChange={(e) => setFwd({ ...fwd, fmfm_strategy: e.target.value })}
                      >
                        <option value="hunt">{t('feat.fmfm_hunt')}</option>
                        <option value="ringall">{t('feat.fmfm_ringall')}</option>
                      </select>
                    </Field>
                    <Field name="fmfm_list" label={t('feat.fmfm_list')} help={t('feat.fmfm_list_help')}>
                      <input
                        value={fwd.fmfm_list}
                        onChange={(e) => setFwd({ ...fwd, fmfm_list: e.target.value })}
                        placeholder={t('feat.fmfm_ph')}
                      />
                    </Field>
                  </>
                ) : null}
              </Fields>
              <div className="portal-ring-save">
                <Button variant="primary" busy={Boolean(busy.fwd)} onClick={() => void saveFwd()}>
                {busy.fwd ? t('settings.saving') : t('feat.save')}
              </Button>
              </div>
            </Panel>
          </>
        ) : (
          <Alert>{t('home.no_extension')}</Alert>
        )}
      </TabPanel>

      <TabPanel id="presence" current={tab} className="portal-settings-tab">
        {extension ? (
          <Panel title={t('presence.title')}>
            <Fields>
              <Field name="presence_state" label={t('presence.state')} help={t('presence.help')}>
                <select
                  value={status}
                  disabled={savingPresence}
                  onChange={(e) => setStatus(e.target.value as PresenceState)}
                >
                  {(['available', 'away', 'busy', 'dnd', 'offline'] as PresenceState[]).map((id) => (
                    <option key={id} value={id}>
                      {t(`presence.${id}`)}
                    </option>
                  ))}
                </select>
              </Field>
              <Field name="presence_label" label={t('presence.custom_label')}>
                <input
                  value={customLabel}
                  onChange={(e) => setCustomLabel(e.target.value)}
                  maxLength={64}
                  placeholder={t('presence.custom_ph')}
                  disabled={savingPresence}
                />
              </Field>
              <Field name="presence_note" label={t('presence.note')}>
                <input
                  value={note}
                  onChange={(e) => setNote(e.target.value)}
                  maxLength={255}
                  disabled={savingPresence}
                />
              </Field>
            </Fields>
            <Button variant="primary" busy={savingPresence} onClick={() => void savePresence()}>
              {savingPresence ? t('settings.saving') : t('presence.save')}
            </Button>
          </Panel>
        ) : (
          <Alert>{t('home.no_extension')}</Alert>
        )}
      </TabPanel>

      <TabPanel id="account" current={tab} className="portal-settings-tab">
        <Panel title={t('settings.account')}>
          <ThemeSwitcher busy={Boolean(busy.theme)} onPersist={persistTheme} />
          <TextSizeSwitcher onPersist={async (size) => {
            await api('PUT', '/api/v1/auth/preferences', { text_size: size });
          }} />
          <Field name="language" label={t('settings.language')}>
            <select
              value={i18n.locale}
              disabled={Boolean(busy.language)}
              onChange={(e) => void persistLanguage(e.target.value)}
              aria-label={t('settings.language')}
              aria-busy={busy.language || undefined}
            >
              {i18n.locales.map((loc) => (
                <option key={loc.id} value={loc.id}>
                  {loc.native}
                </option>
              ))}
            </select>
          </Field>
          <Fields>
            <Field name="current" label={t('settings.current_password')}>
              <input
                type="password"
                autoComplete="current-password"
                value={current}
                disabled={Boolean(busy.password)}
                onChange={(e) => setCurrent(e.target.value)}
              />
            </Field>
            <Field name="next" label={t('settings.new_password')}>
              <input
                type="password"
                autoComplete="new-password"
                value={next}
                disabled={Boolean(busy.password)}
                onChange={(e) => setNext(e.target.value)}
              />
            </Field>
          </Fields>
          <Button busy={Boolean(busy.password)} onClick={() => void changePassword()}>
            {busy.password ? t('settings.saving') : t('settings.change_password')}
          </Button>
        </Panel>
      </TabPanel>

      <TabPanel id="browser-phone" current={tab} className="portal-settings-tab">
        <Panel title={t('settings.browser')}>
          <p>
            {t('settings.notify')}: {notifyLabel}
          </p>
          <Button variant="ghost" busy={Boolean(busy.ringtone)} onClick={() => void playTestRing()}>
            {busy.ringtone ? t('settings.saving') : t('phone.test_ring')}
          </Button>
        </Panel>
      </TabPanel>

      <TabPanel id="captain-auth" current={tab} className="portal-settings-tab">
        <PortalCaptainAuthPanel
          onLogout={() => void api('POST', '/api/v1/auth/logout', {}).then(() => window.location.assign('/portal'))}
        />
      </TabPanel>

      <TabPanel id="layout" current={tab} className="portal-settings-tab">
        <Panel title={t('settings.home_tiles')}>
          <p className="ax-page-lede">{t('settings.home_tiles_help')}</p>
          <Button variant="ghost" busy={Boolean(busy.homeTiles)} onClick={() => void resetHomeTiles()}>
            {busy.homeTiles ? t('settings.saving') : t('settings.reset_tiles')}
          </Button>
        </Panel>
        <Panel title={t('settings.phone_tiles')}>
          <p className="ax-page-lede">{t('settings.phone_tiles_help')}</p>
          <Button variant="ghost" busy={Boolean(busy.phoneTiles)} onClick={() => void resetPhoneTiles()}>
            {busy.phoneTiles ? t('settings.saving') : t('settings.reset_phone_tiles')}
          </Button>
        </Panel>
      </TabPanel>
    </Page>
  );
}
