import { I18nProvider } from '@captaincore/i18n';
import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { PortalAudioTest } from './PortalAudioTest';

let rows: Array<Record<string, unknown>> = [];
const line = { id: 'leg-1', peer: '*43', dialing: false, test: true };
const phone = {
  status: 'offline',
  error: '',
  calls: [] as Array<typeof line>,
  enable: vi.fn(async () => undefined),
  dial: vi.fn(async () => {
    phone.calls = [line];
    return 'leg-1';
  }),
  hangupCall: vi.fn(async () => undefined),
  sendDtmf: vi.fn(async () => undefined),
  audioStats: vi.fn(async () => rows),
};
vi.mock('./PortalPhone', () => ({ usePortalPhone: () => ({ ...phone }) }));

const view = () => (
  <I18nProvider>
    <PortalAudioTest code="*43" onClose={() => undefined} />
  </I18nProvider>
);

describe('Test audio', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ locale: 'en', dir: 'ltr', locales: [], catalogs: {} }))));
    Object.assign(phone, { status: 'offline', error: '', calls: [] });
    vi.clearAllMocks();
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  const pass = (ms: number) => act(async () => { await vi.advanceTimersByTimeAsync(ms); });

  it('starts the phone, calls the echo test once, checks both ways and hangs up when closed', async () => {
    rows = [
      { type: 'inbound-rtp', kind: 'audio', packetsReceived: 300 },
      { type: 'remote-inbound-rtp', kind: 'audio', roundTripTime: 0.02 },
      { type: 'media-source', kind: 'audio', audioLevel: 0.4 },
    ];
    const { rerender, unmount, container } = render(view());
    await pass(10);
    expect(phone.enable).toHaveBeenCalledTimes(1);
    expect(phone.dial).not.toHaveBeenCalled();

    phone.status = 'registered';
    rerender(view());
    await pass(10);
    rerender(view());
    await pass(1000);
    expect(phone.dial).toHaveBeenCalledTimes(1);
    expect(phone.dial).toHaveBeenCalledWith('*43', { test: true });
    expect(container.ownerDocument.querySelectorAll('.portal-audio-row.is-ok')).toHaveLength(3);
    expect(container.ownerDocument.querySelector('.ax-alert-success')).not.toBeNull();

    fireEvent.click(screen.getByText(/audio\.skip|Skip the message/));
    expect(phone.sendDtmf).toHaveBeenCalledWith('1');
    unmount();
    expect(phone.hangupCall).toHaveBeenCalledWith('leg-1');
  });

  it('says so when no sound gets through', async () => {
    rows = [];
    phone.status = 'registered';
    const { rerender, container } = render(view());
    await pass(10);
    rerender(view());
    await pass(13_000);
    expect(container.ownerDocument.querySelectorAll('.portal-audio-row.is-bad')).toHaveLength(2);
    expect(container.ownerDocument.querySelector('.ax-alert-danger')).not.toBeNull();
  });
});
