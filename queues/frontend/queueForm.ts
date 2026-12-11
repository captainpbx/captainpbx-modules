import type { DestinationValue } from '@captaincore/ui';

export type Opt = { id: string; label: string; help: string };
export type Named = { id: string; name: string };
export type ExtOpt = { id: string; number: string; display_name: string };

export type Desk = 'agent' | 'supervisor' | 'both';

export function normalizeDesk(desk: string | undefined): Desk {
  return desk === 'supervisor' || desk === 'both' ? desk : 'agent';
}

export function deskSupervises(desk: string | undefined): boolean {
  const next = normalizeDesk(desk);
  return next === 'supervisor' || next === 'both';
}

export type SupervisorSeats = { used: number; max: number };

export function parseSupervisorSeats(data: Record<string, unknown> | undefined): SupervisorSeats | null {
  if (!data) {
    return null;
  }
  const direct = data.supervisor_seats;
  if (direct && typeof direct === 'object' && !Array.isArray(direct)) {
    const used = Number((direct as Record<string, unknown>).used);
    const max = Number((direct as Record<string, unknown>).max);
    if (Number.isFinite(used) && Number.isFinite(max) && max > 0) {
      return { used, max };
    }
  }
  const fields = data.codes ?? data.fields;
  if (fields && typeof fields === 'object' && !Array.isArray(fields)) {
    const raw = (fields as Record<string, unknown>).supervisor_seats;
    if (Array.isArray(raw) && raw.length >= 2) {
      const used = Number(raw[0]);
      const max = Number(raw[1]);
      if (Number.isFinite(used) && Number.isFinite(max) && max > 0) {
        return { used, max };
      }
    }
  }
  return null;
}

export function occupiedSupervisorIds(
  rows: Array<{ id: string; members?: Array<{ extension_id: string; desk?: string }> }>,
  editingQueueId: string | null,
  formMembers: Array<{ extension_id: string; desk?: string }>,
): Set<string> {
  const ids = new Set<string>();
  for (const queue of rows) {
    if (editingQueueId !== null && queue.id === editingQueueId) {
      continue;
    }
    for (const member of queue.members ?? []) {
      if (deskSupervises(member.desk) && member.extension_id !== '') {
        ids.add(member.extension_id);
      }
    }
  }
  for (const member of formMembers) {
    if (deskSupervises(member.desk) && member.extension_id !== '') {
      ids.add(member.extension_id);
    }
  }
  return ids;
}

export function canAssignSupervisorDesk(occupied: Set<string>, extensionId: string, max: number): boolean {
  if (max < 1) {
    return true;
  }
  return occupied.has(extensionId) || occupied.size < max;
}

export type Member = {
  extension_id: string;
  number?: string;
  display_name?: string;
  mode: 'static' | 'dynamic';
  desk: Desk;
  penalty: number;
  paused?: boolean;
  logged_in?: boolean;
  member_name?: string | null;
  member_ringinuse?: string;
};

export type Queue = {
  id: string;
  name: string;
  number: string;
  strategy: string;
  enabled: boolean | number;
  members: Member[];
} & Record<string, unknown>;

export type FormState = {
  name: string;
  number: string;
  strategy: string;
  weight: number;
  moh_class_id: string;
  ringinuse: boolean;
  retry: number;
  timeout: number;
  timeoutrestart: boolean;
  wrapuptime: number;
  memberdelay: number;
  maxlen: number;
  max_wait: number;
  servicelevel: number;
  joinempty: string;
  leavewhenempty: string;
  answer: boolean;
  ring_instead: boolean;
  recording: string;
  reportholdtime: boolean;
  autopause: string;
  autopausebusy: boolean;
  autopauseunavail: boolean;
  autopausedelay: number;
  penaltymemberslimit: number;
  cid_prefix: string;
  exit_key: string;
  penalty_wait: number;
  penalty_min: number;
  announce_prompt_id: string;
  announce_frequency: number;
  announce_holdtime: string;
  announce_position: string;
  announce_position_limit: number;
  min_announce_frequency: number;
  announce_round_seconds: number;
  announce_to_first_user: boolean;
  periodic_announce_prompt_id: string;
  periodic_announce_frequency: number;
  relative_periodic_announce: boolean;
  random_periodic_announce: boolean;
  agent_announce_prompt_id: string;
  enabled: boolean;
  members: Member[];
  dest_timeout: DestinationValue;
  dest_full: DestinationValue;
  dest_empty: DestinationValue;
  dest_key: DestinationValue;
};

export const HANGUP: DestinationValue = { type: 'hangup', id: null, arg: null };

export const EMPTY: FormState = {
  name: '',
  number: '',
  strategy: 'rrmemory',
  weight: 0,
  moh_class_id: '',
  ringinuse: false,
  retry: 5,
  timeout: 15,
  timeoutrestart: false,
  wrapuptime: 0,
  memberdelay: 0,
  maxlen: 0,
  max_wait: 300,
  servicelevel: 60,
  joinempty: 'yes',
  leavewhenempty: 'no',
  answer: true,
  ring_instead: false,
  recording: 'never',
  reportholdtime: false,
  autopause: 'no',
  autopausebusy: false,
  autopauseunavail: false,
  autopausedelay: 0,
  penaltymemberslimit: 0,
  cid_prefix: '',
  exit_key: '',
  penalty_wait: 0,
  penalty_min: 0,
  announce_prompt_id: '',
  announce_frequency: 30,
  announce_holdtime: 'no',
  announce_position: 'no',
  announce_position_limit: 5,
  min_announce_frequency: 15,
  announce_round_seconds: 0,
  announce_to_first_user: false,
  periodic_announce_prompt_id: '',
  periodic_announce_frequency: 0,
  relative_periodic_announce: false,
  random_periodic_announce: false,
  agent_announce_prompt_id: '',
  enabled: true,
  members: [],
  dest_timeout: HANGUP,
  dest_full: HANGUP,
  dest_empty: HANGUP,
  dest_key: HANGUP,
};

const COMMON_EMPTY = new Set(['yes', 'no', 'strict', 'loose']);

export function destFrom(row: Record<string, unknown>, which: string): DestinationValue {
  const id = row[`dest_${which}_id`];
  const arg = row[`dest_${which}_arg`];
  return {
    type: String(row[`dest_${which}_type`] ?? 'hangup'),
    id: typeof id === 'string' && id !== '' ? id : null,
    arg: typeof arg === 'string' && arg !== '' ? arg : null,
  };
}

export function formFromRow(row: Queue): FormState {
  return {
    ...EMPTY,
    name: row.name,
    number: row.number,
    strategy: row.strategy,
    enabled: Boolean(row.enabled),
    members: (row.members ?? []).map((m) => ({
      extension_id: m.extension_id,
        mode: m.mode,
        desk: normalizeDesk(m.desk),
        penalty: m.penalty,
      paused: Boolean(m.paused),
      logged_in: m.logged_in,
      member_name: m.display_name ?? m.member_name ?? '',
      member_ringinuse: m.member_ringinuse || 'inherit',
    })),
    weight: Number(row.weight ?? 0),
    moh_class_id: String(row.moh_class_id ?? ''),
    ringinuse: Boolean(row.ringinuse),
    retry: Number(row.retry ?? 5),
    timeout: Number(row.timeout ?? 15),
    timeoutrestart: Boolean(row.timeoutrestart),
    wrapuptime: Number(row.wrapuptime ?? 0),
    memberdelay: Number(row.memberdelay ?? 0),
    maxlen: Number(row.maxlen ?? 0),
    max_wait: Number(row.max_wait ?? 0),
    servicelevel: Number(row.servicelevel ?? 60),
    joinempty: String(row.joinempty ?? 'yes'),
    leavewhenempty: String(row.leavewhenempty ?? 'no'),
    answer: row.answer !== false && row.answer !== 0,
    ring_instead: Boolean(row.ring_instead),
    recording: String(row.recording ?? 'never'),
    reportholdtime: Boolean(row.reportholdtime),
    autopause: String(row.autopause ?? 'no'),
    autopausebusy: Boolean(row.autopausebusy),
    autopauseunavail: Boolean(row.autopauseunavail),
    autopausedelay: Number(row.autopausedelay ?? 0),
    penaltymemberslimit: Number(row.penaltymemberslimit ?? 0),
    cid_prefix: String(row.cid_prefix ?? ''),
    exit_key: String(row.exit_key ?? ''),
    penalty_wait: Number(row.penalty_wait ?? 0),
    penalty_min: Number(row.penalty_min ?? 0),
    announce_prompt_id: String(row.announce_prompt_id ?? ''),
    announce_frequency: Number(row.announce_frequency ?? 0),
    announce_holdtime: String(row.announce_holdtime ?? 'no'),
    announce_position: String(row.announce_position ?? 'no'),
    announce_position_limit: Number(row.announce_position_limit ?? 5),
    min_announce_frequency: Number(row.min_announce_frequency ?? 15),
    announce_round_seconds: Number(row.announce_round_seconds ?? 0),
    announce_to_first_user: Boolean(row.announce_to_first_user),
    periodic_announce_prompt_id: String(row.periodic_announce_prompt_id ?? ''),
    periodic_announce_frequency: Number(row.periodic_announce_frequency ?? 0),
    relative_periodic_announce: Boolean(row.relative_periodic_announce),
    random_periodic_announce: Boolean(row.random_periodic_announce),
    agent_announce_prompt_id: String(row.agent_announce_prompt_id ?? ''),
    dest_timeout: destFrom(row, 'timeout'),
    dest_full: destFrom(row, 'full'),
    dest_empty: destFrom(row, 'empty'),
    dest_key: destFrom(row, 'key'),
  };
}

export function settingsPayload(form: FormState): Record<string, unknown> {
  return {
    name: form.name,
    number: form.number,
    strategy: form.strategy,
    weight: form.weight,
    moh_class_id: form.moh_class_id || null,
    ringinuse: form.ringinuse,
    retry: form.retry,
    timeout: form.timeout,
    timeoutrestart: form.timeoutrestart,
    wrapuptime: form.wrapuptime,
    memberdelay: form.memberdelay,
    maxlen: form.maxlen,
    max_wait: form.max_wait,
    servicelevel: form.servicelevel,
    joinempty: form.joinempty,
    leavewhenempty: form.leavewhenempty,
    answer: form.answer,
    ring_instead: form.ring_instead,
    recording: form.recording,
    reportholdtime: form.reportholdtime,
    autopause: form.autopause,
    autopausebusy: form.autopausebusy,
    autopauseunavail: form.autopauseunavail,
    autopausedelay: form.autopausedelay,
    penaltymemberslimit: form.penaltymemberslimit,
    cid_prefix: form.cid_prefix,
    exit_key: form.exit_key,
    penalty_wait: form.penalty_wait,
    penalty_min: form.penalty_min,
    announce_prompt_id: form.announce_prompt_id || null,
    announce_frequency: form.announce_frequency,
    announce_holdtime: form.announce_holdtime,
    announce_position: form.announce_position,
    announce_position_limit: form.announce_position_limit,
    min_announce_frequency: form.min_announce_frequency,
    announce_round_seconds: form.announce_round_seconds,
    announce_to_first_user: form.announce_to_first_user,
    periodic_announce_prompt_id: form.periodic_announce_prompt_id || null,
    periodic_announce_frequency: form.periodic_announce_frequency,
    relative_periodic_announce: form.relative_periodic_announce,
    random_periodic_announce: form.random_periodic_announce,
    agent_announce_prompt_id: form.agent_announce_prompt_id || null,
    enabled: form.enabled,
    dest_timeout_type: form.dest_timeout.type,
    dest_timeout_id: form.dest_timeout.id,
    dest_timeout_arg: form.dest_timeout.arg ?? null,
    dest_full_type: form.dest_full.type,
    dest_full_id: form.dest_full.id,
    dest_full_arg: form.dest_full.arg ?? null,
    dest_empty_type: form.dest_empty.type,
    dest_empty_id: form.dest_empty.id,
    dest_empty_arg: form.dest_empty.arg ?? null,
    dest_key_type: form.dest_key.type,
    dest_key_id: form.dest_key.id,
    dest_key_arg: form.dest_key.arg ?? null,
  };
}

export function splitEmptyModes(list: Opt[]): { common: Opt[]; advanced: Opt[] } {
  return {
    common: list.filter((item) => COMMON_EMPTY.has(item.id)),
    advanced: list.filter((item) => !COMMON_EMPTY.has(item.id)),
  };
}

export function helpFor(list: Opt[], id: string, fallback: string): string {
  return list.find((item) => item.id === id)?.help ?? fallback;
}

export function errText(data: Record<string, unknown>, fallback: string): string {
  const error = data.error;
  return typeof error === 'string' && error !== '' ? error : fallback;
}

export function ringingAdvancedOpen(form: FormState): boolean {
  return (
    form.autopause !== 'no' ||
    form.autopausebusy ||
    form.autopauseunavail ||
    form.autopausedelay > 0 ||
    form.penalty_wait > 0 ||
    form.penalty_min > 0 ||
    form.penaltymemberslimit > 0
  );
}

export function announceAdvancedOpen(form: FormState): boolean {
  return (
    form.announce_position_limit !== 5 ||
    form.announce_holdtime !== 'no' ||
    form.min_announce_frequency !== 15 ||
    form.announce_round_seconds > 0 ||
    form.announce_to_first_user ||
    form.periodic_announce_prompt_id !== '' ||
    form.periodic_announce_frequency > 0 ||
    form.relative_periodic_announce ||
    form.random_periodic_announce ||
    form.reportholdtime ||
    form.agent_announce_prompt_id !== ''
  );
}

export type QueueView =
  | { kind: 'list' }
  | { kind: 'new' }
  | { kind: 'settings'; id: string }
  | { kind: 'agents'; id: string };

export function parseQueuePath(path: string): QueueView {
  const parts = path.replace(/\/+$/, '').split('/').filter(Boolean);
  if (parts[0] !== 'queues') {
    return { kind: 'list' };
  }
  if (parts.length === 1) {
    return { kind: 'list' };
  }
  if (parts[1] === 'new' && parts.length === 2) {
    return { kind: 'new' };
  }
  const id = parts[1] ? decodeURIComponent(parts[1]) : '';
  if (id === '') {
    return { kind: 'list' };
  }
  if (parts.length === 3 && parts[2] === 'agents') {
    return { kind: 'agents', id };
  }
  if (parts.length === 2) {
    return { kind: 'settings', id };
  }
  return { kind: 'list' };
}

export function goQueue(path: string): void {
  const next = path.replace(/\/+$/, '') || '/queues';
  if (window.location.pathname.replace(/\/+$/, '') === next) {
    return;
  }
  window.history.pushState(null, '', next);
  window.dispatchEvent(new PopStateEvent('popstate'));
}
