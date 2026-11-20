import { useCallback, useEffect, useRef, useState } from 'react';
import { api } from '@captaincore/api';
import { jitterMs, portalLoadTune } from './portalLoadTune';

export type PresenceState = 'available' | 'away' | 'busy' | 'dnd' | 'offline';

export type PresenceSnap = {
  tenant_id?: string;
  extension_id: string;
  number?: string | null;
  state: PresenceState | string;
  talk?: 'idle' | 'ringing' | 'inuse' | 'hold' | string | null;
  custom_label?: string | null;
  note?: string | null;
  source?: string | null;
};

export function mergeBlfPresence(
  live?: { state?: string | null; talk?: string | null; custom_label?: string | null } | null,
  snapshot?: { state?: string | null; talk?: string | null; custom_label?: string | null } | null,
): { state?: string | null; talk?: string | null; custom_label?: string | null } | null {
  if (!live && !snapshot) {
    return null;
  }
  const talk =
    live?.talk != null && String(live.talk) !== '' ? live.talk : (snapshot?.talk ?? null);
  let state =
    live?.state != null && String(live.state) !== '' ? live.state : (snapshot?.state ?? '');
  // Favorites API overlays feature DND; a stale WS "available" must not hide it while idle.
  const snapState = String(snapshot?.state || '').toLowerCase();
  const talkNorm = String(talk || '').toLowerCase();
  if ((talkNorm === '' || talkNorm === 'idle') && snapState === 'dnd' && String(state).toLowerCase() !== 'dnd') {
    state = snapshot?.state ?? state;
  }

  return {
    state,
    talk,
    custom_label: live?.custom_label || snapshot?.custom_label || null,
  };
}

/**
 * Portal BLF lamp from Custom:captain-call talk only.
 * ringing → blink; inuse/hold → solid red; idle → presence colour.
 */
export function blfLamp(presence?: { state?: string | null; talk?: string | null } | null): string {
  const talk = String(presence?.talk || '').toLowerCase();
  if (talk === 'ringing') {
    return 'ringing';
  }
  if (talk === 'inuse' || talk === 'hold') {
    return 'inuse';
  }
  // No live call talk - show declared presence (never keep a stale ring blink).
  const state = String(presence?.state || '').toLowerCase();
  if (state === 'ringing' || state === 'busy') {
    return state === 'busy' ? 'busy' : 'available';
  }
  return String(presence?.state || '');
}

export function blfLampTitle(
  presence: { state?: string | null; talk?: string | null; custom_label?: string | null } | null | undefined,
  labels: { ringing: string; inCall: string; hold: string; fallback: string },
): string {
  const talk = String(presence?.talk || '').toLowerCase();
  const lamp = blfLamp(presence);
  if (talk === 'ringing' || lamp === 'ringing') {
    return labels.ringing;
  }
  if (talk === 'hold') {
    return labels.hold;
  }
  if (talk === 'inuse' || lamp === 'inuse') {
    return labels.inCall;
  }
  const custom = String(presence?.custom_label || '').trim();
  return custom || labels.fallback;
}

export type QueueLiveActive = {
  uniqueid?: string;
  caller?: string;
  caller_name?: string;
  agent_interface?: string;
  agent_number?: string;
  connected_at?: string | null;
};

export type QueueLiveOffer = {
  caller?: string;
  caller_name?: string;
  uniqueid?: string;
  linkedid?: string;
  interface?: string;
};

export type QueueLiveSnap = {
  queue_id: string;
  waiting: number;
  talking: number;
  offered_today?: number;
  answered_today: number;
  abandoned_today: number;
  callers?: {
    caller?: string;
    caller_name?: string;
    position?: number;
    uniqueid?: string;
    joined_at?: string | null;
    channel?: string;
    priority?: number;
  }[];
  active?: QueueLiveActive[];
  offers?: Record<string, QueueLiveOffer>;
  seq?: number;
  updated_at?: string | null;
};

type Hook = {
  mine: PresenceSnap | null;
  byExtension: Record<string, PresenceSnap>;
  liveQueues: Record<string, QueueLiveSnap>;
  setMine: (payload: { state: PresenceState; custom_label?: string | null; note?: string | null }) => Promise<boolean>;
  connected: boolean;
  saving: boolean;
};

function wsUrl(path: string, ticket: string): string {
  const proto = window.location.protocol === 'https:' ? 'wss:' : 'ws:';
  return `${proto}//${window.location.host}${path}?ticket=${encodeURIComponent(ticket)}`;
}

export function usePortalPresence(enabled: boolean): Hook {
  const [mine, setMineState] = useState<PresenceSnap | null>(null);
  const [byExtension, setByExtension] = useState<Record<string, PresenceSnap>>({});
  const [liveQueues, setLiveQueues] = useState<Record<string, QueueLiveSnap>>({});
  const [connected, setConnected] = useState(false);
  const [saving, setSaving] = useState(false);
  const ownId = useRef<string | null>(null);
  const socket = useRef<WebSocket | null>(null);

  const applySnap = useCallback((snap: PresenceSnap) => {
    const id = String(snap.extension_id || '').toUpperCase();
    if (!id) return;
    setByExtension((prev) => {
      const prior = prev[id];
      const next: PresenceSnap = { ...prior, ...snap, extension_id: id };
      // Presence edits often omit talk - keep live call talk so BLF does not stick on ringing.
      if (!Object.prototype.hasOwnProperty.call(snap, 'talk') && prior?.talk != null) {
        next.talk = prior.talk;
      }
      return { ...prev, [id]: next };
    });
    if (ownId.current && id === ownId.current) {
      setMineState((prior) => {
        const next: PresenceSnap = { ...prior, ...snap, extension_id: id };
        if (!Object.prototype.hasOwnProperty.call(snap, 'talk') && prior?.talk != null) {
          next.talk = prior.talk;
        }
        return next;
      });
    }
  }, []);

  const setMine = useCallback(
    async (payload: { state: PresenceState; custom_label?: string | null; note?: string | null }) => {
      setSaving(true);
      try {
        const res = await api('PUT', '/api/v1/directory/presence/me', payload as Record<string, unknown>);
        if (!res.ok || !res.data.presence) return false;
        const snap = res.data.presence as PresenceSnap;
        ownId.current = String(snap.extension_id || '').toUpperCase() || ownId.current;
        applySnap(snap);
        return true;
      } finally {
        setSaving(false);
      }
    },
    [applySnap],
  );

  useEffect(() => {
    if (!enabled) return;
    let cancelled = false;
    let ws: WebSocket | null = null;
    let timer: ReturnType<typeof setTimeout> | null = null;

    async function boot(): Promise<void> {
      const me = await api('GET', '/api/v1/directory/presence/me');
      if (cancelled) return;
      if (me.ok && me.data.presence) {
        const snap = me.data.presence as PresenceSnap;
        ownId.current = String(snap.extension_id || '').toUpperCase();
        applySnap(snap);
      }
      const ticketRes = await api('POST', '/api/v1/portal/events/ticket', {});
      if (cancelled || !ticketRes.ok) return;
      const ticket = String(ticketRes.data.ticket || '');
      const path = String(ticketRes.data.ws_path || '/api/v1/portal/events/ws');
      if (!ticket) return;
      ws = new WebSocket(wsUrl(path, ticket));
      socket.current = ws;
      ws.onopen = () => {
        if (!cancelled) setConnected(true);
        // Widgets re-read their current state after every (re)connect instead of replaying old alerts.
        window.dispatchEvent(new CustomEvent('captain:portal:connected'));
      };
      ws.onclose = () => {
        if (cancelled) return;
        setConnected(false);
        const tune = portalLoadTune();
        const wait = jitterMs(tune.eventsReconnectDelayMs, tune.eventsReconnectMaxMs);
        timer = setTimeout(() => {
          void boot();
        }, wait);
      };
      ws.onmessage = (ev) => {
        let msg: Record<string, unknown>;
        try {
          msg = JSON.parse(String(ev.data)) as Record<string, unknown>;
        } catch {
          return;
        }
        if (msg.topic === 'user.signal') {
          window.dispatchEvent(new CustomEvent('captain:signal', { detail: msg }));
          return;
        }
        if (msg.topic === 'presence.snapshot' && Array.isArray(msg.items)) {
          for (const row of msg.items) {
            if (row && typeof row === 'object') applySnap(row as PresenceSnap);
          }
          return;
        }
        if (msg.topic === 'presence.update') {
          applySnap(msg as unknown as PresenceSnap);
          return;
        }
        if (msg.topic === 'queue.live') {
          const id = String(msg.queue_id || '');
          if (!id) return;
          const seq = Number(msg.seq || 0);
          setLiveQueues((prev) => {
            const cur = prev[id];
            if (cur && typeof cur.seq === 'number' && cur.seq > 0 && seq > 0 && seq < cur.seq) {
              return prev;
            }
            return {
              ...prev,
              [id]: {
                queue_id: id,
                waiting: Number(msg.waiting || 0),
                talking: Number(msg.talking || 0),
                offered_today: Number(msg.offered_today || 0),
                answered_today: Number(msg.answered_today || 0),
                abandoned_today: Number(msg.abandoned_today || 0),
                callers: Array.isArray(msg.callers)
                  ? (msg.callers as QueueLiveSnap['callers'])
                  : [],
                active: Array.isArray(msg.active) ? (msg.active as QueueLiveSnap['active']) : [],
                offers:
                  msg.offers && typeof msg.offers === 'object' && !Array.isArray(msg.offers)
                    ? (msg.offers as QueueLiveSnap['offers'])
                    : {},
                seq,
                updated_at: typeof msg.updated_at === 'string' ? msg.updated_at : null,
              },
            };
          });
          return;
        }
        if (msg.topic === 'voicemail.deposited') {
          const ext = String(msg.extension_id || '').toUpperCase();
          if (!ownId.current || !ext || ext !== ownId.current) {
            return;
          }
          window.dispatchEvent(new CustomEvent('captain:voicemail:deposited', { detail: msg }));
        }
        if (msg.topic === 'extension.features') {
          const ext = String(msg.extension_id || '').toUpperCase();
          if (!ext) {
            return;
          }
          // Apply feature DND into presenceByExt immediately (queue desk + Favorites).
          // Authoritative presence.update may arrive slightly later.
          const dnd = Boolean(msg.dnd);
          applySnap({
            extension_id: ext,
            state: dnd ? 'dnd' : 'available',
            source: 'feature',
          });
          if (ownId.current && ext === ownId.current) {
            window.dispatchEvent(new CustomEvent('captain:extension:features', { detail: msg }));
          }
        }
      };
    }

    const startWait = (import.meta as { env?: { VITEST?: unknown } }).env?.VITEST
      ? 0
      : jitterMs(0, portalLoadTune().startupJitterMs);
    timer = setTimeout(() => {
      void boot();
    }, startWait);

    return () => {
      cancelled = true;
      if (timer) clearTimeout(timer);
      ws?.close();
      socket.current = null;
      setConnected(false);
    };
  }, [enabled, applySnap]);

  return { mine, byExtension, liveQueues, setMine, connected, saving };
}
