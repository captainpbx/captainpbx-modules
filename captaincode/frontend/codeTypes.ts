import { api, formatApiError } from '@captaincore/api';

export type Target = {
  kind: 'page' | 'ringgroup' | 'extension' | 'phone';
  target_id: string | null;
  phone_number: string;
  label: string;
  name?: string;
  missing?: boolean;
  ring_time: number;
  retries: number;
  retry_gap: number;
};

export type Code = {
  id: string;
  name: string;
  short_name: string;
  description: string;
  category: string;
  color: string;
  priority: 'emergency' | 'urgent' | 'information';
  dial_number: string;
  ask_location: 'off' | 'optional' | 'required';
  location_attempts: number;
  ask_confirm: boolean;
  confirm_key: string;
  cancel_key: string;
  allow_mode: 'all' | 'list';
  callers: { kind: 'extension' | 'team'; ref_id: string }[];
  people: Person[];
  duplicate_policy: 'new' | 'join_rebroadcast' | 'join_notify';
  message_text: string;
  message_prompt_id: string | null;
  voice: string;
  repeat_count: number;
  repeat_interval: number;
  tone: boolean;
  allclear_enabled: boolean;
  allclear_text: string;
  allclear_prompt_id: string | null;
  enabled: boolean;
  live: boolean;
  targets: Target[];
  updated_at?: string;
  updated_by?: string;
};

export type PersonRole = 'caller' | 'manager';
export type Person = { role: PersonRole; kind: 'extension' | 'team'; ref_id: string };

export type Draft = Omit<Code, 'id' | 'live' | 'updated_at' | 'updated_by'> & { id?: string; live?: boolean };

export type Pick = { id: string; number: string; name: string; enabled?: boolean; busy_mode?: string; team_id?: string };
export type Prompt = { id: string; name: string; stream_url: string };
export type TemplateSet = { key: string; label: string; note: string; codes: Partial<Draft>[] };

export type Settings = {
  organization_name: string;
  default_voice: string;
  language: string;
  alert_email: string;
  open_warning_minutes: number;
  test_extension: string;
};

export type Options = {
  page_groups: Pick[];
  ring_groups: Pick[];
  extensions: Pick[];
  teams: { id: string; name: string }[];
  prompts: Prompt[];
  voices: { id: string; label: string; language: string }[];
  voice_available: boolean;
  templates: TemplateSet[];
  colors: string[];
  settings: Settings;
  can: { write: boolean; respond: boolean; activate: boolean; record: boolean };
};

export type Location = { id: string; number: string; name: string; department: string; building: string; floor: string; prompt_id: string | null; enabled: boolean };

export type IncidentRow = {
  id: string;
  number: string;
  code_id: string | null;
  code: { name?: string; short_name?: string; color?: string; priority?: string; dial_number?: string };
  priority: string;
  location_number: string;
  location_name: string;
  department: string;
  status: 'active' | 'acknowledged' | 'resolved' | 'false_alarm' | 'cancelled';
  trigger_method: string;
  trigger_extension: string;
  trigger_user: string;
  activated_at: string;
  first_response_at: string | null;
  acknowledged_by: string | null;
  resolved_by: string | null;
  resolved_at: string | null;
  resolution_notes: string;
  duration_seconds: number;
  repeat_activations: number;
  is_test: boolean;
  recorded_late: boolean;
};

export type Action = {
  id: string;
  ref: string;
  kind: string;
  target: { kind?: string; name?: string; number?: string; label?: string };
  status: string;
  attempts: number;
  started_at: string | null;
  connected_at: string | null;
  ended_at: string | null;
  answered_by: string | null;
  error: string | null;
  retry_count: number;
};

export type Response = { id: string; kind: string; channel: string; who: string; at: string; late: boolean };
export type TimelineEntry = { at: string; type: string; actor: string; extension: string; data: Record<string, unknown> };
export type IncidentDetail = { incident: IncidentRow; actions: Action[]; responses: Response[]; timeline: TimelineEntry[] };

export const OPEN = ['active', 'acknowledged'];

/** Languages Captain AI has voices for (empty when Captain AI is not set up). */
export function voiceLanguages(o: Options): string[] {
  return [...new Set(o.voices.map((v) => v.language))].sort();
}

/** Voices for one language only, so the list stays short. Base language matches too (en ~ en-US). */
export function voicesFor(o: Options, language: string): Options['voices'] {
  const base = (language || 'en').split('-')[0];
  return o.voices.filter((v) => v.language === language || v.language.split('-')[0] === base);
}

export function languageName(code: string): string {
  try {
    return new Intl.DisplayNames([navigator.language || 'en'], { type: 'language' }).of(code) ?? code;
  } catch {
    return code;
  }
}

export async function call<T = Record<string, unknown>>(method: string, url: string, body?: Record<string, unknown>): Promise<T> {
  const res = await api(method, url, body);
  if (!res.ok) {
    const err = new Error(formatApiError(res.data, `Request failed (${res.status})`)) as Error & { fields?: Record<string, string[]> };
    const fields = (res.data.fields ?? res.data.errors) as Record<string, string[]> | undefined;
    if (fields && typeof fields === 'object') {
      err.fields = fields;
    }
    throw err;
  }
  return res.data as T;
}

/** Server times are UTC ("YYYY-MM-DD HH:MM:SS"); show them in the browser's time. */
export function when(utc: string | null | undefined): string {
  if (!utc) {
    return '—';
  }
  const d = new Date(utc.replace(' ', 'T') + 'Z');
  return Number.isNaN(d.getTime()) ? utc : d.toLocaleString();
}

export function duration(seconds: number | null | undefined): string {
  if (seconds === null || seconds === undefined) {
    return '—';
  }
  if (seconds < 60) {
    return `${seconds}s`;
  }
  if (seconds < 3600) {
    return `${Math.floor(seconds / 60)}m ${seconds % 60}s`;
  }
  return `${Math.floor(seconds / 3600)}h ${Math.floor((seconds % 3600) / 60)}m`;
}

export function blankDraft(o: Options): Draft {
  return {
    name: '',
    short_name: '',
    description: '',
    category: '',
    color: 'red',
    priority: 'emergency',
    dial_number: '',
    ask_location: 'optional',
    location_attempts: 2,
    ask_confirm: false,
    confirm_key: '1',
    cancel_key: '*',
    allow_mode: 'all',
    callers: [],
    people: [],
    duplicate_policy: 'new',
    message_text: '',
    message_prompt_id: null,
    voice: o.settings.default_voice ?? '',
    repeat_count: 3,
    repeat_interval: 5,
    tone: true,
    allclear_enabled: true,
    allclear_text: '',
    allclear_prompt_id: null,
    enabled: true,
    targets: [],
  };
}

export function fromTemplate(o: Options, t: Partial<Draft>): Draft {
  return { ...blankDraft(o), ...t, targets: [], callers: [], people: [] };
}

export function payload(d: Draft): Record<string, unknown> {
  const { id: _id, live: _live, callers: _callers, ...rest } = d;
  return { ...rest, people: d.people ?? [] } as Record<string, unknown>;
}
