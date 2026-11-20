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
    { id: 'status', x: 0, y: 0, w: 4, h: 8 },
    { id: 'voicemail', x: 4, y: 0, w: 4, h: 5 },
    { id: 'calls', x: 8, y: 0, w: 4, h: 5 },
    { id: 'parked', x: 0, y: 8, w: 12, h: 4 },
  ];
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
