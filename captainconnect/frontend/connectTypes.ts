import { api, formatApiError } from '@captaincore/api';

export type Ability = 'events' | 'lookup' | 'calls' | 'listen' | 'talk' | 'data' | 'config';
export type Purpose = 'crm' | 'recording' | 'assistant' | 'reporting' | 'custom';

export type App = {
  id: string;
  name: string;
  purpose: Purpose;
  abilities: Ability[];
  webhook_url: string;
  event_types: string[];
  mask_numbers: boolean;
  enabled: boolean;
  failing_since: string | null;
  last_success_at: string | null;
  last_error: string;
  has_key: boolean;
  created_at: string;
};

export type Credentials = {
  refresh_token: string;
  access_token: string;
  expires_in: number;
  signing_secret: string | null;
};

export type EventType = { type: string; group: string; description: string; example: Record<string, unknown> };

export type Options = {
  abilities: Ability[];
  purposes: Record<Purpose, Ability[]>;
  events: EventType[];
  flow_actions: string[];
  settings: { screen_pop_url: string };
  base_url: string;
  can: { write: boolean };
};

export type Delivery = {
  id: string;
  app_id: string;
  app_name: string;
  status: 'pending' | 'delivered' | 'failed' | 'skipped';
  attempts: number;
  http_code: number | null;
  latency_ms: number | null;
  error: string;
  next_at: string | null;
  last_at: string | null;
  event: { id: string; type: string; occurred_at: string; data: Record<string, unknown> };
};

export type FlowKind = 'flow' | 'lookup' | 'listen' | 'talk';

export type Flow = {
  id: string;
  kind: FlowKind;
  name: string;
  app_id: string;
  app_name: string;
  url: string;
  timeout: number;
  next_type: string;
  next_id: string | null;
  next_arg: string | null;
  next_label: string;
  enabled: boolean;
};

export type Stream = {
  stream_id: string;
  flow_id: string;
  call_id: string;
  mode: string;
  status: string;
  seconds: number;
  error: string;
  created_at: string;
};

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

export function fieldErrors(e: unknown): Record<string, string> {
  const f = (e as { fields?: Record<string, string[]> }).fields ?? {};
  const out: Record<string, string> = {};
  for (const [k, v] of Object.entries(f)) {
    out[k] = Array.isArray(v) ? v.join(' ') : String(v);
  }
  return out;
}

/** Server times are UTC ("YYYY-MM-DD HH:MM:SS" or ISO); show them in the browser's time. */
export function when(utc: string | null | undefined): string {
  if (!utc) {
    return '—';
  }
  const d = new Date(utc.includes('T') ? utc : utc.replace(' ', 'T') + 'Z');
  return Number.isNaN(d.getTime()) ? utc : d.toLocaleString();
}
