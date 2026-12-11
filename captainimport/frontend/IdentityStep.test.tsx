import { I18nProvider } from '@captaincore/i18n';
import { ToastProvider } from '@captaincore/ui';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { api } from '@captaincore/api';
import { IdentityStep } from './steps/IdentityStep';
import en from '../i18n/en.json';

vi.mock('@captaincore/api', async () => {
  const actual = await vi.importActual<typeof import('@captaincore/api')>('@captaincore/api');
  return {
    ...actual,
    api: vi.fn(async (method: string, path: string) => {
      if (method === 'POST' && path.includes('/validate')) {
        return {
          ok: true,
          data: {
            blockers: 0,
            items: [{ id: 'm1', issues: [] }],
            step_issues: [],
          },
        };
      }
      if (method === 'GET' && path.includes('/items')) {
        return {
          ok: true,
          data: {
            total: 95,
            page: 1,
            per_page: 50,
            facets: { all: 95, attention: 0, warnings: 0, skipped: 0, ready: 95 },
            kinds: { vm_message: 95 },
            items: [
              {
                id: 'm1',
                kind: 'vm_message',
                source_key: 'box:1001:msg:1',
                natural_key: 'msg:1',
                status: 'blocked',
                issues: [{ severity: 'blocker', code: 'mailbox_not_imported', field: 'mailbox' }],
              },
            ],
          },
        };
      }
      return { ok: true, data: {} };
    }),
    formatApiError: () => 'error',
  };
});

function catalogs(): void {
  vi.stubGlobal(
    'fetch',
    vi.fn(async () => new Response(JSON.stringify({
      locale: 'en',
      dir: 'ltr',
      locales: [],
      catalogs: { captainimport: en },
    }), { status: 200 })),
  );
}

describe('Voicemail review', () => {
  it('enables Approve when the server reports zero blockers', async () => {
    catalogs();
    const { unmount } = render(
      <I18nProvider>
        <ToastProvider>
          <IdentityStep
            job={{
              id: 'job1',
              current_step: 'voicemail_messages',
              steps: [{ key: 'voicemail_messages', status: 'review' }],
            }}
            step="voicemail_messages"
            onMapped={async () => {}}
          />
        </ToastProvider>
      </I18nProvider>,
    );

    const approve = await screen.findByRole('button', { name: /Save and continue/ });
    await waitFor(() => expect(approve).toBeEnabled());
    expect(screen.queryByText(/must be fixed before you can continue/)).toBeNull();
    // Issue text stays in the row's details until it is opened.
    expect(screen.queryByText(en['issue.mailbox_not_imported'])).toBeNull();
    expect(await screen.findByText('1–50 of 95')).toBeInTheDocument();
    expect(screen.getByRole('tab', { name: /Must fix/ })).toBeInTheDocument();
    fireEvent.click(approve);
    await waitFor(() => {
      expect(api).toHaveBeenCalledWith(
        'POST',
        '/api/v1/captainimport/jobs/job1/steps/voicemail_messages/accept',
        {},
      );
    });
    unmount();
    vi.unstubAllGlobals();
  });
});
