import { describe, expect, it } from 'vitest';
import { moveWaitingIndex, parseQueueTimestamp, waitSecondsSince } from './waitingCallers';

describe('moveWaitingIndex', () => {
  it('moves a caller toward the front', () => {
    expect(moveWaitingIndex(['a', 'b', 'c'], 2, 0)).toEqual(['c', 'a', 'b']);
  });

  it('no-ops on bad indexes', () => {
    expect(moveWaitingIndex(['a', 'b'], 0, 0)).toEqual(['a', 'b']);
    expect(moveWaitingIndex(['a', 'b'], -1, 1)).toEqual(['a', 'b']);
  });
});

describe('parseQueueTimestamp', () => {
  it('treats bare SQL datetimes as UTC (not local)', () => {
    // IST (+05:30) would inflate wait by ~330m if Date.parse used local time.
    expect(parseQueueTimestamp('2026-09-22 10:00:00')).toBe(Date.parse('2026-09-22T10:00:00Z'));
    expect(parseQueueTimestamp('2026-09-22T10:00:00')).toBe(Date.parse('2026-09-22T10:00:00Z'));
  });

  it('keeps explicit Z / offset strings', () => {
    expect(parseQueueTimestamp('2026-09-22T10:00:00Z')).toBe(Date.parse('2026-09-22T10:00:00Z'));
    expect(parseQueueTimestamp('2026-09-22T15:30:00+05:30')).toBe(Date.parse('2026-09-22T10:00:00Z'));
  });
});

describe('waitSecondsSince', () => {
  it('computes wait from joined_at', () => {
    const now = Date.parse('2026-09-22T10:00:30Z');
    expect(waitSecondsSince('2026-09-22T10:00:00Z', now)).toBe(30);
    expect(waitSecondsSince('2026-09-22 10:00:00', now)).toBe(30);
    expect(waitSecondsSince(null, now)).toBe(0);
  });
});
