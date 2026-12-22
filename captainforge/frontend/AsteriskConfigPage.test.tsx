import { api } from '@captaincore/api';
import { I18nProvider } from '@captaincore/i18n';
import { ToastProvider, ViewOnlyProvider } from '@captaincore/ui';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import en from '../i18n/en.json';
import ready from '../templates/config.json';
import { AsteriskConfigPage } from './AsteriskConfigPage';
import { fillText, findCandidates, importTemplate, exportTemplate, withBlanks, type Target, type Template } from './forge';

vi.mock('@captaincore/api', async () => ({
  ...(await vi.importActual<typeof import('@captaincore/api')>('@captaincore/api')),
  api: vi.fn(),
}));
vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ locale: 'en', catalogs: { captainforge: en } }))));

const targets: Target[] = [
  { id: 'trunk-acme-1', kind: 'trunk', label: 'Northwind', organization: 'Acme' },
  { id: 'trunk-acme-2', kind: 'trunk', label: 'Backup', organization: 'Acme' },
  { id: '1001@acme.test', kind: 'phone', label: '1001 Ann', organization: 'Acme' },
];
const words = en as Record<string, string>;
let stored: Record<string, { contents: string; version: number }>;
let answer: object;
let own: Template[];
const sent = (method: string) => vi.mocked(api).mock.calls.filter((c) => c[0] === method);
const editor = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: /_custom\.conf$/ });

beforeEach(() => {
  stored = { pjsip: { contents: '[trunk-acme-1](+type=endpoint)\ntimers=no', version: 2 } };
  answer = { status: 'applied', problems: [], warnings: [] };
  own = [];
  vi.mocked(api).mockImplementation(async (method, url, body) => {
    const ok = (data: object) => ({ ok: true, status: 200, data: data as Record<string, unknown> });
    const file = url.split('/')[5] ?? '';
    if (url.endsWith('/config')) {
      const files = Object.keys(stored);
      return ok({ files: files.map((f) => ({ file: f, left_out: 0, saved_by: 'admin', updated_at: null })), available: ['pjsip', 'rtp', 'logger'].filter((f) => !files.includes(f)) });
    }
    if (url.includes('/templates') && !url.endsWith('/fill') && method === 'GET') {
      return ok({ ready, own, targets });
    }
    if (url.endsWith('/fill')) {
      const x = [...(ready as Template[]), ...own].find((y) => url.includes(`/${y.id}/`)) as Template;
      return ok({ file: x.file, text: fillText(x, (body as { values: Record<string, string> }).values, targets) });
    }
    if (method === 'PUT' && (answer as { status: string }).status === 'applied') {
      stored[file] = { contents: String(body?.contents), version: (stored[file]?.version ?? 1) + 1 };
    }
    if (method === 'GET') {
      const s = stored[file] ?? { contents: '', version: 0 };
      return ok({ file, ...s, can_undo: s.version > 1, problems: [], ours: '[1001@acme.test]\ntype=endpoint', saved_by: null, updated_at: null });
    }
    return ok(answer);
  });
});

afterEach(() => {
  cleanup();
  vi.mocked(api).mockReset();
});

function show(viewOnly = false) {
  render(<I18nProvider><ToastProvider><ViewOnlyProvider value={viewOnly}><AsteriskConfigPage /></ViewOnlyProvider></ToastProvider></I18nProvider>);
}

describe('Asterisk Config page', () => {
  it('starts from a template when there is nothing yet', async () => {
    stored = {};
    show();
    fireEvent.click(await screen.findByRole('button', { name: 'Use a template' }));
    fireEvent.click(screen.getByRole('button', { name: /Calls drop after/ }));
    fireEvent.change(screen.getByRole('combobox', { name: 'For' }), { target: { value: '*trunks' } });
    const preview = screen.getByRole('region', { name: /will be added to pjsip_custom/ });
    expect(preview.textContent).toContain('[trunk-acme-1]');
    expect(preview.textContent).toContain('[trunk-acme-2]');
    fireEvent.click(screen.getByRole('button', { name: 'Add' }));
    expect((await screen.findByRole<HTMLTextAreaElement>('textbox', { name: 'pjsip_custom.conf' })).value).toContain('timers=no');
    expect(sent('PUT')).toHaveLength(0);
    fireEvent.click(screen.getByRole('button', { name: 'Save and apply' }));
    await screen.findByText('Tested, saved and live');
    expect(sent('PUT')[0]?.[2]).toMatchObject({ version: 0, accept_warnings: false });
  });

  it('marks the wrong line and keeps the typed text', async () => {
    show();
    await screen.findByRole('textbox', { name: 'pjsip_custom.conf' });
    answer = { status: 'blocked', problems: [{ code: 'unknown_option', line: 2, name: 'timerz', text: '' }, { code: 'phone_lost', line: 0, name: 'trunk-acme-1', text: '' }], warnings: [] };
    fireEvent.change(editor(), { target: { value: '[trunk-acme-1](+type=endpoint)\ntimerz=no' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save and apply' }));
    const alert = await screen.findByRole('alert');
    expect(alert.textContent).toContain('Line 2: Asterisk does not know the setting timerz');
    expect(alert.textContent).toContain('Northwind (trunk-acme-1) would stop working');
    expect(document.querySelector('.fg-line.is-bad')?.getAttribute('data-line')).toBe('2');
    expect(editor().value).toContain('timerz');
  });

  it('asks before it applies something Asterisk remarks on', async () => {
    show();
    await screen.findByRole('textbox', { name: 'pjsip_custom.conf' });
    answer = { status: 'warning', problems: [], warnings: [{ code: 'asterisk', line: 1, name: '', text: 'odd' }] };
    fireEvent.change(editor(), { target: { value: '[a]' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save and apply' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Apply anyway' }));
    await waitFor(() => expect(sent('PUT').at(-1)?.[2]).toMatchObject({ accept_warnings: true }));
  });

  it('asks before unsaved text is left', async () => {
    stored.rtp = { contents: '[general]', version: 2 };
    show();
    await screen.findByRole('textbox', { name: 'pjsip_custom.conf' });
    fireEvent.change(editor(), { target: { value: 'x' } });
    fireEvent.click(screen.getByRole('button', { name: /^rtp_custom/ }));
    fireEvent.click(await screen.findByRole('button', { name: 'Leave without saving' }));
    await screen.findByRole('textbox', { name: 'rtp_custom.conf' });
  });

  it('saves own work as a template without the ticked values', async () => {
    show();
    await screen.findByRole('textbox', { name: 'pjsip_custom.conf' });
    fireEvent.click(screen.getByRole('button', { name: 'Save as my template' }));
    const dialog = within(await screen.findByRole('dialog'));
    fireEvent.change(dialog.getByRole('textbox', { name: 'Name' }), { target: { value: 'Mine' } });
    fireEvent.click(dialog.getByRole('button', { name: 'Save template' }));
    await waitFor(() => expect(sent('POST')).toHaveLength(1));
    expect(sent('POST')[0]?.[2]).toMatchObject({ name: 'Mine', file: 'pjsip', text: '[{{who}}](+type=endpoint)\ntimers=no', fields: [{ name: 'who', type: 'target', label: 'For which trunk or phone?' }] });
  });

  it('only shows things to a view-only admin', async () => {
    show(true);
    expect((await screen.findByRole<HTMLTextAreaElement>('textbox', { name: 'pjsip_custom.conf' })).readOnly).toBe(true);
    for (const name of ['Save and apply', 'Undo last change', 'Add an empty file', 'Save as my template']) {
      expect(screen.getByRole<HTMLButtonElement>('button', { name }).disabled, name).toBe(true);
    }
    fireEvent.click(screen.getByRole('button', { name: 'Show' }));
    expect(screen.getByRole('region', { name: 'pjsip.conf' }).textContent).toContain('type=endpoint');
  });
});

describe('templates', () => {
  it('has words and help for every ready-made template', () => {
    for (const x of ready as Template[]) {
      expect(words[`tpl.${x.id}`], x.id).toBeTruthy();
      expect(words[`tpl.${x.id}.about`], x.id).toBeTruthy();
      for (const f of x.fields) {
        expect(words[`tpl.${x.id}.${f.name}`], `${x.id} ${f.name}`).toBeTruthy();
        expect(words[`tpl.${x.id}.${f.name}.help`], `${x.id} ${f.name}`).toBeTruthy();
      }
    }
  });

  it('suggests secrets and phones as blanks, and never keeps a ticked value', () => {
    const text = '[1001@acme.test](+type=endpoint)\nmax_audio_streams = 2 ; two\n[a]\ntype=auth\npassword=s3cret\n[b]\npassword=s3cret';
    const found = findCandidates(text, targets);
    expect(found.filter((c) => c.suggested).map((c) => c.name)).toEqual(['who', 'password']);
    expect(withBlanks(text, found)).toBe('[{{who}}](+type=endpoint)\nmax_audio_streams = {{max_audio_streams}} ; two\n[a]\ntype=auth\npassword={{password}}\n[b]\npassword={{password}}');
  });

  it('reads back what it exports and refuses other files', () => {
    const draft = { name: 'A', description: 'B', file: 'rtp', text: 'x={{y}}', fields: [{ name: 'y', label: 'Y', type: 'text' as const }] };
    expect(importTemplate(exportTemplate(draft))).toEqual(draft);
    expect(importTemplate('{"a":1}')).toBeNull();
    expect(importTemplate('no')).toBeNull();
  });
});
