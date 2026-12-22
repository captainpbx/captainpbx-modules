import { api } from '@captaincore/api';
import { I18nProvider } from '@captaincore/i18n';
import { ToastProvider } from '@captaincore/ui';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import en from '../i18n/en.json';
import { ExtensionsPage } from './ExtensionsPage';

vi.mock('@captaincore/api', async () => ({
  ...(await vi.importActual<typeof import('@captaincore/api')>('@captaincore/api')),
  api: vi.fn(async () => ({ ok: true, status: 200, data: { extensions: [], total: 0, next_number: '1001', seats: { used: 0, max: 20, remaining: 20 } } })),
}));
vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ locale: 'en', catalogs: { extensions: en } }))));

afterEach(cleanup);

it('leaves the SIP password of a new range to the server unless one is typed', async () => {
  const tenant = { id: 't1', name: 'Acme', slug: 'acme' } as unknown as Parameters<typeof ExtensionsPage>[0]['tenant'];
  render(<I18nProvider><ToastProvider><ExtensionsPage tenant={tenant} /></ToastProvider></I18nProvider>);
  const sent = () => vi.mocked(api).mock.calls.filter((c) => c[1] === '/api/v1/extensions/bulk').map((c) => (c[2] as Record<string, unknown>).sip_secret);
  const open = async () => fireEvent.click((await screen.findAllByRole('button', { name: en['action.express'] }))[0]);
  await open();
  expect(await screen.findByText(en['help.express_sip_preview_random'])).toBeTruthy();
  fireEvent.click(screen.getByRole('button', { name: en['action.create_range'] }));
  await waitFor(() => expect(sent()).toEqual(['']));
  await waitFor(() => expect(screen.queryByRole('button', { name: en['action.create_range'] })).toBeNull());
  await open();
  fireEvent.change(screen.getByPlaceholderText(en['placeholder.sip_random']), { target: { value: 'desk{number}sip' } });
  expect(screen.getAllByText('desk1001sip').length).toBeGreaterThan(0);
  fireEvent.click(screen.getByRole('button', { name: en['action.create_range'] }));
  await waitFor(() => expect(sent()).toEqual(['', 'desk{number}sip']));
});
