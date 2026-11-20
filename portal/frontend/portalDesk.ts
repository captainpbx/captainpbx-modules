import type { PresenceSnap, QueueLiveSnap } from './usePortalPresence';
import { parseQueueTimestamp } from './waitingCallers';

export type Member = {
  extension_id: string;
  number: string;
  display_name: string;
  mode: string;
  desk?: string;
  paused: boolean;
  paused_reason?: string | null;
  logged_in: boolean;
};

export type DeskQueue = {
  id: string;
  name: string;
  number: string;
  waiting: number;
  talking: number;
  answered_today: number;
  abandoned_today: number;
  offered_today?: number;
  servicelevel?: number;
  longest_wait?: number;
  ready?: number;
  paused?: number;
  can_supervise: boolean;
  my_desk: string;
  seq?: number;
  callers: {
    caller?: string;
    caller_name?: string;
    position?: number;
    uniqueid?: string;
    joined_at?: string | null;
    channel?: string;
    priority?: number;
  }[];
  active?: {
    uniqueid?: string;
    caller?: string;
    caller_name?: string;
    agent_interface?: string;
    agent_number?: string;
    connected_at?: string | null;
  }[];
  /** AgentCalled pending offers: agent_number → { caller, uniqueid, … }. */
  offers?: Record<
    string,
    { caller?: string; caller_name?: string; uniqueid?: string; linkedid?: string; interface?: string }
  >;
  members: Member[];
};

/** Live tile chrome. Answered % must not drive this - that is not service level. */
export type QueueHeat = 'calm' | 'warn' | 'hot';

export type AgentState = 'ready' | 'paused' | 'talking' | 'ringing' | 'dnd' | 'unavailable' | 'out' | 'watch';
export type AgentFilter = 'all' | AgentState;
export type Tone = 'good' | 'warn' | 'hot' | 'cyan' | 'muted';

export type StaffRow = {
  key: string;
  queue: DeskQueue;
  member: Member;
  state: AgentState;
  caller?: string;
};

export const STATE_ORDER: Record<AgentState, number> = {
  talking: 0,
  ringing: 1,
  ready: 2,
  paused: 3,
  dnd: 4,
  unavailable: 5,
  out: 6,
  watch: 7,
};

export function takesCalls(member: Member): boolean {
  return member.desk !== 'supervisor';
}

export function memberIn(member: Member): boolean {
  return takesCalls(member) && (member.mode === 'static' || member.logged_in);
}

export function applyLive(queue: DeskQueue, live?: QueueLiveSnap): DeskQueue {
  if (!live) {
    return queue;
  }
  // Ignore older live frames (WS reorder / coalesced publish).
  const liveSeq = Number(live.seq || 0);
  const queueSeq = Number((queue as DeskQueue & { seq?: number }).seq || 0);
  if (liveSeq > 0 && queueSeq > 0 && liveSeq < queueSeq) {
    return queue;
  }
  const liveCallers = Array.isArray(live.callers) ? live.callers : null;
  const liveActive = Array.isArray(live.active) ? live.active : null;
  // Sparse WS frames must not wipe richer poll data (empty callers while waiting>0, etc.).
  const callers =
    liveCallers !== null && (liveCallers.length > 0 || Number(live.waiting || 0) === 0)
      ? liveCallers
      : (queue.callers ?? liveCallers ?? []);
  const active =
    liveActive !== null && (liveActive.length > 0 || Number(live.talking || 0) === 0)
      ? liveActive
      : (queue.active ?? liveActive ?? []);
  const waiting =
    Array.isArray(liveCallers) && liveCallers.length > 0
      ? liveCallers.length
      : Number(live.waiting || 0) > 0
        ? Number(live.waiting)
        : Array.isArray(callers)
          ? callers.length
          : Number(live.waiting || 0);
  const talking =
    Array.isArray(liveActive) && liveActive.length > 0
      ? liveActive.length
      : Number(live.talking || 0) > 0
        ? Number(live.talking)
        : Array.isArray(active)
          ? active.length
          : Number(live.talking || 0);
  return {
    ...queue,
    waiting,
    talking,
    answered_today: live.answered_today ?? queue.answered_today,
    abandoned_today: live.abandoned_today ?? queue.abandoned_today,
    offered_today: live.offered_today ?? queue.offered_today,
    callers,
    active,
    seq: liveSeq > 0 ? liveSeq : queueSeq,
    offers:
      live.offers && typeof live.offers === 'object' && !Array.isArray(live.offers)
        ? live.offers
        : queue.offers,
  };
}

/** True when live queue snapshot shows this agent on an active call. */
export function isActiveMember(queue: DeskQueue, member: Member): boolean {
  const number = String(member.number || '').trim();
  if (number === '') {
    return false;
  }
  for (const row of queue.active ?? []) {
    if (agentMatchesActive(number, row)) {
      return true;
    }
  }
  return false;
}

export function memberState(
  member: Member,
  presenceByExt: Record<string, PresenceSnap>,
  queue?: DeskQueue,
): AgentState {
  if (!takesCalls(member)) {
    return 'watch';
  }
  if (!memberIn(member)) {
    return 'out';
  }
  if (member.paused) {
    return 'paused';
  }
  const snap = presenceByExt[member.extension_id.toUpperCase()];
  const talk = String(snap?.talk || '').toLowerCase();
  if (talk === 'ringing') {
    return 'ringing';
  }
  if (talk === 'inuse' || talk === 'hold') {
    return 'talking';
  }
  // Queue.live active[] is authoritative for desk Status / Caller when BLF talk is
  // idle or missing (presence can lag). Backend prunes ghost active rows.
  if (queue && isActiveMember(queue, member)) {
    return 'talking';
  }
  // Match queue-agent dialplan: DND/away/busy/offline are not offered calls.
  const presence = String(snap?.state || '').toLowerCase();
  if (presence === 'dnd') {
    return 'dnd';
  }
  if (presence === 'away' || presence === 'busy' || presence === 'offline') {
    return 'unavailable';
  }
  return 'ready';
}

function agentMatchesActive(
  number: string,
  row: { agent_number?: string; agent_interface?: string },
): boolean {
  const agentNum = String(row.agent_number || '').trim();
  if (agentNum === number) {
    return true;
  }
  const iface = String(row.agent_interface || '');
  return iface.includes(`/${number}@`) || iface.includes(`/${number}-`) || iface.endsWith(`/${number}`);
}

function isPlaceholderCaller(caller: string, agentNumber: string): boolean {
  const c = caller.trim();
  if (c === '') {
    return true;
  }
  const lower = c.toLowerCase();
  if (lower === 'unknown' || lower === '<unknown>' || lower === 'anonymous' || lower === '<anonymous>') {
    return true;
  }
  return agentNumber !== '' && c === agentNumber;
}

export function isBlankOrUnknownPeer(peer: string, agentNumber = ''): boolean {
  return isPlaceholderCaller(peer, agentNumber);
}

/** True when live queue snapshot implicates this agent (connected or ringing offer). */
export function isQueueImplicated(queue: DeskQueue, member: Member): boolean {
  const number = String(member.number || '').trim();
  if (number === '') {
    return false;
  }
  if (isActiveMember(queue, member)) {
    return true;
  }
  return Boolean(queue.offers?.[number]);
}

function formatCallerLabel(caller: string, callerName: string, agentNumber: string): string {
  const num = caller.trim();
  const name = callerName.trim();
  if (name !== '' && num !== '' && name !== num && !isPlaceholderCaller(num, agentNumber)) {
    return `${name} (${num})`;
  }
  if (num !== '' && !isPlaceholderCaller(num, agentNumber)) {
    return num;
  }
  if (name !== '' && !isPlaceholderCaller(name, agentNumber)) {
    return name;
  }
  return '';
}

/** Caller currently connected (or ringing offer) for this agent on the queue. */
export function activeCallerForMember(queue: DeskQueue, member: Member): string {
  const number = String(member.number || '').trim();
  if (number === '') {
    return '';
  }
  let matchedActive = false;
  for (const row of queue.active ?? []) {
    if (!agentMatchesActive(number, row)) {
      continue;
    }
    matchedActive = true;
    const label = formatCallerLabel(String(row.caller || ''), String(row.caller_name || ''), number);
    if (label !== '') {
      return label;
    }
  }
  const offer = queue.offers?.[number];
  if (offer) {
    const label = formatCallerLabel(String(offer.caller || ''), String(offer.caller_name || ''), number);
    if (label !== '') {
      return label;
    }
  }
  // Presence may say ringing/talking while active.caller is empty - head waiter is a
  // last resort when this agent is already implicated (matched active row or ring offer).
  if (matchedActive || offer) {
    const waiting = queue.callers ?? [];
    if (waiting.length >= 1) {
      const head = waiting[0];
      const label = formatCallerLabel(String(head?.caller || ''), String(head?.caller_name || ''), number);
      if (label !== '') {
        return label;
      }
    }
  }
  return '';
}

/** Desk Caller cell: only while ringing/talking on this queue - never after READY. */
export function deskCallerLabel(
  queue: DeskQueue,
  member: Member,
  state: AgentState,
  unknownLabel: string,
): string {
  if (state !== 'talking' && state !== 'ringing') {
    return '—';
  }
  const caller = activeCallerForMember(queue, member);
  if (caller !== '') {
    return caller;
  }
  // Ringall: BLF can show ringing before AgentCalled lands in offers - use head waiter.
  if (state === 'ringing' || state === 'talking') {
    const waiting = queue.callers ?? [];
    if (waiting.length >= 1) {
      const head = waiting[0];
      const label = formatCallerLabel(
        String(head?.caller || ''),
        String(head?.caller_name || ''),
        String(member.number || ''),
      );
      if (label !== '') {
        return label;
      }
    }
  }
  if (isQueueImplicated(queue, member)) {
    return unknownLabel;
  }
  return '—';
}

export function answeredPct(answered: number, abandoned: number): number {
  const total = answered + abandoned;
  if (total <= 0) {
    return 100;
  }
  return Math.round((answered / total) * 100);
}

export function abandonPct(answered: number, abandoned: number): number {
  const total = answered + abandoned;
  if (total <= 0) {
    return 0;
  }
  return Math.round((abandoned / total) * 100);
}

export function serviceLevelSeconds(servicelevel?: number): number {
  return servicelevel && servicelevel > 0 ? servicelevel : 60;
}

export function waitTone(waiting: number, heat: QueueHeat = waiting === 0 ? 'calm' : 'warn'): Tone {
  if (waiting === 0) {
    return 'good';
  }
  return heat === 'hot' ? 'hot' : 'warn';
}

/** Colors Answered % only. Real SLA is a later live counter (answered within servicelevel). */
export function slaTone(pct: number): Tone {
  if (pct >= 90) {
    return 'good';
  }
  if (pct >= 75) {
    return 'warn';
  }
  return 'hot';
}

export function abandonTone(abandoned: number): Tone {
  return abandoned > 20 ? 'hot' : 'warn';
}

export function longestWaitTone(seconds: number, waiting: number, servicelevel?: number): Tone {
  if (waiting <= 0 || seconds <= 0) {
    return 'muted';
  }
  const sl = serviceLevelSeconds(servicelevel);
  if (seconds >= sl * 2) {
    return 'hot';
  }
  if (seconds >= sl) {
    return 'warn';
  }
  return 'good';
}

export function readyTone(ready: number, waiting: number): Tone {
  if (waiting > 0 && ready <= 0) {
    return 'hot';
  }
  if (ready <= 0) {
    return 'warn';
  }
  return 'good';
}

export function queueHeat(input: {
  waiting: number;
  longestWait: number;
  ready: number;
  servicelevel?: number;
}): QueueHeat {
  const sl = serviceLevelSeconds(input.servicelevel);
  if (input.waiting > 0 && input.ready <= 0) {
    return 'hot';
  }
  if (input.waiting > 0 && input.longestWait >= sl * 2) {
    return 'hot';
  }
  if (input.waiting > 0 && input.longestWait >= sl) {
    return 'warn';
  }
  if (input.waiting > 0) {
    return 'warn';
  }
  return 'calm';
}

export function isBusyQueue(
  queue: DeskQueue,
  ready = queue.ready ?? 0,
  longestWait = queue.longest_wait ?? 0,
): boolean {
  return queueHeat({
    waiting: queue.waiting,
    longestWait,
    ready,
    servicelevel: queue.servicelevel,
  }) === 'hot';
}

export function waitPressurePct(longestWait: number, waiting: number, servicelevel?: number): number {
  if (waiting <= 0) {
    return 0;
  }
  const cap = serviceLevelSeconds(servicelevel) * 2;
  return Math.min(100, Math.round((Math.max(0, longestWait) / cap) * 100));
}

export function formatWait(seconds: number): string {
  const s = Math.max(0, Math.floor(seconds));
  if (s < 60) {
    return `${s}s`;
  }
  const m = Math.floor(s / 60);
  const rem = s % 60;
  return `${m}m ${String(rem).padStart(2, '0')}s`;
}

export function longestWaitSeconds(
  callers: { joined_at?: string | null }[] | undefined,
  fallback: number,
  waiting: number,
  nowMs: number,
): number {
  let max = 0;
  for (const caller of callers ?? []) {
    if (!caller.joined_at) {
      continue;
    }
    // Same UTC rule as waitSecondsSince - bare SQL datetimes are UTC from the appliance.
    const ts = parseQueueTimestamp(caller.joined_at);
    if (Number.isNaN(ts)) {
      continue;
    }
    max = Math.max(max, Math.floor((nowMs - ts) / 1000));
  }
  if (max > 0) {
    return max;
  }
  if (waiting <= 0) {
    return 0;
  }
  return Math.max(0, fallback);
}

export function tickLongestWait(fallback: number, waiting: number, nowMs: number, sampledAtMs: number): number {
  if (waiting <= 0) {
    return 0;
  }
  const drift = Math.max(0, Math.floor((nowMs - sampledAtMs) / 1000));
  return fallback + drift;
}

export function queueReady(queue: DeskQueue, presenceByExt: Record<string, PresenceSnap>): number {
  if (queue.members.length === 0 && typeof queue.ready === 'number') {
    return queue.ready;
  }
  return queue.members.filter((member) => memberState(member, presenceByExt, queue) === 'ready').length;
}

export function queueTalking(queue: DeskQueue, presenceByExt: Record<string, PresenceSnap>): number {
  if (queue.members.length === 0 && typeof queue.talking === 'number') {
    return queue.talking;
  }
  return queue.members.filter((member) => memberState(member, presenceByExt, queue) === 'talking').length;
}

export function queuePaused(queue: DeskQueue, presenceByExt: Record<string, PresenceSnap>): number {
  if (queue.members.length === 0 && typeof queue.paused === 'number') {
    return queue.paused;
  }
  return queue.members.filter((member) => memberState(member, presenceByExt, queue) === 'paused').length;
}

export function collectStaff(
  queues: DeskQueue[],
  presenceByExt: Record<string, PresenceSnap>,
  selectedId: string,
): StaffRow[] {
  const rows: StaffRow[] = [];
  for (const queue of queues) {
    if (selectedId !== '' && queue.id !== selectedId) {
      continue;
    }
    for (const member of queue.members) {
      // Supervisor-only desks do not take calls - omit from agent roster / totals.
      if (!takesCalls(member)) {
        continue;
      }
      const state = memberState(member, presenceByExt, queue);
      let caller = activeCallerForMember(queue, member);
      // Presence can show ringing/talking before queue.live active[] arrives.
      if (caller === '' && (state === 'talking' || state === 'ringing') && isQueueImplicated(queue, member)) {
        const waiting = queue.callers ?? [];
        if (waiting.length === 1) {
          const sole = String(waiting[0]?.caller || '').trim();
          if (!isPlaceholderCaller(sole, member.number)) {
            caller = sole;
          }
        }
      }
      rows.push({
        key: `${queue.id}:${member.extension_id}`,
        queue,
        member,
        state,
        caller,
      });
    }
  }
  return rows;
}

export function deskBadge(t: (key: string, vars?: Record<string, string | number>) => string, desk?: string): string {
  if (desk === 'both') {
    return t('queues.both.badge');
  }
  if (desk === 'supervisor') {
    return t('queues.sup.badge');
  }
  return t('queues.agent.badge');
}

export function stateLabel(t: (key: string, vars?: Record<string, string | number>) => string, state: AgentState): string {
  if (state === 'watch') {
    return t('queues.watch');
  }
  if (state === 'talking') {
    return t('queues.stat.talking');
  }
  if (state === 'ringing') {
    return t('queues.stat.ringing');
  }
  if (state === 'paused') {
    return t('queues.paused');
  }
  if (state === 'dnd') {
    return t('queues.stat.dnd');
  }
  if (state === 'unavailable') {
    return t('queues.stat.unavailable');
  }
  if (state === 'out') {
    return t('queues.out');
  }
  return t('queues.ready');
}

const PRESENCE_STATES = new Set(['available', 'away', 'busy', 'dnd', 'offline']);

/** Declared organization presence (Favorites / BLF), not queue desk Status. */
export function presenceOf(snap?: PresenceSnap | null): { state: string; labelKey: string; custom: string } {
  const raw = String(snap?.state || 'offline').toLowerCase();
  const state = PRESENCE_STATES.has(raw) ? raw : 'offline';
  return {
    state,
    labelKey: `presence.${state}`,
    custom: String(snap?.custom_label || '').trim(),
  };
}
