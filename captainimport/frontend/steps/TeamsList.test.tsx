import { I18nProvider } from '@captaincore/i18n';
import { ToastProvider } from '@captaincore/ui';
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { TeamsList } from './TeamsList';
import en from '../../i18n/en.json';

vi.mock('@captaincore/api', async () => {
  const actual = await vi.importActual<typeof import('@captaincore/api')>('@captaincore/api');
  return {
    ...actual,
    api: vi.fn(async () => ({
      ok: true,
      data: {
        total: 2,
        facets: { all: 2 },
        items: [
          { source_key: 'a', kind: 'team', natural_key: 'name:night shift', status: 'new', payload: { name: 'Night shift' }, issues: [] },
          {
            source_key: 'b',
            kind: 'team',
            natural_key: 'name:all users',
            status: 'skip',
            payload: { name: 'All Users' },
            issues: [{ severity: 'info', code: 'builtin_group' }],
          },
        ],
      },
    })),
  };
});

describe('TeamsList', () => {
  it('shows each group and the team it becomes, without status pills or notes', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response(JSON.stringify({ locale: 'en', dir: 'ltr', locales: [], catalogs: { captainimport: en } }), { status: 200 })),
    );
    render(
      <I18nProvider>
        <ToastProvider>
          <TeamsList jobId="01J0000000000000000000000A" viewOnly={false} onChanged={async () => {}} />
        </ToastProvider>
      </I18nProvider>,
    );
    expect(await screen.findByRole('columnheader', { name: 'User manager group' })).toBeInTheDocument();
    expect(await screen.findByText('Night shift')).toBeInTheDocument();
    expect(screen.getByDisplayValue('Night shift')).toBeInTheDocument();
    const everyone = screen.getByRole('checkbox', { name: /All Users/ });
    expect(everyone).not.toBeChecked();
    expect(everyone).toBeDisabled();
    expect(screen.getByText(/Holds every user/)).toBeInTheDocument();
    expect(screen.getByRole('checkbox', { name: /Night shift/ })).toBeChecked();
    expect(screen.queryByText('Worth a look')).toBeNull();
  });
});
