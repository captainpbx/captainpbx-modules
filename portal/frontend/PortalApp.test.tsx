import { I18nProvider } from '@captaincore/i18n';
import { ToastProvider } from '@captaincore/ui';
import { render, screen, waitFor } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { PortalApp } from './PortalApp';
import { VOICEMAIL_CHANGED } from './voicemailEvents';


const user = {
  id: '01ARZ3NDEKTSV4RRFFQ69G5FAV',
  username: 'alice',
  email: null,
  is_platform_admin: false,
  permissions: ['portal.read'],
};

const home = {
  user: { id: user.id, username: 'alice', email: null },
  tenant: { id: 't1', name: 'Acme', slug: 'acme', sip_domain: 'acme.example' },
  extension: {
    id: 'e1',
    number: '1001',
    display_name: 'Alice',
    dnd: false,
    call_waiting: true,
    fwd_always: '',
    fwd_busy: '',
    fwd_noanswer: '',
    fwd_unavailable: '',
    fmfm_enabled: false,
    fmfm_strategy: 'hunt',
    fmfm_list: '',
    registered: false,
  },
  unread_voicemail: 2,
  voicemail: [],
  calls: [],
  apply_pending: false,
};

describe('Portal shell', () => {
  it('shows personal chrome, movable tiles, and presence', async () => {
    vi.stubGlobal('Notification', {
      permission: 'granted',
      requestPermission: async () => 'granted',
    });
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: async () => ({ getTracks: () => [] }) },
    });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo) => {
        const url = String(input);
        if (url.includes('/api/v1/framework/i18n')) {
          return new Response(
            JSON.stringify({
              locale: 'en',
              dir: 'ltr',
              locales: [{ id: 'en', name: 'English', native: 'English', dir: 'ltr' }],
              catalogs: {},
            }),
            { status: 200 },
          );
        }
        if (url.includes('/api/v1/portal/home')) {
          return new Response(JSON.stringify(home), { status: 200 });
        }
        if (url.includes('/api/v1/auth/csrf')) {
          return new Response(JSON.stringify({ token: 'csrf-token' }), { status: 200 });
        }
        if (url.includes('/api/v1/auth/preferences')) {
          return new Response(JSON.stringify({ preferences: { portal_home_layout: [] } }), { status: 200 });
        }
        return new Response('{}', { status: 404 });
      }),
    );

    render(
      <I18nProvider>
        <ToastProvider>
          <PortalApp user={user} page="/portal" onGo={() => undefined} onLogout={() => undefined} />
        </ToastProvider>
      </I18nProvider>,
    );

    expect(await screen.findByRole('heading', { level: 1, name: 'Hello, Alice' })).toBeInTheDocument();
    expect(screen.getAllByText('Alice | 1001').length).toBeGreaterThan(0);
    expect(document.querySelector('.portal-who')?.textContent).toBe('Alice · 1001');
    expect(screen.getByRole('button', { name: 'Presence: Offline' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Web phone: Offline' })).toBeInTheDocument();
    expect(screen.getByRole('heading', { level: 2, name: 'Call handling' })).toBeInTheDocument();
    expect(screen.getByRole('heading', { level: 2, name: 'Voicemail' })).toBeInTheDocument();
    expect(screen.getByRole('heading', { level: 2, name: 'Recent calls' })).toBeInTheDocument();
    expect(screen.getByRole('heading', { level: 2, name: 'Parked calls' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Open settings' })).toBeInTheDocument();
    expect(screen.getByText('Do not disturb')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Reset layout' })).toBeInTheDocument();
    const nav = screen.getByRole('navigation', { name: 'Portal' });
    expect(nav).toHaveTextContent('Home');
    expect(nav).toHaveTextContent('Phone');
    expect(nav).toHaveTextContent('Queues');
    expect(nav).not.toHaveTextContent('Wallboard');
    expect(nav).toHaveTextContent('Calls');
    expect(nav).toHaveTextContent('Voicemail');
    expect(nav).toHaveTextContent('Settings');
    expect(nav).toHaveTextContent('2');
    vi.unstubAllGlobals();
  }, 20000);

  it('lays out phone pad, favorites with BLF, recent calls, and voicemail', async () => {
    vi.stubGlobal('Notification', {
      permission: 'granted',
      requestPermission: async () => 'granted',
    });
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: async () => ({ getTracks: () => [] }) },
    });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo) => {
        const url = String(input);
        if (url.includes('/api/v1/framework/i18n')) {
          return new Response(
            JSON.stringify({
              locale: 'en',
              dir: 'ltr',
              locales: [{ id: 'en', name: 'English', native: 'English', dir: 'ltr' }],
              catalogs: {},
            }),
            { status: 200 },
          );
        }
        if (url.includes('/api/v1/portal/home')) {
          return new Response(JSON.stringify(home), { status: 200 });
        }
        if (url.includes('/api/v1/auth/csrf')) {
          return new Response(JSON.stringify({ token: 'csrf-token' }), { status: 200 });
        }
        if (url.includes('/api/v1/directory/favorites')) {
          return new Response(
            JSON.stringify({
              items: [
                {
                  ref: 'ext:1002',
                  blf_eligible: true,
                  contact: { name: 'Sam', number: '1002', extension_id: 'E2' },
                  presence: { extension_id: 'E2', state: 'available' },
                },
              ],
            }),
            { status: 200 },
          );
        }
        if (url.includes('/api/v1/cdr/calls')) {
          return new Response(
            JSON.stringify({
              items: [
                {
                  id: 'c1',
                  source: '1001',
                  destination: '1002',
                  direction: 'outbound',
                  disposition: 'ANSWERED',
                  start_at: '2026-09-10 08:00:00',
                  duration: 42,
                  billsec: 40,
                },
              ],
              total: 1,
              page: 1,
              per_page: 10,
              page_count: 1,
            }),
            { status: 200 },
          );
        }
        if (url.includes('/api/v1/voicemail/messages')) {
          return new Response(
            JSON.stringify({
              messages: [
                {
                  id: 'vm1',
                  caller_id: '1003',
                  caller_name: 'Pat',
                  duration_ms: 4000,
                  is_new: true,
                  received_at: '2026-09-10 08:00:00',
                  audio_url: '/api/v1/voicemail/messages/vm1/audio',
                },
              ],
              folders: { inbox: 1 },
            }),
            { status: 200 },
          );
        }
        return new Response('{}', { status: 404 });
      }),
    );

    render(
      <I18nProvider>
        <ToastProvider>
          <PortalApp user={user} page="/portal/phone" onGo={() => undefined} onLogout={() => undefined} />
        </ToastProvider>
      </I18nProvider>,
    );

    expect(await screen.findByRole('heading', { level: 1, name: 'Phone' })).toBeInTheDocument();
    expect(screen.getByRole('heading', { level: 2, name: 'Dial pad' })).toBeInTheDocument();
    expect(screen.getByRole('heading', { level: 2, name: 'Favorites' })).toBeInTheDocument();
    expect(screen.getByRole('heading', { level: 2, name: 'Recent calls' })).toBeInTheDocument();
    expect(screen.getByRole('heading', { level: 2, name: 'Voicemail' })).toBeInTheDocument();
    expect(screen.getByRole('heading', { level: 2, name: 'Parked calls' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Open mailbox' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Reset layout' })).toBeInTheDocument();
    expect(screen.queryByText('Test ringtone')).not.toBeInTheDocument();
    expect(await screen.findByText('Sam')).toBeInTheDocument();
    expect(await screen.findByText('Pat')).toBeInTheDocument();
    expect(await screen.findByRole('columnheader', { name: 'From' })).toBeInTheDocument();
    expect(screen.getByRole('columnheader', { name: 'To' })).toBeInTheDocument();
    expect(screen.getByRole('columnheader', { name: 'Result' })).toBeInTheDocument();
    expect(screen.getAllByText('1002').length).toBeGreaterThan(0);
    expect(screen.queryByText('Start this browser phone')).not.toBeInTheDocument();
    vi.unstubAllGlobals();
  }, 20000);

  it('keeps Test ringtone on Settings, not Phone', async () => {
    vi.stubGlobal('Notification', { permission: 'granted', requestPermission: async () => 'granted' });
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: async () => ({ getTracks: () => [] }) },
    });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo) => {
        const url = String(input);
        if (url.includes('/api/v1/framework/i18n')) {
          return new Response(
            JSON.stringify({
              locale: 'en',
              dir: 'ltr',
              locales: [{ id: 'en', name: 'English', native: 'English', dir: 'ltr' }],
              catalogs: {},
            }),
            { status: 200 },
          );
        }
        if (url.includes('/api/v1/portal/home')) {
          return new Response(JSON.stringify(home), { status: 200 });
        }
        if (url.includes('/api/v1/auth/csrf')) {
          return new Response(JSON.stringify({ token: 'csrf-token' }), { status: 200 });
        }
        return new Response('{}', { status: 404 });
      }),
    );

    render(
      <I18nProvider>
        <ToastProvider>
          <PortalApp user={user} page="/portal/settings" onGo={() => undefined} onLogout={() => undefined} />
        </ToastProvider>
      </I18nProvider>,
    );

    expect(await screen.findByRole('heading', { level: 1, name: 'Settings' })).toBeInTheDocument();
    (await screen.findByRole('tab', { name: 'Layout' })).click();
    expect(await screen.findByRole('heading', { level: 2, name: 'Phone tiles' })).toBeInTheDocument();
    (await screen.findByRole('tab', { name: 'Browser phone' })).click();
    expect(await screen.findByRole('button', { name: 'Test ringtone' })).toBeInTheDocument();
    vi.unstubAllGlobals();
  }, 20000);

  it('shows the agent queue desk for assigned queues', async () => {
    vi.stubGlobal('Notification', { permission: 'granted', requestPermission: async () => 'granted' });
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: async () => ({ getTracks: () => [] }) },
    });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo) => {
        const url = String(input);
        if (url.includes('/api/v1/framework/i18n')) {
          return new Response(
            JSON.stringify({
              locale: 'en',
              dir: 'ltr',
              locales: [{ id: 'en', name: 'English', native: 'English', dir: 'ltr' }],
              catalogs: {},
            }),
            { status: 200 },
          );
        }
        if (url.includes('/api/v1/portal/home')) {
          return new Response(JSON.stringify(home), { status: 200 });
        }
        if (url.includes('/api/v1/auth/csrf')) {
          return new Response(JSON.stringify({ token: 'csrf-token' }), { status: 200 });
        }
        if (url.includes('/api/v1/queue-command/me') || url.includes('/api/v1/queue-command/desk')) {
          return new Response(
            JSON.stringify({
              view: 'agent',
              extension_id: 'e1',
              pause_reasons: [
                { code: 'break', label: 'Break' },
                { code: 'lunch', label: 'Lunch' },
              ],
              queues: [
                {
                  id: 'q1',
                  name: 'Sales',
                  number: '6000',
                  waiting: 2,
                  talking: 0,
                  answered_today: 4,
                  abandoned_today: 1,
                  can_supervise: false,
                  my_desk: 'agent',
                  callers: [],
                  members: [
                    {
                      extension_id: 'e1',
                      number: '1001',
                      display_name: 'Alice',
                      mode: 'static',
                      desk: 'agent',
                      paused: false,
                      logged_in: true,
                    },
                  ],
                },
              ],
            }),
            { status: 200 },
          );
        }
        return new Response('{}', { status: 404 });
      }),
    );

    render(
      <I18nProvider>
        <ToastProvider>
          <PortalApp user={user} page="/portal/queues" onGo={() => undefined} onLogout={() => undefined} />
        </ToastProvider>
      </I18nProvider>,
    );

    expect(await screen.findByRole('heading', { level: 1, name: 'My queues' })).toBeInTheDocument();
    expect(screen.getAllByText('Sales').length).toBeGreaterThan(0);
    expect(screen.getByText(/2 waiting/)).toBeInTheDocument();
    expect(screen.getAllByRole('button', { name: 'Pause' }).length).toBeGreaterThan(0);
    expect(screen.getByRole('button', { name: 'Pause all' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Log in all' })).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Log out all' })).toBeDisabled();
    screen.getAllByRole('button', { name: 'Pause' })[0].click();
    expect(screen.queryByRole('heading', { name: 'Pause all queues?' })).not.toBeInTheDocument();
    expect(await screen.findByRole('heading', { name: 'Why are they pausing?' })).toBeInTheDocument();
    screen.getByRole('button', { name: 'Cancel' }).click();
    screen.getByRole('button', { name: 'Pause all' }).click();
    expect(await screen.findByRole('heading', { name: 'Pause all queues?' })).toBeInTheDocument();
    screen.getByRole('button', { name: 'Yes' }).click();
    expect(await screen.findByRole('heading', { name: 'Why are they pausing?' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Break' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Lunch' })).toBeInTheDocument();
    vi.unstubAllGlobals();
  }, 20000);

  it('shows waiting callers and other agents for a supervisor desk', async () => {
    vi.stubGlobal('Notification', { permission: 'granted', requestPermission: async () => 'granted' });
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: async () => ({ getTracks: () => [] }) },
    });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo) => {
        const url = String(input);
        if (url.includes('/api/v1/framework/i18n')) {
          return new Response(
            JSON.stringify({
              locale: 'en',
              dir: 'ltr',
              locales: [{ id: 'en', name: 'English', native: 'English', dir: 'ltr' }],
              catalogs: {},
            }),
            { status: 200 },
          );
        }
        if (url.includes('/api/v1/portal/home')) {
          return new Response(JSON.stringify({ ...home, queue_desk: 'supervisor' }), { status: 200 });
        }
        if (url.includes('/api/v1/auth/csrf')) {
          return new Response(JSON.stringify({ token: 'csrf-token' }), { status: 200 });
        }
        if (url.includes('/api/v1/queue-command/me') || url.includes('/api/v1/queue-command/desk')) {
          return new Response(
            JSON.stringify({
              view: 'supervisor',
              extension_id: 'e1',
              can_coach: true,
              queues: [
                {
                  id: 'q1',
                  name: 'Support',
                  number: '6100',
                  waiting: 1,
                  talking: 1,
                  answered_today: 9,
                  abandoned_today: 0,
                  can_supervise: true,
                  my_desk: 'supervisor',
                  callers: [{ caller: '02079460000', position: 1, uniqueid: 'c1' }],
                  members: [
                    {
                      extension_id: 'e1',
                      number: '1001',
                      display_name: 'Alice',
                      mode: 'static',
                      desk: 'supervisor',
                      paused: false,
                      logged_in: true,
                    },
                    {
                      extension_id: 'e2',
                      number: '1002',
                      display_name: 'Sam',
                      mode: 'dynamic',
                      desk: 'agent',
                      paused: true,
                      logged_in: true,
                    },
                  ],
                },
              ],
            }),
            { status: 200 },
          );
        }
        return new Response('{}', { status: 404 });
      }),
    );

    render(
      <I18nProvider>
        <ToastProvider>
          <PortalApp user={user} page="/portal/queues" onGo={() => undefined} onLogout={() => undefined} />
        </ToastProvider>
      </I18nProvider>,
    );

    expect(await screen.findByRole('heading', { level: 1, name: 'Queue desk' })).toBeInTheDocument();
    expect(screen.getAllByText('Support').length).toBeGreaterThan(0);
    expect(screen.getAllByText('Waiting').length).toBeGreaterThan(0);
    expect(screen.getByText('02079460000')).toBeInTheDocument();
    expect(screen.getByText('Sam')).toBeInTheDocument();
    expect(screen.getByText('1002')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Log out' })).toBeInTheDocument();
    expect(screen.getAllByRole('button', { name: 'Ready' }).length).toBeGreaterThan(0);
    expect(screen.getByRole('button', { name: 'Listen' })).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Whisper' })).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Barge' })).toBeDisabled();
    expect(screen.getAllByRole('button', { name: 'Wallboard' }).length).toBeGreaterThan(0);
    expect(screen.getByRole('navigation', { name: 'Portal' })).toHaveTextContent('Wallboard');
    vi.unstubAllGlobals();
  }, 20000);

  it('lets a desk supervisor open wallboard without the catalog permission', async () => {
    vi.stubGlobal('Notification', { permission: 'granted', requestPermission: async () => 'granted' });
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: async () => ({ getTracks: () => [] }) },
    });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo) => {
        const url = String(input);
        if (url.includes('/api/v1/framework/i18n')) {
          return new Response(
            JSON.stringify({
              locale: 'en',
              dir: 'ltr',
              locales: [{ id: 'en', name: 'English', native: 'English', dir: 'ltr' }],
              catalogs: {},
            }),
            { status: 200 },
          );
        }
        if (url.includes('/api/v1/portal/home')) {
          return new Response(JSON.stringify({ ...home, queue_desk: 'supervisor' }), { status: 200 });
        }
        if (url.includes('/api/v1/auth/csrf')) {
          return new Response(JSON.stringify({ token: 'csrf-token' }), { status: 200 });
        }
        if (url.includes('/api/v1/queue-command/wallboard')) {
          return new Response(
            JSON.stringify({
              timezone: 'UTC',
              queues: [
                {
                  id: 'q1',
                  name: 'Support',
                  number: '6100',
                  waiting: 2,
                  talking: 1,
                  answered_today: 8,
                  abandoned_today: 0,
                },
              ],
            }),
            { status: 200 },
          );
        }
        return new Response('{}', { status: 404 });
      }),
    );

    render(
      <I18nProvider>
        <ToastProvider>
          <PortalApp user={user} page="/portal/wallboard" onGo={() => undefined} onLogout={() => undefined} />
        </ToastProvider>
      </I18nProvider>,
    );

    expect(await screen.findByRole('heading', { level: 1, name: 'Wallboard' })).toBeInTheDocument();
    expect(screen.getByRole('navigation', { name: 'Portal' })).toHaveTextContent('Wallboard');
    expect(screen.getAllByText('Support').length).toBeGreaterThan(0);
    expect(screen.getByRole('button', { name: 'Open on another screen' })).toBeInTheDocument();
    expect(await screen.findByTitle(/local browser time/i)).toBeInTheDocument();
    expect(screen.getByText('Your time')).toBeInTheDocument();
    if (Intl.DateTimeFormat().resolvedOptions().timeZone === 'UTC') {
      expect(screen.queryByText('PBX')).not.toBeInTheDocument();
    } else {
      expect(await screen.findByTitle(/PBX time in UTC/i)).toBeInTheDocument();
      expect(screen.getByText('PBX')).toBeInTheDocument();
    }
    vi.unstubAllGlobals();
  }, 20000);

  it('hides wallboard unless the person is a queue supervisor', async () => {
    const viewer = { ...user, permissions: ['portal.read', 'queuecommand.wallboard'] };
    const onGo = vi.fn();
    vi.stubGlobal('Notification', { permission: 'granted', requestPermission: async () => 'granted' });
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: async () => ({ getTracks: () => [] }) },
    });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo) => {
        const url = String(input);
        if (url.includes('/api/v1/framework/i18n')) {
          return new Response(
            JSON.stringify({
              locale: 'en',
              dir: 'ltr',
              locales: [{ id: 'en', name: 'English', native: 'English', dir: 'ltr' }],
              catalogs: {},
            }),
            { status: 200 },
          );
        }
        if (url.includes('/api/v1/portal/home')) {
          return new Response(JSON.stringify({ ...home, queue_desk: 'agent' }), { status: 200 });
        }
        if (url.includes('/api/v1/auth/csrf')) {
          return new Response(JSON.stringify({ token: 'csrf-token' }), { status: 200 });
        }
        return new Response('{}', { status: 404 });
      }),
    );

    render(
      <I18nProvider>
        <ToastProvider>
          <PortalApp user={viewer} page="/portal/wallboard" onGo={onGo} onLogout={() => undefined} />
        </ToastProvider>
      </I18nProvider>,
    );

    await screen.findByRole('navigation', { name: 'Portal' });
    expect(screen.getByRole('navigation', { name: 'Portal' })).not.toHaveTextContent('Wallboard');
    await waitFor(() => expect(onGo).toHaveBeenCalledWith('/portal'));
    vi.unstubAllGlobals();
  }, 20000);

  it('toasts once per voicemail id and does not pop again when the mailbox count changes', async () => {
    vi.stubGlobal('Notification', {
      permission: 'granted',
      requestPermission: async () => 'granted',
    });
    Object.defineProperty(navigator, 'mediaDevices', {
      configurable: true,
      value: { getUserMedia: async () => ({ getTracks: () => [] }) },
    });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo) => {
        const url = String(input);
        if (url.includes('/api/v1/framework/i18n')) {
          return new Response(
            JSON.stringify({
              locale: 'en',
              dir: 'ltr',
              locales: [{ id: 'en', name: 'English', native: 'English', dir: 'ltr' }],
              catalogs: {},
            }),
            { status: 200 },
          );
        }
        if (url.includes('/api/v1/portal/home')) {
          return new Response(JSON.stringify(home), { status: 200 });
        }
        if (url.includes('/api/v1/auth/csrf')) {
          return new Response(JSON.stringify({ token: 'csrf-token' }), { status: 200 });
        }
        if (url.includes('/api/v1/auth/preferences')) {
          return new Response(JSON.stringify({ preferences: { portal_home_layout: [] } }), { status: 200 });
        }
        return new Response('{}', { status: 404 });
      }),
    );

    render(
      <I18nProvider>
        <ToastProvider>
          <PortalApp user={user} page="/portal" onGo={() => undefined} onLogout={() => undefined} />
        </ToastProvider>
      </I18nProvider>,
    );

    expect(await screen.findByRole('heading', { level: 1, name: 'Hello, Alice' })).toBeInTheDocument();
    window.dispatchEvent(
      new CustomEvent('captain:voicemail:deposited', {
        detail: { message_id: 'vm-same', caller_id: '1002', caller_name: 'Sam' },
      }),
    );
    expect(await screen.findByText('New voicemail')).toBeInTheDocument();
    window.dispatchEvent(
      new CustomEvent('captain:voicemail:deposited', {
        detail: { message_id: 'vm-same', caller_id: '1002', caller_name: 'Sam' },
      }),
    );
    window.dispatchEvent(new CustomEvent(VOICEMAIL_CHANGED, { detail: { unread: 1 } }));
    expect(screen.getAllByText('New voicemail')).toHaveLength(1);
    vi.unstubAllGlobals();
  }, 20000);
});
