import { I18nProvider } from '@captaincore/i18n';
import { ToastProvider } from '@captaincore/ui';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { PlanStep } from './PlanStep';
import en from '../../i18n/en.json';

vi.mock('@captaincore/api', async () => {
  const actual = await vi.importActual<typeof import('@captaincore/api')>('@captaincore/api');
  return {
    ...actual,
    api: vi.fn(async () => ({
      ok: true,
      data: {
        version: '17.0.1',
        detail: true,
        areas: [
          { key: 'extensions', count: 140, step: 'desks' },
          { key: 'call_history', count: null, step: 'history' },
        ],
        summary: { imported: 1, partial: 1, not_supported: 1, not_needed: 0, empty: 1 },
        custom: { files: 3, dialplan: 1 },
        modules: [
          { id: 'core', name: 'Core', area: 'routing', status: 'partial', reason: null, known: true, steps: ['desks'], rows: 20, left_behind: { Dahdichannels: 2 }, options_left: 5 },
          { id: 'dynroute', name: 'Dynroute', area: 'calls', status: 'not_supported', reason: 'dynamic_route', known: true, steps: [], rows: 0, left_behind: { entries: 4 }, options_left: 0 },
          { id: 'ringgroups', name: 'Ringgroups', area: 'calls', status: 'imported', reason: null, known: true, steps: ['handling'], rows: 2, left_behind: {}, options_left: 0 },
          { id: 'fax', name: 'Fax', area: 'calls', status: 'empty', reason: 'fax', known: true, steps: [], rows: 0, left_behind: {}, options_left: 0 },
        ],
      },
    })),
  };
});

describe('PlanStep', () => {
  it('shows what comes across and what is left behind, gaps first, with filters', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response(JSON.stringify({ locale: 'en', dir: 'ltr', locales: [], catalogs: { captainimport: en } }), { status: 200 })),
    );
    const onContinue = vi.fn();
    render(
      <I18nProvider>
        <ToastProvider>
          <PlanStep jobId="01J0000000000000000000000A" position={{ n: 1, total: 17 }} seen={false} onContinue={onContinue} />
        </ToastProvider>
      </I18nProvider>,
    );
    expect(await screen.findByText('Extensions, trunks and routes')).toBeInTheDocument();
    expect(screen.getByText('140')).toBeInTheDocument();
    expect(screen.getByText('Custom configuration found')).toBeInTheDocument();
    const rows = screen.getAllByRole('row');
    expect(within(rows[1]).getByText('Partly')).toBeInTheDocument();
    expect(within(rows[2]).getByText(/Dynamic routes \(lookups/)).toBeInTheDocument();
    expect(within(rows[2]).getByText('entries')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('tab', { name: /Not imported/ }));
    expect(screen.queryByText('Ring groups')).toBeNull();
    expect(screen.getByText('Dynamic routes')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: /Start review/ }));
    expect(onContinue).toHaveBeenCalled();
  });
});
