import { describe, expect, it } from 'vitest';
import { EMPTY_CHECK, GIVE_UP_MS, nextCheck, readAudio, verdict } from './audioCheck';

const inbound = { type: 'inbound-rtp', kind: 'audio', packetsReceived: 200 };
const heard = { type: 'remote-inbound-rtp', kind: 'audio', roundTripTime: 0.024 };
const mic = (audioLevel: number) => ({ type: 'media-source', kind: 'audio', audioLevel });

describe('audio check', () => {
  it('reads both directions, the microphone and the delay', () => {
    expect(readAudio([inbound, heard, mic(0.2), { type: 'inbound-rtp', kind: 'video', packetsReceived: 9 }])).toEqual({
      mic: 0.2,
      received: 200,
      heard: true,
      delayMs: 24,
    });
  });

  it('says good only when both directions work and the microphone was heard', () => {
    const quiet = nextCheck(EMPTY_CHECK, readAudio([inbound, heard, mic(0)]), 6000);
    expect(verdict(quiet)).toBe('mic');
    const spoke = nextCheck(quiet, readAudio([inbound, heard, mic(0.3)]), 7000);
    expect(verdict(spoke)).toBe('good');
    expect(verdict(nextCheck(spoke, readAudio([mic(0)]), 30_000))).toBe('good');
  });

  it('names the direction that has no sound, but not too early', () => {
    const at = (rows: Array<Record<string, unknown>>, ms: number) => verdict(nextCheck(EMPTY_CHECK, readAudio(rows), ms));
    expect(at([], 3000)).toBe('checking');
    expect(at([mic(0.1)], GIVE_UP_MS)).toBe('none');
    expect(at([inbound, mic(0.1)], GIVE_UP_MS)).toBe('up');
    expect(at([heard, mic(0.1)], GIVE_UP_MS)).toBe('down');
  });

  it('does not blame the microphone when the browser does not report it', () => {
    expect(verdict(nextCheck(EMPTY_CHECK, readAudio([inbound, heard]), 6000))).toBe('good');
  });
});
