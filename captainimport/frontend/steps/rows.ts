/** Shared row types and plain-words helpers for the import review tables. */

/** Row types whose name can be changed before import. */
export const NAMED = new Set([
  'team',
  'person',
  'extension',
  'device',
  'contact',
  'contact_list',
  'favorite',
  'prompt',
  'announcement',
  'moh_class',
  'trunk',
  'outbound_route',
  'calling_policy',
  'businesshours_schedule',
  'businesshours_profile',
  'ringgroup',
  'queue',
  'ivr',
  'conference',
  'page',
  'parking_lot',
  'feature_code',
  'inbound_route',
]);

export type Issue = {
  severity: string;
  code: string;
  field?: string;
  message_params?: Record<string, string | number>;
  suggestion?: Record<string, unknown> | null;
};

export type Item = {
  id: string;
  kind: string;
  source_key: string;
  natural_key: string;
  status: string;
  include?: boolean;
  mode?: string;
  payload?: Record<string, unknown>;
  issues?: Issue[];
  decision?: {
    include?: boolean;
    mode?: string;
    number?: string;
    name?: string;
    person_ref?: string;
    owner_ref?: string;
    drop_email?: boolean;
    email?: string;
    username?: string;
    link_login?: string;
    destination_type?: string;
    destination_id?: string;
  };
};

export type Patch = {
  include?: boolean;
  mode?: string;
  number?: string;
  name?: string;
  person_ref?: string;
  owner_ref?: string;
  drop_email?: boolean;
  email?: string;
  username?: string;
  link_login?: string;
  destination_type?: string;
  destination_id?: string;
};

export function field(payload: Record<string, unknown>, key: string): string {
  const value = payload[key];
  if (typeof value === 'string') {
    return value.trim();
  }
  if (typeof value === 'number' && Number.isFinite(value)) {
    return String(value);
  }
  return '';
}

export function tail(ref: string): string {
  const parts = ref.split(':').filter((part) => part !== '');
  return parts[parts.length - 1] ?? ref;
}

export function backupTitle(item: Item): string {
  const payload = item.payload ?? {};
  if (item.kind === 'team_member') {
    const person = tail(field(payload, 'person_ref'));
    const team = tail(field(payload, 'team_ref'));
    if (person !== '' && team !== '') {
      return `${person} · ${team}`;
    }
  }
  if (item.kind === 'person_extension_link') {
    const person = tail(field(payload, 'person_ref'));
    const desk = tail(field(payload, 'extension_ref'));
    if (person !== '' && desk !== '') {
      return `${person} · ${desk}`;
    }
  }
  if (item.kind === 'cdr_record') {
    const from = field(payload, 'source');
    const to = field(payload, 'destination');
    if (from !== '' || to !== '') {
      return `${from} → ${to}`;
    }
  }
  return (
    field(payload, 'display_name') ||
    field(payload, 'name') ||
    field(payload, 'label') ||
    field(payload, 'caller_name') ||
    field(payload, 'number') ||
    field(payload, 'primary_number') ||
    tail(item.natural_key)
  );
}

/** Voicemail rows in plain words: whose mailbox, who left it, when and how long. */
export function voicemailText(t: (key: string, vars?: Record<string, string>) => string, item: Item): { title: string; detail: string } | null {
  if (item.kind !== 'vm_message' && item.kind !== 'vm_greeting') {
    return null;
  }
  const payload = item.payload ?? {};
  const box = field(payload, 'mailbox') || tail(field(payload, 'extension_ref'));
  const title = t('vm.mailbox', { box });
  if (item.kind === 'vm_greeting') {
    const slot = field(payload, 'slot');
    const label = t(`vm.slot.${slot}`);
    return { title, detail: label !== `vm.slot.${slot}` ? label : slot };
  }
  const name = field(payload, 'caller_name');
  const number = field(payload, 'caller_id');
  const from = name !== '' && number !== '' && name !== number ? `${name} (${number})` : name || number;
  const bits = [from !== '' ? t('vm.from', { from }) : t('vm.from_unknown')];
  const folder = field(payload, 'folder');
  if (folder !== '') {
    const label = t(`vm.folder.${folder}`);
    bits.push(label !== `vm.folder.${folder}` ? label : folder);
  }
  const at = field(payload, 'received_at');
  if (at !== '') {
    const when = new Date(at.includes('T') || at.endsWith('Z') ? at : `${at.replace(' ', 'T')}Z`);
    bits.push(Number.isNaN(when.getTime()) ? at : when.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }));
  }
  const ms = Number(payload.duration_ms ?? 0);
  if (ms > 0) {
    const secs = Math.round(ms / 1000);
    bits.push(`${Math.floor(secs / 60)}:${String(secs % 60).padStart(2, '0')}`);
  }
  return { title, detail: bits.join(' · ') };
}

export function backupDetail(item: Item, title: string): string {
  const payload = item.payload ?? {};
  const bits: string[] = [];
  const push = (value: string) => {
    if (value !== '' && value !== title && !bits.includes(value)) {
      bits.push(value);
    }
  };
  switch (item.kind) {
    case 'person':
      push(field(payload, 'username'));
      push(field(payload, 'email'));
      push(field(payload, 'default_extension'));
      break;
    case 'person_role':
      push(field(payload, 'role'));
      push(tail(field(payload, 'person_ref')));
      break;
    case 'extension':
      push(field(payload, 'number'));
      push(field(payload, 'email'));
      break;
    case 'device':
      push(field(payload, 'type'));
      push(tail(field(payload, 'extension_ref')));
      break;
    case 'vm_mailbox':
    case 'vm_message':
    case 'vm_greeting':
      push(tail(field(payload, 'mailbox') || field(payload, 'extension_ref')));
      push(field(payload, 'folder'));
      push(field(payload, 'caller_id'));
      break;
    case 'contact':
    case 'favorite':
      push(field(payload, 'primary_number') || field(payload, 'number'));
      push(field(payload, 'email'));
      push(field(payload, 'organization'));
      break;
    case 'contact_list':
      push(field(payload, 'list_type'));
      break;
    case 'trunk':
      push(field(payload, 'host'));
      push(field(payload, 'username'));
      break;
    case 'inbound_route':
      push(field(payload, 'did'));
      push(field(payload, 'cid'));
      break;
    case 'outbound_route':
    case 'calling_policy':
      push(field(payload, 'pattern') || field(payload, 'dial_pattern'));
      break;
    case 'cdr_record':
      push(field(payload, 'direction'));
      push(field(payload, 'disposition'));
      push(field(payload, 'start_at'));
      break;
    case 'recording_item':
      push(field(payload, 'start_at'));
      break;
    default:
      push(field(payload, 'number'));
      push(field(payload, 'did'));
  }
  return bits.slice(0, 3).join(' · ');
}

export function issueText(
  t: (key: string, vars?: Record<string, string | number>) => string,
  issue: Issue,
): string {
  const vars: Record<string, string | number> = {
    code: issue.code,
    field: issue.field ?? '',
    ...(issue.message_params ?? {}),
  };
  if (issue.code === 'detail_dropped' && issue.field) {
    vars.field = t(`people.field.${issue.field}`);
  }
  const sug = issue.suggestion ?? {};
  if (typeof sug.username === 'string') {
    vars.username = sug.username;
  }
  if (typeof sug.link_login === 'string') {
    vars.link_login = sug.link_login;
  }
  if (typeof sug.number === 'string') {
    vars.suggestion = sug.number;
  }
  if (typeof sug.text === 'string') {
    vars.text = sug.text;
  }
  return t(`issue.${issue.code}`, vars);
}

export function extOf(item: Item): string {
  const payload = item.payload ?? {};
  const ext = field(payload, 'default_extension') || field(payload, 'number');
  if (ext !== '' && ext !== 'none' && ext !== '0') {
    return ext;
  }
  const username = field(payload, 'username');
  return /^[0-9]{2,8}$/.test(username) ? username : '';
}

export function mappedName(item: Item, saved: string): string {
  if (saved !== '') {
    return saved;
  }
  const payload = item.payload ?? {};
  const username = field(payload, 'username');
  const ext = field(payload, 'default_extension') || field(payload, 'number');
  const display = field(payload, 'display_name') || field(payload, 'name') || field(payload, 'label');
  const bare = display.replace(/^(?:ext|extension)[\s._-]*/i, '').trim();
  if (
    (item.kind === 'person' || item.kind === 'extension') &&
    (display === '' || bare.toLowerCase() === username.toLowerCase() || bare.toLowerCase() === ext.toLowerCase())
  ) {
    return username || ext || display;
  }
  return display || backupTitle(item);
}

