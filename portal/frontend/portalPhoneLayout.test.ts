import { describe, expect, it } from 'vitest';
import {
  PHONE_FAV_W,
  PHONE_FIT_ROWS,
  PHONE_LIST_H,
  PHONE_LIST_W,
  PHONE_PAD_H,
  PHONE_PAD_W,
  PHONE_PARK_W,
  PHONE_TOP_H,
  PHONE_VM_H,
  defaultPhoneLayout,
  mergePhoneLayout,
  phoneGridRows,
  resolvePhoneOverlaps,
} from './portalPhoneLayout';

describe('portalPhoneLayout', () => {
  it('defaults to a dial pad with favorites and parked on top, voicemail beside the pad, recents full width', () => {
    const next = defaultPhoneLayout();
    expect(next).toEqual([
      { id: 'pad', x: 0, y: 0, w: PHONE_PAD_W, h: PHONE_PAD_H },
      { id: 'favorites', x: PHONE_PAD_W, y: 0, w: PHONE_FAV_W, h: PHONE_TOP_H },
      { id: 'parked', x: PHONE_PAD_W + PHONE_FAV_W, y: 0, w: PHONE_PARK_W, h: PHONE_TOP_H },
      { id: 'voicemail', x: PHONE_PAD_W, y: PHONE_TOP_H, w: PHONE_LIST_W, h: PHONE_VM_H },
      { id: 'recents', x: 0, y: PHONE_PAD_H, w: 12, h: PHONE_LIST_H },
    ]);
    expect(phoneGridRows(next)).toBe(PHONE_PAD_H + PHONE_LIST_H);
    expect(PHONE_FIT_ROWS).toBe(PHONE_PAD_H);
  });

  it('fills missing phone tiles from the default board', () => {
    const next = mergePhoneLayout([{ id: 'recents', x: 0, y: 2, w: 6, h: 5 }]);
    expect(next.map((row) => row.id)).toEqual(['pad', 'favorites', 'parked', 'voicemail', 'recents']);
    expect(next.find((row) => row.id === 'recents')).toMatchObject({ id: 'recents', x: 0, y: 2, w: 6, h: 5 });
    expect(next.find((row) => row.id === 'voicemail')).toMatchObject({
      id: 'voicemail',
      x: PHONE_PAD_W,
      y: 7,
      w: PHONE_LIST_W,
      h: PHONE_VM_H,
    });
    expect(next.find((row) => row.id === 'parked')).toMatchObject({
      id: 'parked',
      x: PHONE_PAD_W + PHONE_FAV_W,
      y: 0,
      w: PHONE_PARK_W,
      h: PHONE_TOP_H,
    });
  });

  it('upgrades the old full-width recents stock board to the fitted layout', () => {
    const next = mergePhoneLayout([
      { id: 'pad', x: 0, y: 0, w: 6, h: 8 },
      { id: 'favorites', x: 6, y: 0, w: 6, h: 8 },
      { id: 'recents', x: 0, y: 8, w: 12, h: 8 },
    ]);
    expect(next).toEqual(defaultPhoneLayout());
  });

  it('upgrades the previous equal 2×2 board', () => {
    const next = mergePhoneLayout([
      { id: 'pad', x: 0, y: 0, w: 6, h: 6 },
      { id: 'favorites', x: 6, y: 0, w: 6, h: 6 },
      { id: 'recents', x: 0, y: 6, w: 6, h: 6 },
      { id: 'voicemail', x: 6, y: 6, w: 6, h: 6 },
    ]);
    expect(next).toEqual(defaultPhoneLayout());
  });

  it('upgrades the stacked-right board to the default board', () => {
    const next = mergePhoneLayout([
      { id: 'pad', x: 0, y: 0, w: 5, h: 12 },
      { id: 'favorites', x: 5, y: 0, w: 7, h: 4 },
      { id: 'recents', x: 5, y: 4, w: 7, h: 4 },
      { id: 'voicemail', x: 5, y: 8, w: 7, h: 4 },
      { id: 'parked', x: 0, y: 12, w: 12, h: 4 },
    ]);
    expect(next).toEqual(defaultPhoneLayout());
  });

  it('restores parked and voicemail into the default slots when an untouched older board has tiles missing', () => {
    const next = mergePhoneLayout([
      { id: 'pad', x: 0, y: 0, w: 4, h: 9 },
      { id: 'favorites', x: 4, y: 0, w: 3, h: 4 },
      { id: 'recents', x: 0, y: 9, w: 12, h: 4 },
    ]);
    expect(next).toEqual(defaultPhoneLayout());
  });

  it('keeps a user-arranged board and only fills voicemail', () => {
    const saved = [
      { id: 'pad', x: 0, y: 0, w: 5, h: 7 },
      { id: 'favorites', x: 5, y: 0, w: 7, h: 7 },
      { id: 'recents', x: 0, y: 7, w: 12, h: 5 },
    ];
    const next = mergePhoneLayout(saved);
    expect(next.find((row) => row.id === 'pad')).toMatchObject(saved[0]);
    expect(next.find((row) => row.id === 'recents')).toMatchObject(saved[2]);
    expect(next.find((row) => row.id === 'voicemail')).toMatchObject({
      id: 'voicemail',
      x: PHONE_PAD_W,
      y: 12,
      w: PHONE_LIST_W,
      h: PHONE_VM_H,
    });
    expect(next.find((row) => row.id === 'parked')).toMatchObject({
      id: 'parked',
      x: 0,
      y: 12 + PHONE_VM_H,
      w: 12,
      h: PHONE_LIST_H,
    });
  });

  it('ignores home / admin widget ids', () => {
    const next = mergePhoneLayout([{ id: 'status', x: 0, y: 0, w: 6, h: 4 }]);
    expect(next).toEqual(defaultPhoneLayout());
  });

  it('slides an overlapping tile beside the pad when there is room', () => {
    const moved = resolvePhoneOverlaps(
      [
        { id: 'pad', x: 0, y: 0, w: 6, h: 4 },
        { id: 'favorites', x: 0, y: 0, w: 6, h: 4 },
        { id: 'recents', x: 6, y: 0, w: 6, h: 4 },
        { id: 'voicemail', x: 6, y: 4, w: 6, h: 4 },
      ],
      'pad',
    );
    expect(moved.find((row) => row.id === 'favorites')).toMatchObject({ x: 6, y: 0, w: 6 });
    expect(moved.find((row) => row.id === 'recents')?.y).toBeGreaterThan(0);
  });

  it('slides and shrinks neighbors when the dial pad grows horizontally', () => {
    const moved = resolvePhoneOverlaps(
      [
        { id: 'pad', x: 0, y: 0, w: 7, h: 12 },
        { id: 'favorites', x: 5, y: 0, w: 7, h: 4 },
        { id: 'recents', x: 5, y: 4, w: 7, h: 4 },
        { id: 'voicemail', x: 5, y: 8, w: 7, h: 4 },
      ],
      'pad',
    );
    expect(moved.find((row) => row.id === 'pad')).toMatchObject({ x: 0, w: 7, h: 12 });
    expect(moved.find((row) => row.id === 'favorites')).toMatchObject({ x: 7, w: 5, y: 0 });
    expect(moved.find((row) => row.id === 'recents')).toMatchObject({ x: 7, w: 5, y: 4 });
    expect(moved.find((row) => row.id === 'voicemail')).toMatchObject({ x: 7, w: 5, y: 8 });
  });
});
