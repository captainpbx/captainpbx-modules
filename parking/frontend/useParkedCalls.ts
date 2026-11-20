import { useCallback, useEffect, useState } from 'react';
import { api } from '@captaincore/api';

export type ParkedOccupant = {
  slot: string;
  lot_id: string;
  lot_name: string;
  lot_extension: string;
  occupied: boolean;
  caller_number: string;
  caller_name: string;
  parker_number: string;
  mine: boolean;
  duration: number;
  timeout: number;
};

export type ParkedLive = {
  calls: ParkedOccupant[];
  slots: ParkedOccupant[];
  my_number: string;
  lot_extension: string;
  poll_ms?: number;
};

function asOccupant(row: Record<string, unknown>, occupied = true): ParkedOccupant | null {
  const slot = String(row.slot ?? '').trim();
  if (slot === '') {
    return null;
  }
  return {
    slot,
    lot_id: String(row.lot_id ?? ''),
    lot_name: String(row.lot_name ?? ''),
    lot_extension: String(row.lot_extension ?? ''),
    occupied: occupied || Boolean(row.occupied),
    caller_number: String(row.caller_number ?? ''),
    caller_name: String(row.caller_name ?? ''),
    parker_number: String(row.parker_number ?? ''),
    mine: Boolean(row.mine),
    duration: Math.max(0, Number(row.duration) || 0),
    timeout: Math.max(0, Number(row.timeout) || 0),
  };
}

function parseLive(data: Record<string, unknown>): ParkedLive {
  const slotsRaw = Array.isArray(data.slots) ? data.slots : [];
  const callsRaw = Array.isArray(data.calls) ? data.calls : [];
  const slots = slotsRaw
    .map((row) => (row && typeof row === 'object' ? asOccupant(row as Record<string, unknown>, Boolean((row as ParkedOccupant).occupied)) : null))
    .filter((row): row is ParkedOccupant => row !== null);
  const calls = callsRaw
    .map((row) => (row && typeof row === 'object' ? asOccupant(row as Record<string, unknown>, true) : null))
    .filter((row): row is ParkedOccupant => row !== null)
    .map((row) => ({ ...row, occupied: true }));
  const poll = Number(data.poll_ms);
  return {
    calls,
    slots,
    my_number: String(data.my_number ?? ''),
    lot_extension: String(data.lot_extension ?? slots[0]?.lot_extension ?? ''),
    poll_ms: Number.isFinite(poll) && poll > 0 ? poll : undefined,
  };
}

type IntervalFn = () => number;

type Listener = (live: ParkedLive) => void;

type Bucket = {
  listeners: Set<Listener>;
  timer: number;
  live: ParkedLive | null;
  inflight: boolean;
  vis: () => void;
  intervalFn: IntervalFn;
};

const buckets = new Map<string, Bucket>();

async function fetchLive(path: string): Promise<ParkedLive | null> {
  const res = await api('GET', path);
  if (!res.ok || !res.data || typeof res.data !== 'object') {
    return null;
  }
  return parseLive(res.data as Record<string, unknown>);
}

function resolveInterval(interval: number | IntervalFn | undefined, live: ParkedLive | null): number {
  if (typeof interval === 'function') {
    const n = interval();
    if (n > 0) {
      return n;
    }
  } else if (typeof interval === 'number' && interval > 0) {
    return interval;
  }
  if (live?.poll_ms && live.poll_ms > 0) {
    return live.poll_ms;
  }
  return 5000;
}

function nextWait(ms: number, spread: boolean): number {
  const base = Math.max(250, ms);
  if (spread) {
    return 0;
  }
  return base * (0.85 + Math.random() * 0.3);
}

function subscribeParked(path: string, intervalFn: IntervalFn, fn: Listener): () => void {
  let bucket = buckets.get(path);
  if (!bucket) {
    bucket = { listeners: new Set(), timer: 0, live: null, inflight: false, vis: () => undefined, intervalFn };
    buckets.set(path, bucket);
    const current = bucket;
    const tick = async (): Promise<void> => {
      if (current.inflight || document.hidden) {
        return;
      }
      current.inflight = true;
      try {
        const next = await fetchLive(path);
        if (!next) {
          return;
        }
        current.live = next;
        for (const listener of current.listeners) {
          listener(next);
        }
      } finally {
        current.inflight = false;
      }
    };
    const loop = (spread: boolean): void => {
      current.timer = window.setTimeout(() => {
        void tick().finally(() => {
          if (!buckets.has(path)) {
            return;
          }
          loop(false);
        });
      }, nextWait(current.intervalFn(), spread));
    };
    current.vis = () => {
      if (!document.hidden) {
        void tick();
      }
    };
    document.addEventListener('visibilitychange', current.vis);
    loop(true);
  } else {
    bucket.intervalFn = intervalFn;
  }
  bucket.listeners.add(fn);
  if (bucket.live) {
    fn(bucket.live);
  }
  const current = bucket;
  return () => {
    current.listeners.delete(fn);
    if (current.listeners.size > 0) {
      return;
    }
    window.clearTimeout(current.timer);
    document.removeEventListener('visibilitychange', current.vis);
    buckets.delete(path);
  };
}

export function useParkedCalls(path: string, active = true, intervalMs: number | IntervalFn = 0) {
  const [live, setLive] = useState<ParkedLive>({ calls: [], slots: [], my_number: '', lot_extension: '' });

  const intervalFn = useCallback((): number => {
    return resolveInterval(intervalMs, buckets.get(path)?.live ?? null);
  }, [intervalMs, path]);

  const load = useCallback(async (): Promise<ParkedLive | null> => {
    const next = await fetchLive(path);
    if (next) {
      setLive(next);
      const bucket = buckets.get(path);
      if (bucket) {
        bucket.live = next;
      }
    }
    return next;
  }, [path]);

  useEffect(() => {
    if (!active) {
      return;
    }
    return subscribeParked(path, intervalFn, setLive);
  }, [active, path, intervalFn]);

  const refreshUntilMine = useCallback(async (): Promise<ParkedOccupant | null> => {
    for (let i = 0; i < 8; i += 1) {
      const next = await load();
      const mine = next?.calls.find((row) => row.mine);
      if (mine) {
        return mine;
      }
      await new Promise((resolve) => window.setTimeout(resolve, 350));
    }
    return null;
  }, [load]);

  return {
    calls: live.calls,
    slots: live.slots,
    myNumber: live.my_number,
    lotExtension: live.lot_extension,
    reload: load,
    refreshUntilMine,
  };
}
