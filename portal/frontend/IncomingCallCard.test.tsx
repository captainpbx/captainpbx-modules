import { I18nProvider } from '@captaincore/i18n';
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { IncomingCallCard } from './IncomingCallCard';

const phoneApi = {
  incoming: { from: '1001', waiting: false },
  waitingCount: 1,
  answer: async () => undefined,
  decline: async () => undefined,
  ignoreRing: () => undefined,
};

vi.mock('./PortalPhone', () => ({
  usePortalPhone: () => phoneApi,
}));

describe('IncomingCallCard', () => {
  it('mounts a compact popup on the document with answer actions', () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response(JSON.stringify({ locale: 'en', dir: 'ltr', locales: [], catalogs: {} }), { status: 200 })),
    );

    const { unmount } = render(
      <I18nProvider>
        <IncomingCallCard line="1002" />
      </I18nProvider>,
    );

    const card = screen.getByRole('alert', { name: 'Incoming call' });
    expect(card.className).toContain('portal-incoming');
    expect(card.parentElement).toBe(document.body);
    expect(screen.getByText('1001')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Answer' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Decline' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Silence ring' })).toBeInTheDocument();
    unmount();
    vi.unstubAllGlobals();
  });
});
