import { I18nProvider } from '@captaincore/i18n';
import { api } from '@captaincore/api';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { AgentWizard } from './AgentWizard';
import { newAgent } from './agentNew';
import type { Options } from './agentTypes';

vi.mock('@captaincore/api', async () => ({
  ...(await vi.importActual<typeof import('@captaincore/api')>('@captaincore/api')),
  api: vi.fn(async (_method: string, _path: string, body: object) => ({ ok: true, data: { agent: { id: 'a1', ...body } } })),
}));

vi.stubGlobal('fetch', vi.fn(async () => new Response('{}', { status: 404 })));

const options: Options = {
  presets: { balanced: { repeat_calls: 5, off_topic: 2, abuse: 1, trick: 2, spam: true, threat: true, silent: 'else', blocked: 'fallback', wrap_seconds: 60 } },
  ready: true,
  voices: [{ id: 'v1', label: 'Anna', language: 'en' }],
  texts: { en: { greeting: 'Hello', again: 'Welcome back', warning: 'Be polite', wrap: 'One minute', lines: { hold: 'One moment' } } },
  prompt: 'You are the receptionist.',
  categories: [{ type: 'queue', label: 'Queues', requires_target: true, targets: [{ id: 'q1', label: '700 Support' }] }],
};
const STEPS = ['Voice', 'Your business', 'People', 'Instructions', 'Notes and memory', 'Protection'];
const sent = () => vi.mocked(api).mock.calls.at(-1) as unknown as [string, string, Record<string, unknown>];
const button = (name: string) => screen.getByRole('button', { name });

function fieldsPerStep(): string[][] {
  return STEPS.map((name) => {
    fireEvent.click(button(name));
    return [...document.querySelectorAll('label')].map((l) => l.textContent ?? '');
  });
}

describe('AgentWizard', () => {
  afterEach(() => {
    cleanup();
    vi.mocked(api).mockClear();
  });

  it('shows the same steps and fields for a new and an existing agent', async () => {
    render(<I18nProvider><AgentWizard options={options} onClose={() => undefined} onSaved={() => undefined} /></I18nProvider>);
    await screen.findByRole('button', { name: 'Voice' });
    const fresh = fieldsPerStep();
    cleanup();
    // As stored: teams without a destination were not saved.
    const agent = { ...newAgent(options, (k) => k), id: 'a1', transfers: [] };
    render(<I18nProvider><AgentWizard agent={agent} options={options} onClose={() => undefined} onSaved={() => undefined} /></I18nProvider>);
    await screen.findByRole('button', { name: 'Voice' });
    const edit = fieldsPerStep();
    expect(edit).toEqual(fresh);
    expect(fresh.every((labels) => labels.length > 0)).toBe(true);
  });

  it('names the real destination of silent and blocked callers', async () => {
    const agent = { ...newAgent(options, (k) => k), id: 'a1', fallback: { type: 'queue', id: 'q1', arg: null } };
    render(<I18nProvider><AgentWizard agent={agent} options={options} onClose={() => undefined} onSaved={() => undefined} /></I18nProvider>);
    fireEvent.click(await screen.findByRole('button', { name: 'Protection' }));
    const results = () => [...document.querySelectorAll('.cai-outcomes li')].map((li) => li.textContent);
    expect(results()[1]).toBe('Blocked caller: the call goes to 700 Support (Queues).');
    fireEvent.change(screen.getByLabelText(/^Blocked caller/), { target: { value: 'hangup' } });
    expect(results()[1]).toBe('Blocked caller: the call ends.');
    expect(results()[0]).toMatch(/goes to 700 Support \(Queues\)\.$/);
    fireEvent.change(screen.getByLabelText(/^Caller says nothing/), { target: { value: 'blocked' } });
    expect(results()[0]).toMatch(/the call ends\.$/);
  });

  it('creates a complete agent from the people step', async () => {
    render(<I18nProvider><AgentWizard options={options} onClose={() => undefined} onSaved={() => undefined} /></I18nProvider>);
    await screen.findByRole('button', { name: 'Next' });
    expect(screen.queryByRole('button', { name: 'Create agent' })).toBeNull();
    fireEvent.click(button('Next'));
    fireEvent.click(button('Next'));
    fireEvent.click(button('Create agent'));
    await waitFor(() => expect(api).toHaveBeenCalled());
    const [method, , body] = sent();
    expect(method).toBe('POST');
    expect(body).toMatchObject({ voice: 'v1', prompt: options.prompt, fallback: { type: 'queue', id: 'q1' }, protection: { preset: 'balanced' } });
    expect(body.faqs).toHaveLength(5);
  });

  it('saves an existing agent from any step and keeps changes made on others', async () => {
    const agent = { ...newAgent(options, (k) => k), id: 'a1' };
    render(<I18nProvider><AgentWizard agent={agent} options={options} onClose={() => undefined} onSaved={() => undefined} /></I18nProvider>);
    fireEvent.click(await screen.findByRole('button', { name: 'Instructions' }));
    fireEvent.change(screen.getByDisplayValue(options.prompt), { target: { value: 'Be brief.' } });
    fireEvent.click(button('Voice'));
    fireEvent.click(button('Save agent'));
    await waitFor(() => expect(api).toHaveBeenCalled());
    const [method, path, body] = sent();
    expect([method, path, body.prompt]).toEqual(['PUT', '/api/v1/captainai/tenant/agents/a1', 'Be brief.']);
  });
});
