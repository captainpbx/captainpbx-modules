import { describe, expect, it } from 'vitest';
import { blfLamp, blfLampTitle, mergeBlfPresence } from './usePortalPresence';

describe('blfLamp', () => {
  it('blinks only while talk is ringing; answer is solid in-call', () => {
    expect(blfLamp({ talk: 'ringing', state: 'busy' })).toBe('ringing');
    expect(blfLamp({ talk: 'inuse', state: 'busy' })).toBe('inuse');
    expect(blfLamp({ talk: 'hold', state: 'busy' })).toBe('inuse');
    expect(blfLamp({ talk: 'idle', state: 'available' })).toBe('available');
    expect(blfLamp({ talk: 'idle', state: 'dnd' })).toBe('dnd');
  });

  it('never keeps blinking from presence state once talk is answered or idle', () => {
    expect(blfLamp({ talk: 'inuse', state: 'ringing' })).toBe('inuse');
    expect(blfLamp({ talk: 'idle', state: 'ringing' })).toBe('available');
    expect(blfLamp({ talk: 'idle', state: 'busy' })).toBe('busy');
  });

  it('ignores ringing presence without talk (stale)', () => {
    expect(blfLamp({ state: 'ringing' })).toBe('available');
    expect(blfLamp({ state: 'busy' })).toBe('busy');
  });
});

describe('mergeBlfPresence', () => {
  it('keeps snapshot talk when the live snap has no talk yet', () => {
    const merged = mergeBlfPresence({ state: 'available' }, { state: 'available', talk: 'ringing' });
    expect(merged?.talk).toBe('ringing');
    expect(blfLamp(merged)).toBe('ringing');
  });

  it('lets an explicit idle talk clear a stale in-call snapshot', () => {
    const merged = mergeBlfPresence({ state: 'available', talk: 'idle' }, { talk: 'inuse', state: 'busy' });
    expect(merged?.talk).toBe('idle');
    expect(blfLamp(merged)).toBe('available');
  });

  it('answered talk wins over a stale ringing snapshot state', () => {
    const merged = mergeBlfPresence({ talk: 'inuse', state: 'busy' }, { talk: 'ringing', state: 'ringing' });
    expect(blfLamp(merged)).toBe('inuse');
  });
  it('keeps feature DND from favorites when live WS still says available', () => {
    const merged = mergeBlfPresence({ state: 'available', talk: 'idle' }, { state: 'dnd', talk: 'idle' });
    expect(blfLamp(merged)).toBe('dnd');
  });

  it('does not override live in-call talk with snapshot DND', () => {
    const merged = mergeBlfPresence({ state: 'busy', talk: 'inuse' }, { state: 'dnd', talk: 'idle' });
    expect(blfLamp(merged)).toBe('inuse');
  });
});

describe('blfLampTitle', () => {
  const labels = { ringing: 'Ringing', inCall: 'In a call', hold: 'On hold', fallback: 'BLF' };

  it('names ringing and in-call from talk', () => {
    expect(blfLampTitle({ talk: 'ringing' }, labels)).toBe('Ringing');
    expect(blfLampTitle({ talk: 'inuse' }, labels)).toBe('In a call');
    expect(blfLampTitle({ talk: 'hold' }, labels)).toBe('On hold');
    expect(blfLampTitle({ state: 'available', custom_label: 'Desk' }, labels)).toBe('Desk');
  });
});
