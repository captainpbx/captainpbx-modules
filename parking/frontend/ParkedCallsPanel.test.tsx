import { I18nProvider } from '@captaincore/i18n';
import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { ParkedCallsPanel } from './ParkedCallsPanel';
import type { ParkedOccupant } from './useParkedCalls';

const slots: ParkedOccupant[] = [
  {
    slot: '71',
    lot_id: 'lot-1',
    lot_name: 'Default',
    lot_extension: '70',
    occupied: true,
    caller_number: '1005',
    caller_name: 'Ada',
    parker_number: '1001',
    mine: true,
    duration: 12,
    timeout: 78,
  },
  {
    slot: '72',
    lot_id: 'lot-1',
    lot_name: 'Default',
    lot_extension: '70',
    occupied: true,
    caller_number: '1006',
    caller_name: 'Ben',
    parker_number: '1002',
    mine: false,
    duration: 4,
    timeout: 86,
  },
  {
    slot: '73',
    lot_id: 'lot-1',
    lot_name: 'Default',
    lot_extension: '70',
    occupied: false,
    caller_number: '',
    caller_name: '',
    parker_number: '',
    mine: false,
    duration: 0,
    timeout: 0,
  },
];

const calls = slots.filter((row) => row.occupied);

describe('Parked calls board', () => {
  it('lists occupied slots with caller id and pick up for this user', () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response(JSON.stringify({ locale: 'en', dir: 'ltr', locales: [], catalogs: {} }), { status: 200 })),
    );
    const onPickup = vi.fn();
    const { unmount } = render(
      <I18nProvider>
        <ParkedCallsPanel variant="board" slots={slots} calls={calls} onPickup={onPickup} />
      </I18nProvider>,
    );

    expect(screen.getByRole('heading', { name: 'Parked calls' })).toBeInTheDocument();
    expect(screen.getAllByText('Ada · 1005').length).toBeGreaterThan(0);
    expect(screen.getAllByText('Ben · 1006').length).toBeGreaterThan(0);
    expect(screen.getByText('1 parked by you')).toBeInTheDocument();
    expect(screen.getByText('You')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Slot 73: Empty/ })).toBeDisabled();

    fireEvent.click(screen.getAllByRole('button', { name: 'Pick up' })[0]);
    expect(onPickup).toHaveBeenCalledWith('71');
    unmount();
    vi.unstubAllGlobals();
  });

  it('lists occupied slots on the portal tile with caller detail and pick up', () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response(JSON.stringify({ locale: 'en', dir: 'ltr', locales: [], catalogs: {} }), { status: 200 })),
    );
    const onPickup = vi.fn();
    const { unmount } = render(
      <I18nProvider>
        <ParkedCallsPanel variant="tile" slots={slots} calls={calls} onPickup={onPickup} />
      </I18nProvider>,
    );

    expect(screen.queryByRole('heading', { name: 'Parked calls' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Slot 73:/ })).not.toBeInTheDocument();
    expect(screen.getByText('Ada · 1005')).toBeInTheDocument();
    expect(screen.getByText('Ben · 1006')).toBeInTheDocument();
    expect(screen.getByText(/You parked this/)).toBeInTheDocument();
    fireEvent.click(screen.getAllByRole('button', { name: 'Pick up' })[0]);
    expect(onPickup).toHaveBeenCalledWith('71');
    unmount();
    vi.unstubAllGlobals();
  });
});
