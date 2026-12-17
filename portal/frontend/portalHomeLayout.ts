export const TILE_IDS = ['status', 'voicemail', 'calls', 'parked'] as const;
export type TileId = (typeof TILE_IDS)[number];

export type TileLayout = {
  id: TileId;
  x: number;
  y: number;
  w: number;
  h: number;
};

export const GRID_COLS = 12;
export const MIN_W = 3;
export const MAX_W = 12;
export const MIN_H = 3;
export const MAX_H = 48;
export const MAX_Y = 96;

export function defaultHomeLayout(): TileLayout[] {
  return [
    { id: 'status', x: 8, y: 0, w: 4, h: 9 },
    { id: 'voicemail', x: 0, y: 5, w: 5, h: 4 },
    { id: 'calls', x: 0, y: 0, w: 8, h: 5 },
    { id: 'parked', x: 5, y: 5, w: 3, h: 4 },
  ];
}

// The first default board. A saved board that still matches it was never arranged by hand,
// so it moves to the current default instead of keeping the old cramped columns.
const FIRST_DEFAULT: Record<TileId, [number, number, number, number]> = {
  status: [0, 0, 4, 8],
  voicemail: [4, 0, 4, 5],
  calls: [8, 0, 4, 5],
  parked: [0, 8, 12, 4],
};

function isFirstDefault(tiles: Map<TileId, TileLayout>): boolean {
  if (tiles.size === 0) {
    return false;
  }
  for (const [id, tile] of tiles) {
    const [x, y, w, h] = FIRST_DEFAULT[id];
    if (tile.x !== x || tile.y !== y || tile.w !== w || tile.h !== h) {
      return false;
    }
  }
  return true;
}

// Boards that shipped as the default. People who never arranged a board get the desk instead.
const SHIPPED: Array<Record<TileId, [number, number, number, number]>> = [
  FIRST_DEFAULT,
  { status: [8, 0, 4, 9], voicemail: [0, 5, 5, 4], calls: [0, 0, 8, 5], parked: [5, 5, 3, 4] },
];

/** True when the saved board was arranged by hand. Everyone else sees the fixed desk. */
export function isArranged(raw: unknown): boolean {
  if (!Array.isArray(raw)) {
    return false;
  }
  const tiles = raw.filter((row): row is TileLayout => TILE_IDS.includes((row as TileLayout | null)?.id as TileId));
  return tiles.length > 0 && !SHIPPED.some((board) => tiles.every(({ id, x, y, w, h }) => board[id].join() === [x, y, w, h].join()));
}

export function clamp(n: number, min: number, max: number): number {
  return Math.min(max, Math.max(min, n));
}

export function mergeHomeLayout(raw: unknown): TileLayout[] {
  const byId = new Map<TileId, TileLayout>();
  if (Array.isArray(raw)) {
    for (const row of raw) {
      if (!row || typeof row !== 'object') {
        continue;
      }
      const rec = row as Record<string, unknown>;
      const id = rec.id;
      if (id !== 'status' && id !== 'voicemail' && id !== 'calls' && id !== 'parked') {
        continue;
      }
      const w = clamp(Number(rec.w) || 4, MIN_W, MAX_W);
      const h = clamp(Number(rec.h) || 5, MIN_H, MAX_H);
      byId.set(id, {
        id,
        x: clamp(Number(rec.x) || 0, 0, GRID_COLS - w),
        y: clamp(Number(rec.y) || 0, 0, MAX_Y),
        w,
        h,
      });
    }
  }
  if (isFirstDefault(byId)) {
    return defaultHomeLayout();
  }
  if (!byId.has('parked') && byId.size > 0) {
    const y = Math.max(0, ...[...byId.values()].map((tile) => tile.y + tile.h));
    byId.set('parked', {
      id: 'parked',
      x: 0,
      y: clamp(y, 0, MAX_Y),
      w: 12,
      h: 4,
    });
  }
  return defaultHomeLayout().map((tile) => byId.get(tile.id) ?? tile);
}

function overlaps(a: TileLayout, b: TileLayout): boolean {
  return a.id !== b.id && a.x < b.x + b.w && a.x + a.w > b.x && a.y < b.y + b.h && a.y + a.h > b.y;
}

export function resolveOverlaps(items: TileLayout[], movedId: TileId): TileLayout[] {
  const next = items.map((row) => ({ ...row }));
  const moved = next.find((row) => row.id === movedId);
  if (!moved) {
    return next;
  }
  for (const other of next) {
    if (other.id === movedId) {
      continue;
    }
    if (overlaps(moved, other)) {
      other.y = moved.y + moved.h;
    }
  }
  return next;
}
