import { I18nProvider } from '@captaincore/i18n';
import { ToastProvider } from '@captaincore/ui';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { PortalSettingsPage } from './PortalSettingsPage';
import type { PortalExtension } from './types';

const extension: PortalExtension = {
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
  registered: true,
};

function renderSettings(saving = false, onPresence?: () => Promise<boolean>) {
  return render(
    <I18nProvider>
      <ToastProvider>
        <PortalSettingsPage
          extension={extension}
          onToggle={async () => undefined}
          presence={{ extension_id: 'E1', state: 'available' }}
          savingPresence={saving}
          onPresence={onPresence ?? (async () => true)}
        />
      </ToastProvider>
    </I18nProvider>,
  );
}

describe('Portal settings save', () => {
  beforeEach(() => {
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
        return new Response('{}', { status: 200 });
      }),
    );
  });

  it('shows a spinner on the save button while presence is saving', async () => {
    renderSettings(true);
    fireEvent.click(screen.getByRole('tab', { name: 'Presence' }));
    const btn = await screen.findByRole('button', { name: 'Saving…' });
    expect(btn).toBeDisabled();
    expect(btn).toHaveAttribute('aria-busy', 'true');
    expect(btn.querySelector('.ax-spinner')).not.toBeNull();
    expect(screen.getByLabelText('Status')).toBeDisabled();
  });

  it('calls onPresence and keeps the control busy until it settles', async () => {
    let resolveSave: (ok: boolean) => void = () => undefined;
    const onPresence = vi.fn(
      () =>
        new Promise<boolean>((resolve) => {
          resolveSave = resolve;
        }),
    );
    const view = renderSettings(false, onPresence);
    fireEvent.click(screen.getByRole('tab', { name: 'Presence' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Save presence' }));
    await waitFor(() => expect(onPresence).toHaveBeenCalledTimes(1));
    view.rerender(
      <I18nProvider>
        <ToastProvider>
          <PortalSettingsPage
            extension={extension}
            onToggle={async () => undefined}
            presence={{ extension_id: 'E1', state: 'available' }}
            savingPresence
            onPresence={onPresence}
          />
        </ToastProvider>
      </I18nProvider>,
    );
    expect(screen.getByRole('button', { name: 'Saving…' })).toBeDisabled();
    resolveSave(true);
    view.rerender(
      <I18nProvider>
        <ToastProvider>
          <PortalSettingsPage
            extension={extension}
            onToggle={async () => undefined}
            presence={{ extension_id: 'E1', state: 'away' }}
            savingPresence={false}
            onPresence={onPresence}
          />
        </ToastProvider>
      </I18nProvider>,
    );
    expect(await screen.findByRole('button', { name: 'Save presence' })).toBeEnabled();
  });

  it('lets the user order devices when more than one phone exists', async () => {
    const onToggle = vi.fn(async () => undefined);
    const twoPhones: PortalExtension = {
      ...extension,
      device_ring_mode: 'together',
      device_ring_order: ['dev-desk-01xxxxxx', 'dev-web-02xxxxxxx'],
      device_ring_delay: 5,
      devices: [
        {
          id: 'dev-desk-01xxxxxx',
          type: 'desk_phone',
          label: 'Desk',
          registered: true,
          sip_username: '1001',
        },
        {
          id: 'dev-web-02xxxxxxx',
          type: 'webrtc',
          label: 'Browser',
          registered: true,
          sip_username: '1001-2',
        },
      ],
    };
    render(
      <I18nProvider>
        <ToastProvider>
          <PortalSettingsPage extension={twoPhones} onToggle={onToggle} presence={{ extension_id: 'E1', state: 'available' }} />
        </ToastProvider>
      </I18nProvider>,
    );
    expect(screen.getByText('Ring strategy')).toBeTruthy();
    fireEvent.click(screen.getByRole('radio', { name: 'In this order' }));
    expect(screen.getByRole('list', { name: 'In this order' })).toBeTruthy();
    fireEvent.click(screen.getAllByRole('button', { name: 'Move down' })[0]);
    await waitFor(() => {
      expect(screen.getAllByRole('listitem')[0].textContent).toMatch(/Browser/);
    });
    fireEvent.click(screen.getAllByRole('button', { name: 'Save' })[0]);
    await waitFor(() => expect(onToggle).toHaveBeenCalled());
    expect(onToggle.mock.calls[0][0]).toMatchObject({
      device_ring_mode: 'ordered',
      device_ring_order: ['dev-web-02xxxxxxx', 'dev-desk-01xxxxxx'],
      device_ring_delay: 5,
    });
  });

  it('shows a spinner on call-handling save until the request finishes', async () => {
    let resolveToggle: () => void = () => undefined;
    const onToggle = vi.fn(
      () =>
        new Promise<void>((resolve) => {
          resolveToggle = resolve;
        }),
    );
    render(
      <I18nProvider>
        <ToastProvider>
          <PortalSettingsPage extension={extension} onToggle={onToggle} presence={{ extension_id: 'E1', state: 'available' }} />
        </ToastProvider>
      </I18nProvider>,
    );
    fireEvent.click(screen.getAllByRole('button', { name: 'Save' })[0]);
    await waitFor(() => expect(onToggle).toHaveBeenCalled());
    const saving = await screen.findAllByRole('button', { name: 'Saving…' });
    expect(saving.length).toBeGreaterThanOrEqual(2);
    expect(saving[0]).toBeDisabled();
    expect(saving[0].querySelector('.ax-spinner')).not.toBeNull();
    resolveToggle();
    await waitFor(() => expect(screen.getAllByRole('button', { name: 'Save' }).length).toBeGreaterThanOrEqual(2));
  });
});
