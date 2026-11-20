import { describe, expect, it } from 'vitest';
import { defaultHomeLayout, mergeHomeLayout, resolveOverlaps } from './portalHomeLayout';

describe('portalHomeLayout', () => {
  it('fills missing tiles from the default board', () => {
    const next = mergeHomeLayout([{ id: 'calls', x: 0, y: 2, w: 6, h: 4 }]);
    expect(next.map((row) => row.id)).toEqual(['status', 'voicemail', 'calls', 'parked']);
    expect(next[2]).toMatchObject({ id: 'calls', x: 0, y: 2, w: 6, h: 4 });
  });

  it('fills parked when a saved home board omits it', () => {
    const next = mergeHomeLayout([
      { id: 'status', x: 0, y: 0, w: 4, h: 8 },
      { id: 'voicemail', x: 4, y: 0, w: 4, h: 5 },
      { id: 'calls', x: 8, y: 0, w: 4, h: 5 },
    ]);
    expect(next.find((row) => row.id === 'parked')).toMatchObject({ id: 'parked', x: 0, y: 8, w: 12, h: 4 });
  });

  it('ignores SystemWatch / admin widget ids', () => {
    const next = mergeHomeLayout([{ id: 'alerts', x: 0, y: 0, w: 6, h: 4 }]);
    expect(next).toEqual(defaultHomeLayout());
  });

  it('pushes an overlapping tile down after a move', () => {
    const moved = resolveOverlaps(
      [
        { id: 'status', x: 0, y: 0, w: 6, h: 4 },
        { id: 'voicemail', x: 0, y: 0, w: 6, h: 4 },
        { id: 'calls', x: 6, y: 0, w: 6, h: 4 },
      ],
      'status',
    );
    expect(moved.find((row) => row.id === 'voicemail')?.y).toBe(4);
  });
});
