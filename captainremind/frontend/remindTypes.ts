import { api } from '@captaincore/api';

export type DestinationRef = { type: string; id: string | null; arg?: string | null };

export type KeyAction = 'result' | 'worklist' | 'transfer' | 'repeat';

export type ReminderKey = {
  key: string;
  label: string;
  prompt: string;
  action: KeyAction;
  response: string;
  reply: string;
  confirm_twice?: boolean;
  confirm_prompt?: string;
  attention?: string | null;
  positive?: boolean;
  dest?: DestinationRef | null;
  reply_prompt_id?: string | null;
  confirm_prompt_id?: string | null;
};


export type Outcome = { key: string; label: string; success: boolean };

export type ScheduleStep = { offset_minutes: number; at: string | null };

export type Variable = {
  key: string;
  label: string;
  type: string;
  required: boolean;
  example?: string;
  help?: string;
};

export type Identity = { mode: 'none' | 'press1' | 'digits'; variable?: string; prompt?: string; fail?: string; prompt_id?: string | null; fail_prompt_id?: string | null };

export type Rules = {
  retries: number;
  retry_minutes: number;
  amd: 'leave' | 'hangup' | 'ignore';
  stop_when_confirmed: boolean;
  window_days: number[];
  window_start: string;
  window_end: string;
  ring_seconds: number;
  recurrence: { freq: string; interval: number } | null;
  escalation: { on_unreachable: boolean; on_help: boolean; call_contact: boolean; email: boolean };
  alert_on: string[];
};

export type ReminderType = {
  id: string;
  name: string;
  template_key: string;
  industry: string;
  category: string;
  color: string;
  language: string;
  voice: string;
  caller_id: string;
  variables: Variable[];
  script: {
    message: string;
    /** When set, this recording plays instead of Captain AI reading the message. */
    message_prompt_id?: string | null;
    /** With a recorded message, the phone system says the due date and time after it. */
    say_due_after?: boolean;
    machine: string;
    machine_prompt_id?: string | null;
    no_input: string;
    no_input_prompt_id?: string | null;
    identity: Identity;
  };
  keys: ReminderKey[];
  outcomes: Outcome[];
  schedule: ScheduleStep[];
  rules: Rules;
  paused: boolean;
  usage?: { total: number; upcoming: number };
};

export type Template = Omit<ReminderType, 'id' | 'paused' | 'usage' | 'template_key' | 'rules' | 'color' | 'voice' | 'caller_id' | 'language'> & {
  key: string;
  description: string;
  rules: Partial<Rules>;
  recurrence?: { freq: string; interval: number };
  escalation?: Rules['escalation'];
};

export type Settings = {
  id: string;
  business_name: string;
  callback_number: string;
  caller_id: string;
  timezone: string;
  window_days: number[];
  window_start: string;
  window_end: string;
  max_concurrent: number;
  calls_per_minute: number;
  daily_cap: number;
  allow_international: boolean;
  home_country_code: string;
  require_consent: boolean;
  retention_days: number;
  alert_email: string;
  default_voice: string;
  paused: boolean;
  hard_window: { earliest: string; latest: string };
};

export type Voice = { id: string; label: string; language: string; gender?: string };

export type Options = {
  templates: Template[];
  industries: string[];
  voices: Voice[];
  voice_available: boolean;
  caller_ids: { number: string; label: string }[];
  prompts: { id: string; name: string; stream_url: string }[];
  timezones: string[];
  settings: Settings;
  can: { write: boolean; worklist: boolean; admin: boolean; record: boolean };
};

export type Reminder = {
  id: string;
  source: string;
  external_id: string;
  type_id: string;
  type_name: string;
  type_color: string;
  contact_name: string;
  phones: string[];
  email: string;
  escalation_phone: string;
  due_at: string;
  timezone: string;
  variables: Record<string, string>;
  provider: string;
  location: string;
  language: string;
  response: string;
  response_label: string;
  response_positive: boolean;
  response_at: string;
  outcome: string;
  outcome_label: string;
  outcome_success: boolean;
  outcome_at: string;
  outcome_by: string;
  outcomes: Outcome[];
  attention: string;
  handled_at: string;
  consent: string;
  notes: string;
  paused: boolean;
  recurrence: { freq: string; interval: number; until?: string | null; count?: number | null } | null;
  calls: number;
  next_call_at: string;
  status: string;
  outcome_needed: boolean;
  timeline?: TimelineEvent[];
};

export type TimelineEvent = {
  at: string;
  kind: string;
  text?: string;
  number?: string;
  state?: string;
  result?: string;
  keys?: string;
  amd?: string;
  seconds?: number;
  by?: string;
};

export const DAYS = [1, 2, 3, 4, 5, 6, 7] as const;

/** Throws with the API message so callers can show it in an Alert. */
export async function call<T = Record<string, unknown>>(method: string, url: string, body?: Record<string, unknown>): Promise<T> {
  const res = await api(method, url, body);
  if (!res.ok) {
    const err = new Error(String(res.data.message ?? res.data.error ?? `Request failed (${res.status})`)) as Error & {
      fields?: Record<string, string[]>;
    };
    if (res.data.errors && typeof res.data.errors === 'object') {
      err.fields = res.data.errors as Record<string, string[]>;
    }
    throw err;
  }
  return res.data as T;
}

/** "-2880 at 10:00" → { amount: 2, unit: 'days', when: 'before', at: '10:00' } for the schedule editor. */
export function splitOffset(minutes: number): { amount: number; unit: 'minutes' | 'hours' | 'days'; when: 'before' | 'after' | 'at' } {
  if (minutes === 0) {
    return { amount: 0, unit: 'hours', when: 'at' };
  }
  const abs = Math.abs(minutes);
  const when = minutes < 0 ? 'before' : 'after';
  if (abs % 1440 === 0) {
    return { amount: abs / 1440, unit: 'days', when };
  }
  if (abs % 60 === 0) {
    return { amount: abs / 60, unit: 'hours', when };
  }
  return { amount: abs, unit: 'minutes', when };
}

export function joinOffset(amount: number, unit: string, when: string): number {
  if (when === 'at') {
    return 0;
  }
  const mult = unit === 'days' ? 1440 : unit === 'hours' ? 60 : 1;
  const value = Math.max(0, Math.round(amount)) * mult;
  return when === 'before' ? -value : value;
}

/** Formats a UTC ISO time in the tenant time zone. */
export function fmtLocal(iso: string, timeZone: string, withDate = true): string {
  if (!iso) {
    return '—';
  }
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) {
    return iso;
  }
  try {
    return new Intl.DateTimeFormat(undefined, {
      timeZone,
      weekday: withDate ? 'short' : undefined,
      day: withDate ? 'numeric' : undefined,
      month: withDate ? 'short' : undefined,
      hour: '2-digit',
      minute: '2-digit',
    }).format(d);
  } catch {
    return d.toLocaleString();
  }
}

/** The date and time parts of a UTC ISO in a time zone, for datetime-local inputs. */
export function toLocalInput(iso: string, timeZone: string): string {
  if (!iso) {
    return '';
  }
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
  }).formatToParts(new Date(iso));
  const get = (type: string): string => parts.find((p) => p.type === type)?.value ?? '';
  return `${get('year')}-${get('month')}-${get('day')}T${get('hour')}:${get('minute')}`;
}

/** Minimal CSV parser (quotes, commas, CRLF). Returns header names and row objects. */
export function parseCsv(text: string): { headers: string[]; rows: Record<string, string>[] } {
  const out: string[][] = [];
  let row: string[] = [];
  let cell = '';
  let quoted = false;
  const src = text.replace(/^﻿/, '');
  for (let i = 0; i < src.length; i++) {
    const c = src[i];
    if (quoted) {
      if (c === '"' && src[i + 1] === '"') {
        cell += '"';
        i++;
      } else if (c === '"') {
        quoted = false;
      } else {
        cell += c;
      }
      continue;
    }
    if (c === '"') {
      quoted = true;
    } else if (c === ',' || c === ';' || c === '\t') {
      row.push(cell);
      cell = '';
    } else if (c === '\n' || c === '\r') {
      if (c === '\r' && src[i + 1] === '\n') {
        i++;
      }
      row.push(cell);
      cell = '';
      if (row.some((v) => v.trim() !== '')) {
        out.push(row);
      }
      row = [];
    } else {
      cell += c;
    }
  }
  row.push(cell);
  if (row.some((v) => v.trim() !== '')) {
    out.push(row);
  }
  const headers = (out.shift() ?? []).map((h) => h.trim());
  const rows = out.map((cells) => {
    const obj: Record<string, string> = {};
    headers.forEach((h, idx) => {
      obj[h] = (cells[idx] ?? '').trim();
    });
    return obj;
  });
  return { headers, rows };
}

export function csvCell(value: string): string {
  return /[",\n;]/.test(value) ? `"${value.replace(/"/g, '""')}"` : value;
}

export function downloadText(filename: string, body: string, mime = 'text/csv;charset=utf-8'): void {
  const blob = new Blob([body], { type: mime });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  a.click();
  URL.revokeObjectURL(url);
}

/** Variables every message can use, in the order the chip bar shows them. */
export const BUILTIN_VARIABLES = ['first_name', 'name', 'due_date', 'due_time', 'due_weekday', 'business_name', 'callback_number'] as const;

/** Label for a call result or response: the translated name when there is one, otherwise "change_requested" → "Change requested". */
export function resultLabel(t: (key: string, vars?: Record<string, string | number>) => string, value: string): string {
  if (!value) {
    return '—';
  }
  const key = `result.${value}`;
  const s = t(key);
  if (s !== key) {
    return s;
  }
  const words = value.replace(/_/g, ' ');
  return words.charAt(0).toUpperCase() + words.slice(1);
}
