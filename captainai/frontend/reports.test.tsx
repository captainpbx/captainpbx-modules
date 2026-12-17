import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';

const calls: string[] = [];
const day = { '2026-12-15': { call: 60, voicemail: 0 }, '2026-12-16': { call: 120, voicemail: 60 } };
const row = { id: 'x', at: '2026-12-16 10:00:00', kind: 'call', party_a: { name: 'Tom Baker', number: '1' }, party_b: { name: '', number: '101' }, person: '', mood: 'negative', status: 'complete', error: '', seconds: 60, text: 'Broken heating', readable: true };
const answers: Array<[string, unknown]> = [
  ['/tenant/status', { entitled: true, used: { transcription: 240, voice_agent: 6000, speech: 0 }, limits: { transcription: 100, voice_agent: 200 }, settings: {} }],
  ['/transcripts/report', { days: 30, count: { call: 2, voicemail: 1 }, seconds: { call: 180, voicemail: 60 }, before: { count: 0, seconds: 0 }, by_day: day, moods: { negative: 1 }, people: [], failed: { failed: 0, capped: 0 }, attention: [row] }],
  ['/tenant/transcripts', { rows: [row], total: 1, page: 1, per_page: 25 }],
];
vi.mock('@captaincore/api', () => ({
  api: (_: string, url: string) => {
    calls.push(url);
    const found = answers.find(([part]) => url.includes(part));
    return Promise.resolve({ ok: found !== undefined, data: found?.[1] ?? {} });
  },
  axFetch: () => Promise.resolve(new Response('{}', { status: 404 })),
  formatApiError: () => 'error',
}));

import { I18nProvider } from '@captaincore/i18n';
import { ToastProvider } from '@captaincore/ui';
import { CaptainAiTenantPage } from './CaptainAiTenantPage';

afterEach(cleanup);

test('the transcription overview shows its own minutes and opens the calls behind a number', async () => {
  render(
    <I18nProvider>
      <ToastProvider>
        <CaptainAiTenantPage />
      </ToastProvider>
    </I18nProvider>,
  );
  await waitFor(() => expect(screen.getByText('Tom Baker')).toBeTruthy());
  expect(document.querySelector('.cai-allow')?.textContent).toContain('4 min');
  expect(document.querySelector('.cai-allow')?.textContent).toContain('96 of 100');
  expect(calls.some((u) => u.includes('speech') || u.includes('voice_agent') || u.includes('/usage'))).toBe(false);

  const negative = [...document.querySelectorAll<HTMLButtonElement>('.cai-shares button')].find((b) => b.textContent?.includes('Negative'));
  fireEvent.click(negative as HTMLButtonElement);
  await waitFor(() => expect(calls.some((u) => u.includes('/tenant/transcripts?') && u.includes('mood=negative'))).toBe(true));
});

test('the list of transcripts is a table with a button for the details, and filters can be cleared', async () => {
  render(
    <I18nProvider>
      <ToastProvider>
        <CaptainAiTenantPage />
      </ToastProvider>
    </I18nProvider>,
  );
  await waitFor(() => expect(document.querySelector('.cai-shares button')).toBeTruthy());
  fireEvent.click(document.getElementById('ax-tab-transcripts') as HTMLElement);
  await waitFor(() => expect(document.querySelector('.cai-list-foot')).toBeTruthy());
  calls.length = 0;
  fireEvent.change(document.querySelectorAll('.cai-filters select')[0], { target: { value: 'own' } });
  fireEvent.change(document.querySelector('.cai-filters input[type=date]') as HTMLElement, { target: { value: '2026-12-01' } });
  await waitFor(() => expect(calls.some((u) => u.includes('from=2026-12-01'))).toBe(true));
  fireEvent.change(document.querySelector('.cai-list-foot select') as HTMLElement, { target: { value: '50' } });
  await waitFor(() => expect(calls.some((u) => u.includes('per_page=50'))).toBe(true));
  fireEvent.click(screen.getByText('Clear filters'));
  await waitFor(() => expect(calls.at(-1)).toContain('from=&to='));
  expect(document.querySelector('.cai-filters input[type=date]')).toBeNull();

  fireEvent.click(document.querySelector('.cai-calls td.cai-calls__open button') as HTMLElement);
  await waitFor(() => expect(calls.some((u) => u.includes('/conversations/x'))).toBe(true));
});
