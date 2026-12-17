import { useCallback, useEffect, useRef, useState } from 'react';
import { api, type AuthUser } from '@captaincore/api';
import { BrandMark } from '@captaincore/Brand';
import { AppFooter } from '@captaincore/Footer';
import { IconCalls, IconConference, IconContacts, IconDashboard, IconGroups, IconHeadset, IconPanel, IconRecording, IconSettings, IconVoicemail, IconWatch } from '@captaincore/icons';
import { useT } from '@captaincore/i18n';
import { UserProfile } from '@captaincore/UserProfile';
import { PortalPluginWidgets } from '@captaincore/plugins';
import { PortalBanner as EmergencyBanner } from '@modules/captaincode/frontend/PortalBanner';
import { ScreenPopCard } from '@modules/captainconnect/frontend/ScreenPopCard';
import { Alert, AppLayout, BootSplash, SideNav, useToast, ViewOnlyProvider, type SideNavGroup } from '@captaincore/ui';
import { PortalDirectoryPage } from '@modules/directory/frontend/PortalDirectoryPage';
import { ParkedCallsPanel } from '@modules/parking/frontend/ParkedCallsPanel';
import { IncomingCallCard } from './IncomingCallCard';
import { InCallBar } from './InCallBar';
import { PortalCallsPage } from './PortalCallsPage';
import { PortalHomePage } from './PortalHomePage';
import { PortalPhonePage } from './PortalPhonePage';
import { PortalPhoneProvider, usePortalPhone } from './PortalPhone';
import { PortalQueuesPage } from './PortalQueuesPage';
import { PortalSettingsPage } from './PortalSettingsPage';
import { PortalWallboardPage } from './PortalWallboardPage';
import { PortalVoicemailPage } from './PortalVoicemailPage';
import { PortalRecordingsPage } from '@modules/recordings/frontend/PortalRecordingsPage';
import { PortalConferencePage } from '@modules/conferences/frontend/PortalConferencePage';
import { isWallboardDisplay, portalPage, portalPresence } from './portalUser';
import type { PortalExtension, PortalHome } from './types';
import { usePortalPresence } from './usePortalPresence';
import { usePortalParkedCalls } from './usePortalParkedCalls';
import { applyPhoneLoad } from './portalLoadTune';
import { VOICEMAIL_CHANGED } from './voicemailEvents';
import { partyLabel } from './format';
import { pickupParkedCall } from './pickupParked';
import './portal.css';
import './portal-desk.css';
import './portal-wallboard.css';

export const routePath = '/portal';

type Props = {
  user: AuthUser;
  page: string;
  onGo: (path: string) => void;
  onLogout: () => void;
};

const NAV = [
  { path: '/portal', key: 'nav.home', Icon: IconDashboard, needsExt: false, permission: '' },
  { path: '/portal/phone', key: 'nav.phone', Icon: IconHeadset, needsExt: true, permission: '' },
  { path: '/portal/queues', key: 'nav.queues', Icon: IconGroups, needsExt: true, permission: '' },
  { path: '/portal/wallboard', key: 'nav.wallboard', Icon: IconWatch, needsExt: false, permission: '' },
  { path: '/portal/directory', key: 'nav.directory', Icon: IconContacts, needsExt: false, permission: '' },
  { path: '/portal/calls', key: 'nav.calls', Icon: IconCalls, needsExt: false, permission: '' },
  { path: '/portal/voicemail', key: 'nav.voicemail', Icon: IconVoicemail, needsExt: false, permission: '' },
  { path: '/portal/recordings', key: 'nav.recordings', Icon: IconRecording, needsExt: false, permission: 'recordings.read' },
  { path: '/portal/conferences', key: 'nav.conferences', Icon: IconConference, needsExt: false, permission: '' },
  { path: '/portal/settings', key: 'nav.settings', Icon: IconSettings, needsExt: false, permission: '' },
] as const;

function PortalChrome({ user, page, onGo, onLogout, onDnd }: Props & { onDnd: (dnd: boolean) => void }) {
  const t = useT('portal');
  const tp = useT('parking');
  const toast = useToast();
  const phone = usePortalPhone();
  const parked = usePortalParkedCalls();
  const [pickupBusy, setPickupBusy] = useState(false);
  const [navOpen, setNavOpen] = useState(false);
  const [collapsed, setCollapsed] = useState(false);
  const [railFit, setRailFit] = useState(false);
  const [phoneNav, setPhoneNav] = useState(false);
  const [home, setHome] = useState<PortalHome | null>(null);
  const [homeError, setHomeError] = useState(false);
  const [prefill, setPrefill] = useState('');
  const startedPhone = useRef(false);
  const toastedVoicemail = useRef<Set<string>>(new Set());
  const current = portalPage(page);
  const displayBoard = isWallboardDisplay();

  useEffect(() => {
    try {
      setCollapsed(window.localStorage.getItem('captain-portal-nav') === '1');
    } catch {
      /* private mode */
    }
    const rail = window.matchMedia('(max-width: 1100px) and (min-width: 801px)');
    const phone = window.matchMedia('(max-width: 800px)');
    const apply = (): void => {
      setRailFit(rail.matches);
      setPhoneNav(phone.matches);
    };
    apply();
    rail.addEventListener('change', apply);
    phone.addEventListener('change', apply);
    return () => {
      rail.removeEventListener('change', apply);
      phone.removeEventListener('change', apply);
    };
  }, []);

  function persistNav(next: boolean): void {
    setCollapsed(next);
    try {
      window.localStorage.setItem('captain-portal-nav', next ? '1' : '0');
    } catch {
      /* private mode */
    }
  }

  const reload = useCallback(async () => {
    const res = await api('GET', '/api/v1/portal/home');
    if (res.ok) {
      const data = res.data as unknown as PortalHome;
      applyPhoneLoad(data.phone_load);
      setHome(data);
      setHomeError(false);
      return;
    }
    setHomeError(true);
  }, []);

  useEffect(() => {
    void reload();
  }, [reload]);

  // Feature codes update MariaDB via AMI; keep portal call-handling in sync even if WS drops.
  useEffect(() => {
    const tick = window.setInterval(() => {
      if (document.visibilityState !== 'visible') {
        return;
      }
      void reload();
    }, 8000);
    return () => window.clearInterval(tick);
  }, [reload]);

  useEffect(() => {
    function onVoicemail(ev: Event): void {
      const detail = (ev as CustomEvent<Record<string, unknown>>).detail ?? {};
      const messageId = typeof detail.message_id === 'string' ? detail.message_id : '';
      if (messageId !== '' && toastedVoicemail.current.has(messageId)) {
        void reload();
        return;
      }
      if (messageId !== '') {
        toastedVoicemail.current.add(messageId);
      }
      const caller =
        (typeof detail.caller_name === 'string' && detail.caller_name.trim() !== ''
          ? detail.caller_name
          : null) ||
        (typeof detail.caller_id === 'string' && detail.caller_id.trim() !== '' ? detail.caller_id : null) ||
        t('vm.notify_unknown');
      toast.info(t('vm.notify_title'), t('vm.notify_body', { caller }));
      if (typeof Notification !== 'undefined' && Notification.permission === 'granted') {
        try {
          const n = new Notification(t('vm.notify_title'), {
            body: t('vm.notify_body', { caller }),
            tag: typeof detail.message_id === 'string' ? `vm-${detail.message_id}` : 'voicemail',
          });
          n.onclick = () => {
            window.focus();
            onGo('/portal/voicemail');
            n.close();
          };
        } catch {
          /* ignore */
        }
      }
      void reload();
    }
    function onVoicemailChanged(ev: Event): void {
      const unread = (ev as CustomEvent<{ unread?: number }>).detail?.unread;
      if (typeof unread === 'number' && unread >= 0) {
        setHome((prev) => (prev ? { ...prev, unread_voicemail: unread } : prev));
      }
      void reload();
    }
    function onExtensionFeatures(ev: Event): void {
      const detail = (ev as CustomEvent<Record<string, unknown>>).detail ?? {};
      setHome((prev) => {
        if (!prev?.extension) {
          return prev;
        }
        const next: PortalExtension = {
          ...prev.extension,
          dnd: Boolean(detail.dnd),
          fwd_always: typeof detail.fwd_always === 'string' ? detail.fwd_always : prev.extension.fwd_always,
        };
        return { ...prev, extension: next };
      });
    }
    window.addEventListener('captain:voicemail:deposited', onVoicemail);
    window.addEventListener(VOICEMAIL_CHANGED, onVoicemailChanged);
    window.addEventListener('captain:extension:features', onExtensionFeatures);
    return () => {
      window.removeEventListener('captain:voicemail:deposited', onVoicemail);
      window.removeEventListener(VOICEMAIL_CHANGED, onVoicemailChanged);
      window.removeEventListener('captain:extension:features', onExtensionFeatures);
    };
  }, [onGo, reload, t, toast]);

  useEffect(() => {
    onDnd(Boolean(home?.extension?.dnd));
  }, [home?.extension?.dnd, onDnd]);

  useEffect(() => {
    if (home && home.extension === null && (current === '/portal/phone' || current === '/portal/queues')) {
      onGo('/portal');
    }
    if (home) {
      const canWall = home.queue_desk === 'supervisor' || home.queue_desk === 'both';
      if (current === '/portal/wallboard' && !canWall) {
        onGo('/portal');
      }
    }
  }, [home, current, onGo]);

  useEffect(() => {
    if (user.portal_readonly || startedPhone.current || !home?.extension) {
      return;
    }
    startedPhone.current = true;
    void phone.enable();
  }, [home?.extension, phone, user.portal_readonly]);

  async function patchFeatures(patch: Partial<PortalExtension>): Promise<void> {
    const res = await api('PATCH', '/api/v1/portal/features', patch as Record<string, unknown>);
    if (res.ok && res.data.extension) {
      setHome((prev) => (prev ? { ...prev, extension: res.data.extension as PortalExtension } : prev));
      return;
    }
    toast.error(t('feat.save_failed'));
  }

  function goPhone(num?: string): void {
    setPrefill(num ?? '');
    onGo('/portal/phone');
  }

  const ext = home?.extension ?? null;
  const who = partyLabel(ext?.display_name, ext?.number) || user.username;
  const displayName = (ext?.display_name ?? '').trim();
  const extensionNumber = (ext?.number ?? '').trim();
  const identity = displayName !== '' && extensionNumber !== '' && displayName.toLowerCase() !== extensionNumber.toLowerCase()
    ? <>{displayName} <span className="muted">· {extensionNumber}</span></>
    : who;
  const tenantLabel = home?.tenant.name || home?.tenant.slug || home?.tenant.sip_domain || '';
  const phoneLive = phone.status === 'registered';
  const phoneLabel =
    phone.status === 'reconnecting'
      ? t('status.reconnecting')
      : phone.status === 'enabling'
        ? t('status.enabling')
        : phoneLive
          ? t('status.registered')
          : t('status.offline');
  const presenceHook = usePortalPresence(home !== null);
  const presence = portalPresence({
    dnd: Boolean(ext?.dnd),
    inCall: phone.call !== null,
    phoneStatus: phone.status,
    sipRegistered: Boolean(ext?.registered),
    declared: presenceHook.mine?.state ?? null,
  });
  const presenceLabel = presenceHook.mine?.custom_label || t(`presence.${presence}`);
  const canWall = home?.queue_desk === 'supervisor' || home?.queue_desk === 'both';

  if (displayBoard) {
    return (
      <div className="portal-shell is-display">
        <main className="portal-main">
          <PortalWallboardPage liveQueues={presenceHook.liveQueues} connected={presenceHook.connected} display />
        </main>
      </div>
    );
  }

  const visible = NAV.filter((item) => {
    if (item.needsExt && ext === null) {
      return false;
    }
    if (item.path === '/portal/wallboard') {
      return canWall;
    }
    return item.permission === '' || (user.permissions ?? []).includes(item.permission);
  });
  const navGroups: SideNavGroup[] = [
    {
      id: 'desk',
      items: visible.filter((item) => ['/portal', '/portal/phone', '/portal/queues', '/portal/wallboard'].includes(item.path)).map(navItem),
    },
    {
      id: 'history',
      items: visible.filter((item) => ['/portal/calls', '/portal/voicemail', '/portal/recordings'].includes(item.path)).map(navItem),
    },
    {
      id: 'more',
      items: visible.filter((item) => ['/portal/directory', '/portal/conferences', '/portal/settings'].includes(item.path)).map(navItem),
    },
  ].filter((group) => group.items.length > 0);

  function navItem(item: (typeof NAV)[number]) {
    return {
      id: item.path,
      label: t(item.key),
      icon: <item.Icon />,
      active: current === item.path,
      badge: item.path === '/portal/voicemail' ? home?.unread_voicemail ?? 0 : undefined,
      onSelect: () => {
        setNavOpen(false);
        onGo(item.path);
      },
    };
  }

  return (
    <AppLayout
      className="portal-shell portal"
      collapsed={collapsed || railFit}
      navOpen={navOpen}
      onDismissNav={() => setNavOpen(false)}
      brand={<BrandMark variant="full" href="/portal" onNavigate={onGo} />}
      headerStart={(
        <>
          <button
            type="button"
            className="ax-nav-toggle ax-icon-btn ax-view-ok"
            aria-expanded={!(collapsed || railFit)}
            aria-label={collapsed || railFit ? t('nav.expand') : t('nav.collapse')}
            onClick={() => {
              if (window.matchMedia('(max-width: 800px)').matches) {
                setNavOpen((open) => !open);
                return;
              }
              persistNav(!collapsed);
            }}
          >
            <IconPanel />
          </button>
          <span className="portal-who">{identity}</span>
        </>
      )}
      headerEnd={(
        <>
          <button
            type="button"
            className={`portal-chip is-${presence}${presenceHook.saving ? ' is-saving' : ''}`}
            onClick={() => onGo('/portal/settings')}
            aria-busy={presenceHook.saving || undefined}
            aria-label={`${t('header.presence')}: ${presenceHook.saving ? t('presence.saving') : presenceLabel}`}
          >
            <span className="portal-chip-dot" aria-hidden="true" />
            <span>{presenceHook.saving ? t('presence.saving') : presenceLabel}</span>
          </button>
          <button
            type="button"
            className={`portal-chip is-phone-${phone.status}`}
            onClick={() => onGo('/portal/phone')}
            aria-label={`${t('header.phone')}: ${phoneLabel}`}
          >
            <span className="portal-chip-dot" aria-hidden="true" />
            <span>{phoneLabel}</span>
          </button>
          <UserProfile user={user} who={who} onLogout={onLogout} />
        </>
      )}
      nav={<SideNav label={t('title')} groups={navGroups} collapsed={collapsed || railFit} />}
      footer={<AppFooter />}
      dock={phoneNav ? (
        <nav className="portal-tabbar" aria-label={t('nav.more')}>
          {visible.filter((item) => ['/portal', '/portal/phone', '/portal/calls', '/portal/voicemail'].includes(item.path)).map((item) => (
            <button key={item.path} type="button" className={`portal-tab${current === item.path ? ' is-active' : ''}`} onClick={() => onGo(item.path)}>
              <item.Icon />
              <span>{t(item.key)}</span>
              {item.path === '/portal/voicemail' && (home?.unread_voicemail ?? 0) > 0 ? (
                <span className="portal-tab-badge">{home?.unread_voicemail}</span>
              ) : null}
            </button>
          ))}
          <button type="button" className="portal-tab" onClick={() => setNavOpen(true)}>
            <svg viewBox="0 0 24 24" aria-hidden="true">
              <circle cx="6" cy="12" r="1.4" fill="currentColor" />
              <circle cx="12" cy="12" r="1.4" fill="currentColor" />
              <circle cx="18" cy="12" r="1.4" fill="currentColor" />
            </svg>
            <span>{t('nav.more')}</span>
          </button>
        </nav>
      ) : null}
    >
          <EmergencyBanner />
          <ScreenPopCard />
          <PortalPluginWidgets />
          {home === null ? (
            homeError ? (
              <Alert>{t('home.load_failed')}</Alert>
            ) : (
              <BootSplash embed />
            )
          ) : current === '/portal/phone' ? (
            <PortalPhonePage
              home={home}
              prefill={prefill}
              presenceByExt={presenceHook.byExtension}
              onGoVoicemail={() => onGo('/portal/voicemail')}
            />
          ) : current === '/portal/calls' ? (
            <PortalCallsPage myNumber={ext?.number ?? ''} onDial={goPhone} />
          ) : current === '/portal/directory' ? (
            <PortalDirectoryPage onDial={goPhone} presenceByExt={presenceHook.byExtension} />
          ) : current === '/portal/queues' ? (
            <PortalQueuesPage
              liveQueues={presenceHook.liveQueues}
              presenceByExt={presenceHook.byExtension}
              connected={presenceHook.connected}
            />
          ) : current === '/portal/wallboard' ? (
            <PortalWallboardPage
              liveQueues={presenceHook.liveQueues}
              connected={presenceHook.connected}
              display={displayBoard}
            />
          ) : current === '/portal/voicemail' ? (
            <PortalVoicemailPage />
          ) : current === '/portal/recordings' ? (
            <PortalRecordingsPage />
          ) : current === '/portal/conferences' ? (
            <PortalConferencePage />
          ) : current === '/portal/settings' ? (
            <PortalSettingsPage
              extension={ext}
              onToggle={patchFeatures}
              presence={presenceHook.mine}
              savingPresence={presenceHook.saving}
              onPresence={(p) => presenceHook.setMine(p)}
            />
          ) : (
            <PortalHomePage
              home={home}
              onGoPhone={() => onGo('/portal/phone')}
              onGoCalls={() => onGo('/portal/calls')}
              onGoVoicemail={() => onGo('/portal/voicemail')}
              onGoSettings={() => onGo('/portal/settings')}
              parkedSlots={parked.slots}
              parkedCalls={parked.calls}
              pickupBusy={pickupBusy}
              onPickupParked={(slot) => {
                void (async () => {
                  setPickupBusy(true);
                  try {
                    const result = await pickupParkedCall(phone, slot);
                    if (result === 'offline') {
                      toast.error(tp('live.phone_offline'));
                    }
                  } finally {
                    setPickupBusy(false);
                  }
                })();
              }}
            />
          )}
      <IncomingCallCard line={ext?.number ?? ''} />
      <InCallBar parkedBoardVisible={current === '/portal/phone' || current === '/portal'} />
      {current === '/portal/phone' || current === '/portal' || Boolean(phone.call) || phone.calls.length > 0 ? null : (
        <ParkedCallsPanel
          variant="banner"
          slots={parked.slots}
          calls={parked.calls}
          pickupBusy={pickupBusy}
          onPickup={(slot) => {
            if (user.portal_readonly) {
              return;
            }
            void (async () => {
              setPickupBusy(true);
              try {
                const result = await pickupParkedCall(phone, slot);
                if (result === 'offline') {
                  toast.error(tp('live.phone_offline'));
                }
              } finally {
                setPickupBusy(false);
              }
            })();
          }}
        />
      )}
    </AppLayout>
  );
}

export function PortalApp(props: Props) {
  const t = useT('portal');
  const [dnd, setDnd] = useState(false);
  const locked = props.user.portal_readonly === true;
  return (
    <ViewOnlyProvider value={locked}>
      {locked ? (
        <p className="view-only-banner" role="status">
          {t('banner.viewOnly')}
        </p>
      ) : null}
      <PortalPhoneProvider dnd={dnd}>
        <PortalChrome {...props} onDnd={setDnd} />
      </PortalPhoneProvider>
    </ViewOnlyProvider>
  );
}
