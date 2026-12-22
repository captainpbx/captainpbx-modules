import { api } from '@captaincore/api';
import { I18nProvider } from '@captaincore/i18n';
import { ToastProvider, ViewOnlyProvider } from '@captaincore/ui';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import en from '../i18n/en.json';
import readyAgi from '../templates/agi.json';
import readyDialplan from '../templates/dialplan.json';
import { AgiScriptsPage, DialplanPage } from './ItemsPage';
import { contextBlanks, exportTemplate, findCodeCandidates, importTemplate, withCodeBlanks, type Template } from './forge';
import { draftOf, emptyForm, formFromTemplate, languageOf, LANGUAGES, SOUNDS, withAnswer, type Item } from './items';

vi.mock('@captaincore/api', async () => ({
  ...(await vi.importActual<typeof import('@captaincore/api')>('@captaincore/api')),
  api: vi.fn(),
}));
vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ locale: 'en', catalogs: { captainforge: en } }))));

const words = en as Record<string, string>;
const lines = (list: unknown[]): Template[] => (list as Array<Template & { text: string | string[] }>).map((x) => ({ ...x, text: Array.isArray(x.text) ? x.text.join('\n') : x.text }));
const ready = { agi: lines(readyAgi), dialplan: lines(readyDialplan) };
const ID = '01HZZZZZZZZZZZZZZZZZZZZZZZ';
let items: Item[];
let answers: object[];
const sent = (method: string, end = '') => vi.mocked(api).mock.calls.filter((c) => c[0] === method && c[1].endsWith(end)).map((c) => c[2] as Record<string, unknown>);

beforeEach(() => {
  items = [];
  answers = [];
  vi.mocked(api).mockImplementation(async (method, url, body) => {
    const ok = (data: object) => ({ ok: true, status: 200, data: data as Record<string, unknown> });
    const kind = url.split('/')[4] as 'agi' | 'dialplan';
    if (url.includes('/templates?part=')) return ok({ ready: ready[url.endsWith('agi') ? 'agi' : 'dialplan'], own: [] });
    if (url.endsWith('/fill')) return ok({ file: 'dialplan', text: '[my-pin]\nexten => s,1,Return()', results: ['ok', 'wrong'] });
    if (url.endsWith('/agi/try')) return ok({ state: 'ok', result: 'gold', reason: '', refused: 0, ms: 184, log: [{ ms: 3, kind: 'request', text: 'GET https://a' }], values: { balance: '125' } });
    if (method === 'GET' && url.endsWith(kind)) {
      const list = items.map((x) => ({ ...x, organizations: x.organizations.length }));
      return ok({ items: list, organizations: [{ id: 'o1', name: 'Acme' }, { id: 'o2', name: 'Bolt' }], languages: ['python', 'php', 'shell'] });
    }
    if (method === 'GET') return ok({ item: items[0] });
    const next = answers.shift() as { http?: number } | undefined;
    if (next?.http) return { ok: false, status: next.http, data: next as Record<string, unknown> };
    if (!next) items = [{ ...(body as unknown as Item), id: ID, version: 1, has_secret: Boolean(body?.secret), saved_by: 'admin', updated_at: null, used_by: [], previous: null }];
    return ok(next ?? { status: 'applied', id: ID, problems: [], warnings: [] });
  });
});

afterEach(() => {
  cleanup();
  vi.mocked(api).mockReset();
});

async function show(page: 'agi' | 'dialplan', viewOnly = false): Promise<void> {
  render(
    <I18nProvider locale="en">
      <ToastProvider>
        <ViewOnlyProvider value={viewOnly}>{page === 'agi' ? <AgiScriptsPage /> : <DialplanPage />}</ViewOnlyProvider>
      </ToastProvider>
    </I18nProvider>,
  );
  await screen.findByText(words[`page.lede.${page}`] ?? '');
  await waitFor(() => expect(document.querySelector('.ax-spinner')).toBeNull());
}
const click = async (name: string | RegExp) => fireEvent.click(await screen.findByRole('button', { name }));
const type = (label: string, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } });

it('makes a web script, tries it, takes over the answer, and saves', async () => {
  await show('agi');
  await click('New script');
  await click(/^Ask my web system/);
  type('Name', 'Check customer');
  type('Web address', 'https://crm.example.com/find?phone=');
  await click("Caller's number");
  expect(screen.getByLabelText<HTMLInputElement>('Web address').value).toContain('{caller}');
  await click('Run');
  await screen.findByText('Answer: gold');
  expect(screen.getByText('184 ms')).toBeTruthy();
  expect(sent('POST', '/try')[0]).toMatchObject({ way: 'web', caller: '2125550147' });
  await click('Add "gold" to the answers');
  // Typed, but Add was not clicked.
  type('New answer, such as vip', 'silver');
  await click('Save and apply');
  await screen.findByRole('heading', { level: 1, name: 'Check customer' });
  expect(sent('POST', '/agi')[0]).toMatchObject({ name: 'Check customer', results: ['gold', 'silver'], everyone: true });
  expect(sent('POST', '/agi')[0]).not.toHaveProperty('version');
});

it('starts own code with an example that works and offers only installed languages', async () => {
  await show('agi');
  await click('New script');
  await click(/^Write or upload a script/);
  expect(screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Script' }).value).toContain('SET VARIABLE RESULT');
  expect(screen.getByRole<HTMLOptionElement>('option', { name: 'Perl' }).disabled).toBe(true);
  expect(screen.getByRole<HTMLOptionElement>('option', { name: 'PHP' }).disabled).toBe(false);
});

it('asks for the password before dialplan is saved, then shows problems by line', async () => {
  answers = [
    { http: 422, fields: { password: ['This is not your password.'] } },
    { status: 'blocked', problems: [{ code: 'unknown_app', line: 2, name: 'Sett' }], warnings: [] },
    { status: 'warning', problems: [], warnings: [{ code: 'no_return', line: 0, name: '' }] },
  ];
  await show('dialplan');
  await click('Use a template');
  await click(/^Ask for a PIN/);
  await click('Use this');
  expect(await screen.findByRole('heading', { level: 1, name: 'New dialplan' })).toBeTruthy();
  expect(screen.getByLabelText<HTMLInputElement>('Name').value).toBe('Ask for a PIN');
  const save = async (password: string) => {
    fireEvent.click(screen.getAllByRole('button', { name: 'Save and apply' })[0]!);
    const box = await screen.findByRole('dialog');
    fireEvent.change(within(box).getByLabelText('Your password'), { target: { value: password } });
    fireEvent.click(within(box).getByRole('button', { name: 'Save and apply' }));
    return box;
  };
  const box = await save('wrong');
  await within(box).findByText('This is not your password.');
  fireEvent.click(within(box).getByRole('button', { name: 'Save and apply' }));
  await screen.findByText('Asterisk does not know Sett. Check the spelling.');
  expect(document.querySelector('.fg-line.is-bad')?.getAttribute('data-line')).toBe('2');
  await save('right');
  await click('Apply anyway');
  await screen.findByRole('heading', { level: 1, name: 'Ask for a PIN' });
  expect(sent('POST', '/dialplan').at(-1)).toMatchObject({ password: 'right', accept_warnings: true, results: ['ok', 'wrong'] });
});

it('changes who can use it, and lets a demo user only look', async () => {
  items = [{ ...emptyForm('digits'), id: ID, name: 'PIN', version: 3, has_secret: false, saved_by: 'admin', updated_at: null, used_by: [{ organization_id: 'o1', organization: 'Acme', place: 'IVR: Main' }], previous: { name: 'Old PIN' } }];
  await show('agi');
  await click('PIN');
  await screen.findByText('IVR: Main');
  fireEvent.click(screen.getByRole('switch'));
  fireEvent.click(screen.getByLabelText('Bolt'));
  await click('Load the earlier version');
  await click('Save and apply');
  await waitFor(() => expect(sent('PUT', ID)[0]).toMatchObject({ version: 3, name: 'Old PIN', everyone: false, organizations: ['o2'] }));
  cleanup();
  await show('agi', true);
  await click('Old PIN');
  const save = await screen.findByRole<HTMLButtonElement>('button', { name: 'Save and apply' });
  expect([save.disabled, screen.getByRole<HTMLButtonElement>('button', { name: 'Run' }).disabled, screen.getByRole<HTMLButtonElement>('button', { name: 'Delete' }).disabled]).toEqual([true, true, true]);
});

it('turns own scripts and dialplan into templates without their secrets', () => {
  const plan = '[gate]\nexten => s,1,Goto(gate-open,s,1)\n[gate-open]\nexten => s,1,SendDTMF(5512)\n same => n,Return() ; 9999';
  const text = contextBlanks(plan);
  expect(text).toContain('[{{context}}]\nexten => s,1,Goto({{context}}-gate-open,s,1)\n[{{context}}-gate-open]');
  const found = findCodeCandidates(text, 'dialplan');
  expect(found.map((x) => x.value)).toEqual(['5512']);
  expect(withCodeBlanks(text, found)).toContain('SendDTMF({{number}})');

  const code = 'API_TOKEN = "abc123"\nURL = "https://crm.example.com/x"\nlimit = 5000\nprint("hello")';
  const values = findCodeCandidates(code, 'agi');
  expect(values.map((x) => [x.name, x.value, x.suggested])).toEqual([['address', 'https://crm.example.com/x', true], ['api_token', 'abc123', true], ['limit', '5000', false]].sort((a, b) => values.findIndex((v) => v.value === a[1]) - values.findIndex((v) => v.value === b[1])));
  expect(withCodeBlanks(code, values)).toBe('API_TOKEN = "{{api_token}}"\nURL = "{{address}}"\nlimit = {{limit}}\nprint("hello")');

  const pin = draftOf({ ...emptyForm('digits'), settings: { check: 'list', codes: ['4321'], min: 4 }, secret: 'k' });
  expect(pin.text).not.toContain('4321');
  const back = importTemplate(exportTemplate({ ...pin, name: 'P' }, 'agi'), 'agi');
  expect(importTemplate(exportTemplate(pin, 'agi'), 'dialplan')).toBeNull();
  expect(formFromTemplate(back!.file, back!.text, back!.results ?? [], 'P')).toMatchObject({ way: 'digits', settings: { check: 'list', min: 4 }, results: ['nothing'] });
  expect(formFromTemplate('web', 'broken', [], '')).toBeNull();
});

it('knows the language of a file and what an answer may be', () => {
  expect([languageOf('a.agi', '#!/usr/bin/env python3\n'), languageOf('a.agi', '#!/bin/bash\n'), languageOf('a', '<?php'), languageOf('x.pl', 'use strict;'), languageOf('x.txt', 'hi')]).toEqual(['python', 'shell', 'php', 'perl', null]);
  expect([withAnswer(['vip'], 'VIP'), withAnswer([], 'past due'), withAnswer([], 'failed'), withAnswer(['a'], ' b ')]).toEqual([null, null, null, ['a', 'b']]);
});

it('has words for everything that is offered', () => {
  const need = [
    ...[...ready.agi, ...ready.dialplan].filter((x) => !x.starter).flatMap((x) => [`tpl.${x.id}`, `tpl.${x.id}.about`, ...x.fields.flatMap((f) => [`tpl.${x.id}.${f.name}`, `tpl.${x.id}.${f.name}.help`])]),
    ...LANGUAGES.map((x) => `language.${x}`),
    ...SOUNDS.map((x) => `sound.${x}`),
    ...['bad_text', 'block_comment', 'directive', 'bad_context', 'context_taken', 'context_twice', 'no_context', 'no_exten', 'not_dialplan', 'brackets', 'unknown_app', 'no_start', 'no_return'].map((x) => `problem.${x}`),
  ];
  expect(need.filter((key) => !words[key])).toEqual([]);
});
