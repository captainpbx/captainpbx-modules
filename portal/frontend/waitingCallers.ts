/** Waiting-list drag-and-drop + assign helpers for the supervisor desk. */

export type WaitingCallerRow = {
  uniqueid: string;
  caller: string;
  caller_name?: string;
  queueId: string;
  queueName: string;
  position?: number;
  priority?: number;
  joined_at?: string | null;
  key: string;
};

/**
 * Live `joined_at` is written as UTC `Y-m-d H:i:s` without a zone. Browsers parse that as
 * *local* time, which inflates wait by the TZ offset (e.g. ~330m in IST). Treat bare SQL
 * datetimes as UTC.
 */
export function parseQueueTimestamp(raw: string | null | undefined): number {
  const s = String(raw || '').trim();
  if (s === '') {
    return NaN;
  }
  if (/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/.test(s) && !/[zZ]|[+-]\d{2}:?\d{2}$/.test(s)) {
    return Date.parse(s.replace(' ', 'T') + 'Z');
  }
  return Date.parse(s);
}

export function waitSecondsSince(joinedAt: string | null | undefined, nowMs: number): number {
  const ts = parseQueueTimestamp(joinedAt);
  if (!Number.isFinite(ts)) {
    return 0;
  }
  return Math.max(0, Math.floor((nowMs - ts) / 1000));
}

export function moveWaitingIndex(ids: string[], from: number, to: number): string[] {
  if (from < 0 || to < 0 || from >= ids.length || to >= ids.length || from === to) {
    return ids.slice();
  }
  const next = ids.slice();
  const [row] = next.splice(from, 1);
  if (row === undefined) {
    return ids.slice();
  }
  next.splice(to, 0, row);
  return next;
}
