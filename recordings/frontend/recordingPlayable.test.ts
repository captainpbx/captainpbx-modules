import { describe, expect, it } from 'vitest';
import { recordingPlayLabelKey, recordingPlayable } from './recordingPlayable';

describe('recordingPlayable', () => {
  it('hides the player for 0-byte and missed calls', () => {
    expect(recordingPlayable({ status: 'ready', bytes: 0, billsec: 12, disposition: 'ANSWERED' })).toBe(false);
    expect(recordingPlayable({ status: 'ready', bytes: 2048, billsec: 0, disposition: 'NO ANSWER' })).toBe(false);
    expect(recordingPlayable({ status: 'ready', bytes: 2048, billsec: 0, disposition: '' })).toBe(false);
    expect(recordingPlayable({ status: 'empty', bytes: 400, billsec: 8, disposition: 'ANSWERED' })).toBe(false);
  });

  it('shows the player only when ready, sized, and answered', () => {
    expect(recordingPlayable({ status: 'ready', bytes: 2048, billsec: 8, disposition: 'ANSWERED' })).toBe(true);
    expect(recordingPlayable({ playable: false, status: 'ready', bytes: 2048, billsec: 8, disposition: 'ANSWERED' })).toBe(false);
  });

  it('labels empty vs not answered', () => {
    expect(recordingPlayLabelKey({ status: 'ready', bytes: 0, billsec: 0, disposition: 'NO ANSWER' })).toBe('status.empty');
    expect(recordingPlayLabelKey({ status: 'ready', bytes: 2048, billsec: 0, disposition: 'NO ANSWER' })).toBe('status.unanswered');
    expect(recordingPlayLabelKey({ status: 'missing', bytes: 0 })).toBe('status.missing');
  });
});
