export const PHONE_TILE_IDS = ['pad', 'favorites', 'recents', 'voicemail', 'parked'] as const;
export type PhoneTileId = (typeof PHONE_TILE_IDS)[number];

export type PhoneTileLayout = {
  id: PhoneTileId;
  x: number;
  y: number;
  w: number;
  h: number;
};

export const PHONE_GRID_COLS = 12;
export const PHONE_MIN_W = 3;
export const PHONE_MAX_W = 12;
export const PHONE_MIN_H = 3;
export const PHONE_MAX_H = 48;
export const PHONE_MAX_Y = 96;
export const PHONE_PAD_W = 4;
export const PHONE_FAV_W = 3;
export const PHONE_PARK_W = 5;
export const PHONE_LIST_W = PHONE_GRID_COLS - PHONE_PAD_W;
export const PHONE_LIST_H = 4;
export const PHONE_TOP_H = 4;
export const PHONE_VM_H = 3;
export const PHONE_PAD_H = PHONE_TOP_H + PHONE_VM_H;
export const PHONE_FIT_H = PHONE_LIST_H;
export const PHONE_FIT_ROWS = PHONE_PAD_H;

export function defaultPhoneLayout(): PhoneTileLayout[] {
  return [
    { id: 'pad', x: 0, y: 0, w: PHONE_PAD_W, h: PHONE_PAD_H },
    { id: 'favorites', x: PHONE_PAD_W, y: 0, w: PHONE_FAV_W, h: PHONE_TOP_H },
    { id: 'parked', x: PHONE_PAD_W + PHONE_FAV_W, y: 0, w: PHONE_PARK_W, h: PHONE_TOP_H },
    { id: 'voicemail', x: PHONE_PAD_W, y: PHONE_TOP_H, w: PHONE_LIST_W, h: PHONE_VM_H },
    { id: 'recents', x: 0, y: PHONE_PAD_H, w: PHONE_GRID_COLS, h: PHONE_LIST_H },
  ];
}

export function phoneGridRows(items: PhoneTileLayout[]): number {
  const used = items.reduce((max, tile) => Math.max(max, tile.y + tile.h), 0);
  return Math.max(PHONE_FIT_ROWS, used);
}

function clamp(n: number, min: number, max: number): number {
  return Math.min(max, Math.max(min, n));
}

function isPhoneTileId(id: unknown): id is PhoneTileId {
  return typeof id === 'string' && (PHONE_TILE_IDS as readonly string[]).includes(id);
}

function isLegacyStockBoard(byId: Map<PhoneTileId, PhoneTileLayout>): boolean {
  if (byId.has('voicemail') || byId.size !== 3) {
    return false;
  }
  const pad = byId.get('pad');
  const fav = byId.get('favorites');
  const rec = byId.get('recents');
  if (!pad || !fav || !rec) {
    return false;
  }
  const top =
    pad.x === 0 &&
    pad.y === 0 &&
    pad.w === 6 &&
    pad.h === 8 &&
    fav.x === 6 &&
    fav.y === 0 &&
    fav.w === 6 &&
    fav.h === 8;
  const recentsBanner = rec.x === 0 && rec.y === 8 && rec.w === 12 && (rec.h === 8 || rec.h === 6);
  return top && recentsBanner;
}

function isEqualSplitBoard(byId: Map<PhoneTileId, PhoneTileLayout>): boolean {
  const pad = byId.get('pad');
  const fav = byId.get('favorites');
  const rec = byId.get('recents');
  const vm = byId.get('voicemail');
  if (!pad || !fav || !rec || !vm) {
    return false;
  }
  const evenH = pad.h === fav.h && rec.h === vm.h && rec.h === pad.h && (pad.h === 6 || pad.h === 8);
  return (
    evenH &&
    pad.x === 0 &&
    pad.y === 0 &&
    pad.w === 6 &&
    fav.x === 6 &&
    fav.y === 0 &&
    fav.w === 6 &&
    rec.x === 0 &&
    rec.y === pad.h &&
    rec.w === 6 &&
    vm.x === 6 &&
    vm.y === fav.h &&
    vm.w === 6
  );
}

function isStackedRightBoard(byId: Map<PhoneTileId, PhoneTileLayout>): boolean {
  const pad = byId.get('pad');
  const fav = byId.get('favorites');
  const rec = byId.get('recents');
  const vm = byId.get('voicemail');
  if (!pad || !fav || !rec || !vm) {
    return false;
  }
  const parked = byId.get('parked');
  const stacked =
    pad.x === 0 &&
    pad.y === 0 &&
    pad.w === 5 &&
    pad.h === 12 &&
    fav.x === 5 &&
    fav.y === 0 &&
    fav.w === 7 &&
    fav.h === 4 &&
    rec.x === 5 &&
    rec.y === 4 &&
    rec.w === 7 &&
    rec.h === 4 &&
    vm.x === 5 &&
    vm.y === 8 &&
    vm.w === 7 &&
    vm.h === 4;
  const parkedOk =
    parked === undefined || (parked.x === 0 && parked.y === 12 && parked.w === 12 && parked.h === 4);
  return stacked && parkedOk;
}

/** The default board before the dial pad got smaller. */
const TALL_PAD_BOARD: PhoneTileLayout[] = [
  { id: 'pad', x: 0, y: 0, w: 4, h: 9 },
  { id: 'favorites', x: 4, y: 0, w: 3, h: 4 },
  { id: 'parked', x: 7, y: 0, w: 5, h: 4 },
  { id: 'voicemail', x: 4, y: 4, w: 8, h: 5 },
  { id: 'recents', x: 0, y: 9, w: 12, h: 4 },
];

function isTallPadBoard(byId: Map<PhoneTileId, PhoneTileLayout>): boolean {
  return (
    byId.has('pad') &&
    [...byId.values()].every((tile) =>
      TALL_PAD_BOARD.some(
        (old) => old.id === tile.id && old.x === tile.x && old.y === tile.y && old.w === tile.w && old.h === tile.h,
      ),
    )
  );
}

export function mergePhoneLayout(raw: unknown): PhoneTileLayout[] {
  const byId = new Map<PhoneTileId, PhoneTileLayout>();
  if (Array.isArray(raw)) {
    for (const row of raw) {
      if (!row || typeof row !== 'object') {
        continue;
      }
      const rec = row as Record<string, unknown>;
      if (!isPhoneTileId(rec.id)) {
        continue;
      }
      const w = clamp(Number(rec.w) || PHONE_PAD_W, PHONE_MIN_W, PHONE_MAX_W);
      const h = clamp(Number(rec.h) || PHONE_LIST_H, PHONE_MIN_H, PHONE_MAX_H);
      byId.set(rec.id, {
        id: rec.id,
        x: clamp(Number(rec.x) || 0, 0, PHONE_GRID_COLS - w),
        y: clamp(Number(rec.y) || 0, 0, PHONE_MAX_Y),
        w,
        h,
      });
    }
  }
  if (
    byId.size === 0 ||
    isLegacyStockBoard(byId) ||
    isEqualSplitBoard(byId) ||
    isStackedRightBoard(byId) ||
    isTallPadBoard(byId)
  ) {
    return defaultPhoneLayout();
  }
  const stock = defaultPhoneLayout();
  const vm = stock.find((tile) => tile.id === 'voicemail');
  const parked = stock.find((tile) => tile.id === 'parked');
  if (vm) {
    placeMissing(byId, vm);
  }
  if (parked) {
    placeMissing(byId, parked);
  }
  return stock.map((tile) => byId.get(tile.id) ?? tile);
}

function placeMissing(byId: Map<PhoneTileId, PhoneTileLayout>, tile: PhoneTileLayout): void {
  if (byId.has(tile.id)) {
    return;
  }
  const clash = [...byId.values()].some((row) => overlaps(row, tile));
  if (!clash) {
    byId.set(tile.id, { ...tile });
    return;
  }
  const y = Math.max(0, ...[...byId.values()].map((row) => row.y + row.h));
  const wide = tile.id === 'parked' || tile.id === 'recents';
  byId.set(tile.id, {
    ...tile,
    x: wide ? 0 : tile.x,
    y: clamp(y, 0, PHONE_MAX_Y),
    w: wide ? PHONE_GRID_COLS : tile.w,
  });
}

function overlaps(a: PhoneTileLayout, b: PhoneTileLayout): boolean {
  return a.id !== b.id && a.x < b.x + b.w && a.x + a.w > b.x && a.y < b.y + b.h && a.y + a.h > b.y;
}

function settleOverlap(moved: PhoneTileLayout, other: PhoneTileLayout): void {
  const movedRight = moved.x + moved.w;
  const roomRight = PHONE_GRID_COLS - movedRight;
  if (other.x >= moved.x && roomRight >= PHONE_MIN_W) {
    other.x = movedRight;
    other.w = clamp(other.w, PHONE_MIN_W, PHONE_GRID_COLS - other.x);
    if (!overlaps(moved, other)) {
      return;
    }
  }
  if (moved.x >= PHONE_MIN_W && other.x + other.w > moved.x && other.x < moved.x) {
    other.w = clamp(Math.min(other.w, moved.x - other.x), PHONE_MIN_W, moved.x);
    if (other.x + other.w > moved.x) {
      other.x = Math.max(0, moved.x - other.w);
      other.w = clamp(other.w, PHONE_MIN_W, moved.x);
    }
    if (!overlaps(moved, other)) {
      return;
    }
  }
  other.y = clamp(moved.y + moved.h, 0, PHONE_MAX_Y);
}

export function resolvePhoneOverlaps(items: PhoneTileLayout[], movedId: PhoneTileId): PhoneTileLayout[] {
  const next = items.map((row) => ({ ...row }));
  const order: PhoneTileId[] = [movedId, ...PHONE_TILE_IDS.filter((id) => id !== movedId)];
  for (const id of order) {
    const moved = next.find((row) => row.id === id);
    if (!moved) {
      continue;
    }
    for (const other of next) {
      if (other.id === id || !overlaps(moved, other)) {
        continue;
      }
      settleOverlap(moved, other);
    }
  }
  return next;
}
