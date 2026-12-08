import { I18nProvider } from '@captaincore/i18n';
import { ToastProvider } from '@captaincore/ui';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { InCallBar } from './InCallBar';

const phoneApi = {
  status: 'registered',
  call: { peer: '1002', startedAt: Date.now() - 12_000, muted: false, held: false, consulting: null, dialing: false, played: 'Spanish notice' },
  calls: [
    {
      id: 'leg-1',
      peer: '1002',
      startedAt: Date.now() - 12_000,
      muted: false,
      held: false,
      waiting: false,
      consulting: null,
      dialing: false,
      played: 'Spanish notice',
    },
  ],
  waitingCount: 0,
  hangup: vi.fn(async () => undefined),
  hangupCall: async () => undefined,
  switchTo: async () => undefined,
  setMuted: () => undefined,
  setHeld: async () => undefined,
  consult: vi.fn(async () => undefined),
  completeConsult: async () => undefined,
  cancelConsult: async () => undefined,
  blindTransfer: vi.fn(async () => undefined),
  park: vi.fn(async () => undefined),
  sendDtmf: async () => undefined,
  answer: async () => undefined,
  decline: async () => undefined,
  dial: vi.fn(async () => undefined),
};

vi.mock('./PortalPhone', () => ({
  usePortalPhone: () => phoneApi,
}));

function stubFetch(): void {
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input);
      if (url.includes('/api/v1/directory/favorites')) {
        return new Response(
          JSON.stringify({
            items: [{ ref: 'ext:alice', contact: { name: 'Alice', number: '1001' } }],
          }),
          { status: 200 },
        );
      }
      if (url.includes('/api/v1/directory/contacts')) {
        return new Response(
          JSON.stringify({
            items: [{ name: 'Bob', number: '1003', kind: 'extension' }],
          }),
          { status: 200 },
        );
      }
      if (url.includes('/api/v1/portal/parked-calls')) {
        return new Response(JSON.stringify({ calls: [], slots: [], lot_extension: '70' }), { status: 200 });
      }
      return new Response(JSON.stringify({ locale: 'en', dir: 'ltr', locales: [], catalogs: {} }), { status: 200 });
    }),
  );
}

describe('In-call widget', () => {
  it('floats as a positioned card and restores a saved size', () => {
    stubFetch();
    window.localStorage.setItem('captain-portal-call-widget', JSON.stringify({ x: 48, y: 64, w: 360, h: 320 }));

    const { unmount } = render(
      <I18nProvider>
        <ToastProvider>
          <InCallBar />
        </ToastProvider>
      </I18nProvider>,
    );

    const dock = screen.getByRole('region', { name: 'In a call' });
    expect(dock.className).toContain('portal-dock');
    expect(dock.style.left).toBe('48px');
    expect(dock.style.top).toBe('64px');
    expect(dock.style.width).toBe('360px');
    expect(dock.style.height).toBe('320px');
    expect(screen.getByRole('separator', { name: 'Resize call panel' })).toBeInTheDocument();
    expect(screen.getByText('1002')).toBeInTheDocument();
    expect(screen.getByText(/Spanish notice/)).toBeInTheDocument();
    expect(dock.querySelector('.portal-dock-hang')).not.toBeNull();
    expect(dock.querySelector('.portal-dock-hero')).not.toBeNull();
    expect(dock.querySelector('.portal-dock-pad')).not.toBeNull();
    expect(screen.getByRole('button', { name: '1' })).toBeInTheDocument();
    unmount();
    vi.unstubAllGlobals();
  });

  it('lets blind transfer pick a favorite from the transfer icons', async () => {
    stubFetch();
    phoneApi.blindTransfer.mockClear();
    phoneApi.consult.mockClear();
    window.localStorage.setItem('captain-portal-call-widget', JSON.stringify({ x: 48, y: 64, w: 360, h: 320 }));

    const { unmount } = render(
      <I18nProvider>
        <ToastProvider>
          <InCallBar />
        </ToastProvider>
      </I18nProvider>,
    );

    fireEvent.click(screen.getByRole('button', { name: 'Transfer' }));
    expect(screen.getByLabelText('Search people or type a number')).toBeInTheDocument();
    await waitFor(() => {
      expect(screen.getByRole('option', { name: /Alice/ })).toBeInTheDocument();
    });
    fireEvent.click(screen.getByRole('option', { name: /Alice/ }));
    expect(phoneApi.blindTransfer).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'Blind Transfer Alice' }));
    expect(phoneApi.blindTransfer).toHaveBeenCalledWith('1001');
    expect(phoneApi.consult).not.toHaveBeenCalled();
    unmount();
    vi.unstubAllGlobals();
  });

  it('lets attended transfer pick a directory match by name', async () => {
    stubFetch();
    phoneApi.consult.mockClear();
    phoneApi.blindTransfer.mockClear();
    window.localStorage.setItem('captain-portal-call-widget', JSON.stringify({ x: 48, y: 64, w: 360, h: 320 }));

    const { unmount } = render(
      <I18nProvider>
        <ToastProvider>
          <InCallBar />
        </ToastProvider>
      </I18nProvider>,
    );

    fireEvent.click(screen.getByRole('button', { name: 'Transfer' }));
    fireEvent.change(screen.getByLabelText('Search people or type a number'), { target: { value: 'Bob' } });
    await waitFor(() => {
      expect(screen.getByRole('option', { name: /Bob/ })).toBeInTheDocument();
    });
    fireEvent.click(screen.getByRole('button', { name: 'Attended Transfer Bob' }));
    expect(phoneApi.consult).toHaveBeenCalledWith('1003');
    expect(phoneApi.blindTransfer).not.toHaveBeenCalled();
    unmount();
    vi.unstubAllGlobals();
  });

  it('lets the large attended icon transfer the picked person', async () => {
    stubFetch();
    phoneApi.consult.mockClear();
    phoneApi.blindTransfer.mockClear();
    window.localStorage.setItem('captain-portal-call-widget', JSON.stringify({ x: 48, y: 64, w: 360, h: 320 }));

    const { unmount } = render(
      <I18nProvider>
        <ToastProvider>
          <InCallBar />
        </ToastProvider>
      </I18nProvider>,
    );

    fireEvent.click(screen.getByRole('button', { name: 'Transfer' }));
    await waitFor(() => {
      expect(screen.getByRole('option', { name: /Alice/ })).toBeInTheDocument();
    });
    fireEvent.click(screen.getByRole('option', { name: /Alice/ }));
    fireEvent.click(screen.getByRole('button', { name: /^Attended Transfer$/ }));
    expect(phoneApi.consult).toHaveBeenCalledWith('1001');
    expect(phoneApi.blindTransfer).not.toHaveBeenCalled();
    unmount();
    vi.unstubAllGlobals();
  });

  it('lets this user pick up a parked call from the in-call list', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => {
        const url = String(input);
        if (url.includes('/api/v1/portal/parked-calls')) {
          return new Response(
            JSON.stringify({
              calls: [
                {
                  slot: '71',
                  lot_id: 'lot-1',
                  lot_name: 'Default',
                  lot_extension: '70',
                  caller_number: '1005',
                  caller_name: 'Ada',
                  parker_number: '1001',
                  mine: true,
                  duration: 9,
                  timeout: 81,
                },
              ],
              slots: [],
            }),
            { status: 200 },
          );
        }
        return new Response(JSON.stringify({ locale: 'en', dir: 'ltr', locales: [], catalogs: {} }), { status: 200 });
      }),
    );
    phoneApi.dial.mockClear();
    phoneApi.hangup.mockClear();
    window.localStorage.setItem('captain-portal-call-widget', JSON.stringify({ x: 48, y: 64, w: 360, h: 320 }));

    const { unmount } = render(
      <I18nProvider>
        <ToastProvider>
          <InCallBar />
        </ToastProvider>
      </I18nProvider>,
    );

    await waitFor(() => {
      expect(screen.getByText('Ada · 1005')).toBeInTheDocument();
    });
    fireEvent.click(screen.getByRole('button', { name: 'Pick up' }));
    await waitFor(() => {
      expect(phoneApi.hangup).toHaveBeenCalled();
      expect(phoneApi.dial).toHaveBeenCalledWith('71');
    });
    unmount();
    vi.unstubAllGlobals();
  });

  it('hides the in-call parked list when the parked tile is already on the page', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => {
        const url = String(input);
        if (url.includes('/api/v1/portal/parked-calls')) {
          return new Response(
            JSON.stringify({
              lot_extension: '70',
              calls: [
                {
                  slot: '71',
                  occupied: true,
                  caller_name: 'Ada',
                  caller_number: '1005',
                  parker_number: '1001',
                  mine: true,
                  duration: 9,
                  timeout: 81,
                },
              ],
              slots: [],
            }),
            { status: 200 },
          );
        }
        return new Response(JSON.stringify({ locale: 'en', dir: 'ltr', locales: [], catalogs: {} }), { status: 200 });
      }),
    );
    window.localStorage.setItem('captain-portal-call-widget', JSON.stringify({ x: 48, y: 64, w: 360, h: 320 }));

    const { unmount } = render(
      <I18nProvider>
        <ToastProvider>
          <InCallBar parkedBoardVisible />
        </ToastProvider>
      </I18nProvider>,
    );

    await waitFor(() => {
      expect(screen.getByRole('button', { name: 'Park' })).toBeInTheDocument();
    });
    expect(screen.queryByRole('button', { name: 'Pick up' })).not.toBeInTheDocument();
    unmount();
    vi.unstubAllGlobals();
  });

  it('parks the live call to the tenant lot', async () => {
    stubFetch();
    phoneApi.park.mockClear();
    window.localStorage.setItem('captain-portal-call-widget', JSON.stringify({ x: 48, y: 64, w: 360, h: 320 }));

    const { unmount } = render(
      <I18nProvider>
        <ToastProvider>
          <InCallBar />
        </ToastProvider>
      </I18nProvider>,
    );

    await waitFor(() => {
      expect(
        vi.mocked(fetch).mock.calls.some((call) => String(call[0]).includes('/api/v1/portal/parked-calls')),
      ).toBe(true);
    });
    await waitFor(() => {
      fireEvent.click(screen.getByRole('button', { name: 'Park' }));
      expect(phoneApi.park).toHaveBeenCalledWith('70');
    });
    unmount();
    vi.unstubAllGlobals();
  });
});
