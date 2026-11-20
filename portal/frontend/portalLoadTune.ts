/** Values from GET /api/v1/portal/home phone_load and POST /api/v1/portal/phone/session (webrtc.json). */
export type PortalLoadTune = {
  parkedPollMs: number;
  eventsReconnectDelayMs: number;
  eventsReconnectMaxMs: number;
  startupJitterMs: number;
  deskPollMs: number;
  wallboardPollMs: number;
};

const tune: PortalLoadTune = {
  parkedPollMs: 5000,
  eventsReconnectDelayMs: 2000,
  eventsReconnectMaxMs: 30000,
  startupJitterMs: 8000,
  deskPollMs: 20000,
  wallboardPollMs: 15000,
};

function asPositive(n: unknown, allowZero = false): number | null {
  const v = Number(n);
  if (!Number.isFinite(v)) {
    return null;
  }
  if (allowZero ? v < 0 : v <= 0) {
    return null;
  }
  return v;
}

export function setPortalLoadTune(next: Partial<PortalLoadTune>): void {
  const parked = asPositive(next.parkedPollMs);
  if (parked !== null) {
    tune.parkedPollMs = parked;
  }
  const evDelay = asPositive(next.eventsReconnectDelayMs);
  if (evDelay !== null) {
    tune.eventsReconnectDelayMs = evDelay;
  }
  const evMax = asPositive(next.eventsReconnectMaxMs);
  if (evMax !== null) {
    tune.eventsReconnectMaxMs = evMax;
  }
  const startup = asPositive(next.startupJitterMs, true);
  if (startup !== null) {
    tune.startupJitterMs = startup;
  }
  const desk = asPositive(next.deskPollMs);
  if (desk !== null) {
    tune.deskPollMs = desk;
  }
  const wall = asPositive(next.wallboardPollMs);
  if (wall !== null) {
    tune.wallboardPollMs = wall;
  }
}

export function applyPhoneLoad(raw: Record<string, unknown> | null | undefined): void {
  if (!raw) {
    return;
  }
  setPortalLoadTune({
    parkedPollMs: asPositive(raw.parked_poll_ms) ?? undefined,
    eventsReconnectDelayMs: asPositive(raw.events_reconnect_delay_ms) ?? undefined,
    eventsReconnectMaxMs: asPositive(raw.events_reconnect_max_ms) ?? undefined,
    startupJitterMs: asPositive(raw.startup_jitter_ms, true) ?? undefined,
    deskPollMs: asPositive(raw.desk_poll_ms) ?? undefined,
    wallboardPollMs: asPositive(raw.wallboard_poll_ms) ?? undefined,
  });
}

export function portalLoadTune(): PortalLoadTune {
  return { ...tune };
}

export function jitterMs(minMs: number, maxMs: number): number {
  const lo = Math.max(0, minMs);
  const hi = Math.max(lo, maxMs);
  if (hi <= lo) {
    return lo;
  }
  return lo + Math.random() * (hi - lo);
}
