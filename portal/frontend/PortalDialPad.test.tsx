import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { I18nProvider } from '@captaincore/i18n';
import { ToastProvider } from '@captaincore/ui';
import { PortalDialPad, dialable, lastDialedNumber, looksLikeNumber } from './PortalDialPad';

const favorites = [
  { ref: 'ext:1002', contact: { name: 'Bruno Salas', number: '1002', extension_id: 'E2' }, presence: { state: 'available' } },
  { ref: 'ext:1014', contact: { name: 'Brunswick desk', number: '1014', extension_id: 'E3' }, presence: null },
];
const calls = [
  { id: 'c1', source: '1001', destination: '*43', direction: 'outbound' },
  { id: 'c2', source: '1009', destination: '1001', direction: 'inbound' },
  { id: 'c3', source: '1001', destination: '1002', direction: 'outbound' },
];
const onDial = vi.fn();
const onDtmf = vi.fn();

function Pad(over: Partial<Parameters<typeof PortalDialPad>[0]>) {
  const [digits, setDigits] = useState('');
  return (
    <I18nProvider>
      <ToastProvider>
        <PortalDialPad
          digits={digits}
          favorites={favorites}
          presenceByExt={{}}
          myNumber="1001"
          echoCode="*43"
          lastDialed=""
          inCall={false}
          connected={false}
          peer=""
          startedAt={0}
          live
          held={false}
          announces={[]}
          greet={null}
          onDigits={setDigits}
          onDtmf={onDtmf}
          onDial={onDial}
          onHangup={() => undefined}
          onHold={() => undefined}
          onGreet={() => undefined}
          onPreview={() => undefined}
          {...over}
        />
      </ToastProvider>
    </I18nProvider>
  );
}

describe('dial pad', () => {
  beforeEach(() => {
    onDial.mockClear();
    onDtmf.mockClear();
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo) => {
        const url = String(input);
        if (url.includes('/api/v1/framework/i18n')) {
          return new Response(JSON.stringify({ locale: 'en', dir: 'ltr', locales: [], catalogs: {} }), { status: 200 });
        }
        return new Response(JSON.stringify({ items: url.includes('/cdr/calls') ? calls : [] }), { status: 200 });
      }),
    );
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  const field = () => screen.getByRole('combobox') as HTMLInputElement;

  it('tells a number from a name', () => {
    expect(['1002', '+1 (415) 555-0132', '*43#', ''].map(looksLikeNumber)).toEqual([true, true, true, true]);
    expect(['bru', 'Dad', 'desk 2'].map(looksLikeNumber)).toEqual([false, false, false]);
    expect(dialable('+1 (415) 555-0132')).toBe('+14155550132');
  });

  it('redials the last number this line called, not the echo test', async () => {
    expect(lastDialedNumber(calls as never, '1001', '*43')).toBe('1002');
    render(<Pad />);
    fireEvent.click(await screen.findByRole('button', { name: /Redial Bruno Salas/ }));
    expect(onDial).toHaveBeenCalledWith('1002');
  });

  it('calls the chosen match once, and never a letter of the name', async () => {
    render(<Pad />);
    fireEvent.change(field(), { target: { value: 'bru' } });
    expect(screen.getByRole('button', { name: 'Call Bruno Salas' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: '5 JKL' })).not.toBeInTheDocument();
    fireEvent.keyDown(field(), { key: 'ArrowDown' });
    expect(screen.getByRole('option', { name: /Brunswick desk/ })).toHaveAttribute('aria-selected', 'true');
    fireEvent.keyDown(field(), { key: 'Enter' });
    expect(onDial.mock.calls).toEqual([['1014']]);

    onDial.mockClear();
    fireEvent.change(field(), { target: { value: 'bad' } });
    fireEvent.keyDown(field(), { key: 'Enter' });
    expect(onDial).not.toHaveBeenCalled();
    expect(await screen.findByText(/Nobody matches/)).toBeInTheDocument();
  });

  it('keeps the keys while a number is typed and names who it belongs to', () => {
    render(<Pad />);
    for (const key of '1002') {
      fireEvent.keyDown(window, { key });
    }
    expect(field().value).toBe('1002');
    expect(document.querySelectorAll('.portal-pad-key')).toHaveLength(12);
    const match = screen.getByRole('button', { name: /^Bruno Salas/ });
    const firstKey = document.querySelector('.portal-pad-key') as HTMLElement;
    expect(match.compareDocumentPosition(firstKey) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Call Bruno Salas' })).toBeEnabled();
    fireEvent.keyDown(window, { key: 'Enter' });
    expect(onDial.mock.calls).toEqual([['1002']]);
  });

  it('clears on a long press of delete and types + on a long press of 0', () => {
    vi.useFakeTimers();
    render(<Pad />);
    const zero = () => document.querySelectorAll('.portal-pad-key')[10] as HTMLElement;
    fireEvent.pointerDown(zero(), { button: 0 });
    act(() => void vi.advanceTimersByTime(600));
    fireEvent.pointerUp(zero());
    fireEvent.click(zero(), { detail: 1 });
    expect(field().value).toBe('+');
    fireEvent.click(zero(), { detail: 1 });
    expect(field().value).toBe('+0');

    const del = screen.getByRole('button', { name: 'Backspace' });
    fireEvent.click(del, { detail: 1 });
    expect(field().value).toBe('+');
    fireEvent.change(field(), { target: { value: '12345' } });
    fireEvent.pointerDown(screen.getByRole('button', { name: 'Backspace' }), { button: 0 });
    act(() => void vi.advanceTimersByTime(600));
    expect(field().value).toBe('');
  });

  it('leaves Enter to other buttons on the page', () => {
    render(
      <>
        <button type="button">Elsewhere</button>
        <Pad />
      </>,
    );
    fireEvent.change(field(), { target: { value: '1002' } });
    fireEvent.keyDown(screen.getByRole('button', { name: 'Elsewhere' }), { key: 'Enter' });
    expect(onDial).not.toHaveBeenCalled();
  });

  it('shows who is on the call and sends each key once', async () => {
    render(<Pad inCall connected peer="Bruno Salas | 1002" startedAt={Date.now() - 134000} />);
    expect(screen.getByText('Bruno Salas')).toBeInTheDocument();
    expect(screen.getByText(/^2:1[4-5]$/)).toBeInTheDocument();
    fireEvent.click(document.querySelectorAll('.portal-pad-key')[0] as HTMLElement);
    fireEvent.change(screen.getByRole('textbox', { name: 'Keys sent' }), { target: { value: '14' } });
    expect(onDtmf.mock.calls).toEqual([['1'], ['4']]);
    expect(screen.getByRole('button', { name: 'Hang up' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Redial/ })).not.toBeInTheDocument();
    await waitFor(() => expect(onDial).not.toHaveBeenCalled());
  });

  it('cannot call while the phone is offline', () => {
    render(<Pad live={false} />);
    fireEvent.change(field(), { target: { value: '1002' } });
    expect(screen.getByRole('button', { name: 'Call Bruno Salas' })).toBeDisabled();
  });
});
