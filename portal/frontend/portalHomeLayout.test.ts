import { describe, expect, it } from 'vitest';
import { defaultHomeLayout, isArranged, mergeHomeLayout, resolveOverlaps } from './portalHomeLayout';

describe('portalHomeLayout', () => {
  it('fills missing tiles from the default board', () => {
    const next = mergeHomeLayout([{ id: 'calls', x: 0, y: 2, w: 6, h: 4 }]);
    expect(next.map((row) => row.id)).toEqual(['status', 'voicemail', 'calls', 'parked']);
    expect(next[2]).toMatchObject({ id: 'calls', x: 0, y: 2, w: 6, h: 4 });
  });

  it('moves a saved first default board to the current default', () => {
    const next = mergeHomeLayout([
      { id: 'status', x: 0, y: 0, w: 4, h: 8 },
      { id: 'voicemail', x: 4, y: 0, w: 4, h: 5 },
      { id: 'calls', x: 8, y: 0, w: 4, h: 5 },
    ]);
    expect(next).toEqual(defaultHomeLayout());
  });

  it('shows the desk until someone arranges the board', () => {
    expect(isArranged(undefined)).toBe(false);
    expect(isArranged([])).toBe(false);
    expect(isArranged(defaultHomeLayout())).toBe(false);
    expect(isArranged(defaultHomeLayout().map((row) => (row.id === 'calls' ? { ...row, w: row.w - 1 } : row)))).toBe(true);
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
