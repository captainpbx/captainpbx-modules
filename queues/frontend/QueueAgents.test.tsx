import { readFileSync } from 'node:fs';
import path from 'node:path';
import { I18nProvider } from '@captaincore/i18n';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { QueueAgents } from './QueueAgents';
import en from '../i18n/en.json';

const extensions = [
  { id: 'e1', number: '1001', display_name: 'Harsha' },
  { id: 'e2', number: '1002', display_name: 'Krithik' },
];

function catalogs(): void {
  vi.stubGlobal(
    'fetch',
    vi.fn(async () => new Response(JSON.stringify({
      locale: 'en',
      dir: 'ltr',
      locales: [],
      catalogs: { queues: en },
    }), { status: 200 })),
  );
}

describe('Queue agents picker', () => {
  it('adds checked extensions in one shot', async () => {
    catalogs();
    const onChange = vi.fn();
    const { unmount } = render(
      <I18nProvider>
        <div className="queues-page">
          <QueueAgents extensions={extensions} members={[]} onChange={onChange} />
        </div>
      </I18nProvider>,
    );

    await waitFor(() => expect(screen.getByRole('heading', { name: 'Available' })).toBeInTheDocument());
    expect(document.querySelector('select[multiple]')).toBeNull();
    fireEvent.click(screen.getByRole('checkbox', { name: /1001/ }));
    fireEvent.click(screen.getByRole('checkbox', { name: /1002/ }));
    fireEvent.click(screen.getByRole('button', { name: 'Add selected (2)' }));
    expect(onChange).toHaveBeenCalled();
    const next = onChange.mock.calls[0]?.[0] as Array<{ extension_id: string; mode: string; desk: string }>;
    expect(next.map((row) => row.extension_id)).toEqual(['e1', 'e2']);
    expect(next[0]?.mode).toBe('static');
    expect(next[0]?.desk).toBe('agent');
    unmount();
    vi.unstubAllGlobals();
  });

  it('does not force a wide assigned table that needs a horizontal scrollbar', () => {
    const css = readFileSync(path.resolve(__dirname, 'queues.css'), 'utf8');
    expect(css).not.toMatch(/\.queue-agent-table\s*\{[^}]*min-width:\s*42rem/s);
    expect(css).toMatch(/queue-pick-row/);
    expect(css).toMatch(/queue-agents-savebar/);
    expect(css).not.toMatch(/:has\(\.queue-agents-wrap\)/);
    expect(css).not.toMatch(/queue-agents-gutter/);
  });

  it('pages hundreds of available extensions and can select all matches at once', async () => {
    catalogs();
    const many = Array.from({ length: 60 }, (_, i) => ({
      id: `e${i}`,
      number: String(1000 + i),
      display_name: `User ${1000 + i}`,
    }));
    const onChange = vi.fn();
    const { unmount } = render(
      <I18nProvider>
        <div className="queues-page">
          <QueueAgents extensions={many} members={[]} onChange={onChange} />
        </div>
      </I18nProvider>,
    );

    await waitFor(() => expect(screen.getByRole('heading', { name: 'Available' })).toBeInTheDocument());
    expect(screen.getByText('1–50 of 60')).toBeInTheDocument();
    expect(screen.getByRole('checkbox', { name: /1000/ })).toBeInTheDocument();
    expect(screen.queryByRole('checkbox', { name: /1050/ })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Next' }));
    expect(screen.getByRole('checkbox', { name: /1050/ })).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Select all 60' }));
    fireEvent.click(screen.getByRole('button', { name: 'Add selected (60)' }));
    expect(onChange).toHaveBeenCalled();
    const next = onChange.mock.calls[0]?.[0] as Array<{ extension_id: string }>;
    expect(next).toHaveLength(60);
    unmount();
    vi.unstubAllGlobals();
  });

  it('ticks a pasted number range so it can be added in one step', async () => {
    catalogs();
    const many = Array.from({ length: 10 }, (_, i) => ({
      id: `e${i}`,
      number: String(1000 + i),
      display_name: `User ${1000 + i}`,
    }));
    const onChange = vi.fn();
    const { unmount } = render(
      <I18nProvider>
        <div className="queues-page">
          <QueueAgents extensions={many} members={[]} onChange={onChange} />
        </div>
      </I18nProvider>,
    );

    await waitFor(() => expect(screen.getByRole('heading', { name: 'Available' })).toBeInTheDocument());
    fireEvent.change(screen.getByPlaceholderText(/Name, number/), { target: { value: '1001-1003' } });
    expect((screen.getByRole('checkbox', { name: /1001/ }) as HTMLInputElement).checked).toBe(true);
    expect((screen.getByRole('checkbox', { name: /1003/ }) as HTMLInputElement).checked).toBe(true);
    fireEvent.click(screen.getByRole('button', { name: 'Add selected (3)' }));
    const next = onChange.mock.calls[0]?.[0] as Array<{ extension_id: string }>;
    expect(next.map((row) => row.extension_id)).toEqual(['e1', 'e2', 'e3']);
    unmount();
    vi.unstubAllGlobals();
  });
});
