/** The extension record: its type, its form, and what is sent back. */
import { errorCodes } from '@captaincore/api';

export type UserLink = { id: string; username: string; display_name: string; role: string };
export type DeviceLink = {
  id: string;
  endpoint: string;
  type: string;
  transport: string;
  codecs?: string;
  dtmf_mode?: string;
  max_contacts?: number;
  qualify_frequency?: number;
  force_rport?: boolean;
  rewrite_contact?: boolean;
  rtp_symmetric?: boolean;
  direct_media?: boolean;
  registered: boolean;
};
export type Row = {
  id: string;
  number: string;
  display_name: string;
  email?: string;
  outbound_cid?: string;
  emergency_cid?: string;
  language?: string;
  timezone?: string;
  mobile?: string;
  department?: string;
  team_id?: string;
  calling_policy_id?: string;
  calling_outside_policy_id?: string;
  calling_internal_policy_id?: string;
  calling_summary?: string;
  ring_timeout?: number;
  call_waiting?: boolean;
  dnd?: boolean;
  vm_enabled?: boolean;
  vm_pin?: string;
  vm_email_mode?: string;
  vm_attach_format?: string;
  fwd_always?: string;
  fwd_busy?: string;
  fwd_noanswer?: string;
  fwd_unavailable?: string;
  fmfm_enabled?: boolean;
  fmfm_strategy?: string;
  fmfm_list?: string;
  cf_enabled?: boolean;
  record_inbound?: string;
  record_outbound?: string;
  call_group?: string;
  pickup_group?: string;
  account_code?: string;
  notes?: string;
  device_count?: number;
  virtual?: boolean;
  endpoint?: string | null;
  sip_username?: string | null;
  sip_domain?: string | null;
  sip_secret?: string | null;
  web_password?: string | null;
  user?: UserLink | null;
  device?: DeviceLink | null;
  has_portal_user?: boolean;
};

export function apiMessage(
  res: { status: number; data: Record<string, unknown> },
  fallback: string,
  t: (key: string) => string,
): string {
  if (typeof res.data.message === 'string' && res.data.message.trim() !== '') {
    return res.data.message;
  }
  if (res.status === 409) {
    return res.data.error === 'tenant_required' ? t('error.tenant') : fallback;
  }
  if (res.status === 422) {
    const fields = res.data.fields as Record<string, string[]> | undefined;
    const applyMsg = fields?.apply?.[0];
    if (typeof applyMsg === 'string' && applyMsg.trim() !== '') {
      return applyMsg;
    }
    if (errorCodes(res.data, 'number').includes('unique')) {
      return t('error.numberUnique');
    }
    if (errorCodes(res.data, 'password').includes('too_short')) {
      return t('error.userPasswordShort');
    }
    if (fields?.count) {
      return t('error.rangeMax');
    }
    if (fields?.start) {
      return t('error.rangeBounds');
    }
    return fallback;
  }
  return fallback;
}

export function nextFreeRange(startHint: string, remaining: number): { start: string; end: string } {
  const start = Number(startHint);
  const from = Number.isFinite(start) && start >= 100 ? start : 1001;
  const want = Math.min(5, Math.max(1, remaining > 0 ? remaining : 1));
  return { start: String(from), end: String(from + want - 1) };
}

function lastDigits(number: string, n: number): string {
  return number.padStart(n, '0').slice(-n);
}

export function generateSecret(): string {
  const bytes = new Uint8Array(8);
  crypto.getRandomValues(bytes);
  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
}

export function expandPinTemplate(template: string, number: string): string {
  const t = template.trim();
  const source = t === '' ? '{number}' : t;
  return source
    .replaceAll('{number}', number)
    .replaceAll('{ext}', number)
    .replaceAll('{reverse}', [...number].reverse().join(''))
    .replaceAll('{last2}', lastDigits(number, 2))
    .replaceAll('{last3}', lastDigits(number, 3))
    .replaceAll('{last4}', lastDigits(number, 4))
    .replaceAll('{rand4}', '••••')
    .replaceAll('{rand6}', '••••••');
}

export type FormState = {
  number: string;
  display_name: string;
  email: string;
  outbound_cid: string;
  emergency_cid: string;
  mobile: string;
  department: string;
  team_id: string;
  calling_policy_id: string;
  calling_outside_policy_id: string;
  calling_internal_policy_id: string;
  virtual: boolean;
  device_type: string;
  transport: string;
  codecs: string;
  dtmf_mode: string;
  max_contacts: string;
  qualify_frequency: string;
  force_rport: boolean;
  rewrite_contact: boolean;
  rtp_symmetric: boolean;
  direct_media: boolean;
  ring_timeout: string;
  call_waiting: boolean;
  dnd: boolean;
  vm_enabled: boolean;
  vm_pin: string;
  vm_email_mode: string;
  vm_attach_format: string;
  fwd_always: string;
  fwd_busy: string;
  fwd_noanswer: string;
  fwd_unavailable: string;
  fmfm_enabled: boolean;
  fmfm_strategy: string;
  fmfm_list: string;
  record_inbound: string;
  record_outbound: string;
  call_group: string;
  pickup_group: string;
  account_code: string;
  notes: string;
  user_password: string;
  sip_password: string;
};

const EMPTY: FormState = {
  number: '',
  display_name: '',
  email: '',
  outbound_cid: '',
  emergency_cid: '',
  mobile: '',
  department: '',
  team_id: '',
  calling_policy_id: '',
  calling_outside_policy_id: '',
  calling_internal_policy_id: '',
  virtual: false,
  device_type: 'desk_phone',
  transport: 'udp',
  codecs: 'ulaw,alaw,g722',
  dtmf_mode: 'rfc4733',
  max_contacts: '1',
  qualify_frequency: '60',
  force_rport: true,
  rewrite_contact: true,
  rtp_symmetric: true,
  direct_media: false,
  ring_timeout: '30',
  call_waiting: true,
  dnd: false,
  vm_enabled: false,
  vm_pin: '',
  vm_email_mode: 'off',
  vm_attach_format: 'wav',
  fwd_always: '',
  fwd_busy: '',
  fwd_noanswer: '',
  fwd_unavailable: '',
  fmfm_enabled: false,
  fmfm_strategy: 'hunt',
  fmfm_list: '',
  record_inbound: 'no',
  record_outbound: 'no',
  call_group: '',
  pickup_group: '',
  account_code: '',
  notes: '',
  user_password: '',
  sip_password: '',
};

export type Seats = { used: number; max: number; remaining: number };

export type TeamOpt = { id: string; name: string; seed_key?: string | null };

export function pickTeamId(teams: TeamOpt[], preferred?: string, department?: string): string {
  if (preferred) {
    if (teams.length === 0 || teams.some((row) => row.id === preferred)) {
      return preferred;
    }
  }
  const byName = department ? teams.find((row) => row.name === department) : undefined;
  if (byName) {
    return byName.id;
  }
  const general = teams.find((row) => row.seed_key === 'general');
  return general?.id ?? teams[0]?.id ?? '';
}

export function formWithSecrets(): FormState {
  return { ...EMPTY, user_password: generateSecret(), sip_password: generateSecret() };
}

export function fromRow(row: Row): FormState {
  return {
    ...EMPTY,
    number: row.number,
    display_name: row.display_name,
    email: row.email ?? '',
    outbound_cid: row.outbound_cid ?? '',
    emergency_cid: row.emergency_cid ?? '',
    mobile: row.mobile ?? '',
    department: row.department ?? '',
    team_id: row.team_id ?? '',
    calling_policy_id: (row as { calling_outside_policy_id?: string; calling_policy_id?: string }).calling_outside_policy_id
      ?? (row as { calling_policy_id?: string }).calling_policy_id
      ?? '',
    calling_outside_policy_id: (row as { calling_outside_policy_id?: string; calling_policy_id?: string }).calling_outside_policy_id
      ?? (row as { calling_policy_id?: string }).calling_policy_id
      ?? '',
    calling_internal_policy_id: (row as { calling_internal_policy_id?: string }).calling_internal_policy_id ?? '',
    virtual: row.virtual === true || row.device_count === 0,
    device_type: row.device?.type ?? 'desk_phone',
    transport: row.device?.transport ?? 'udp',
    codecs: row.device?.codecs ?? 'ulaw,alaw,g722',
    dtmf_mode: row.device?.dtmf_mode ?? 'rfc4733',
    max_contacts: String(row.device?.max_contacts ?? 1),
    qualify_frequency: String(row.device?.qualify_frequency ?? 60),
    force_rport: row.device?.force_rport ?? true,
    rewrite_contact: (row.device?.type ?? 'desk_phone') === 'webrtc' ? true : (row.device?.rewrite_contact ?? true),
    rtp_symmetric: row.device?.rtp_symmetric ?? true,
    direct_media: (row.device?.type ?? 'desk_phone') === 'webrtc' ? false : (row.device?.direct_media ?? false),
    ring_timeout: String(row.ring_timeout ?? 30),
    call_waiting: row.call_waiting !== false,
    dnd: row.dnd === true,
    vm_enabled: row.vm_enabled === true,
    vm_pin: row.vm_pin ?? '',
    vm_email_mode: row.vm_email_mode ?? 'off',
    vm_attach_format: row.vm_attach_format ?? 'wav',
    fwd_always: row.fwd_always ?? '',
    fwd_busy: row.fwd_busy ?? '',
    fwd_noanswer: row.fwd_noanswer ?? '',
    fwd_unavailable: row.fwd_unavailable ?? '',
    fmfm_enabled: row.fmfm_enabled === true,
    fmfm_strategy: row.fmfm_strategy === 'ringall' ? 'ringall' : 'hunt',
    fmfm_list: row.fmfm_list ?? '',
    record_inbound: row.record_inbound ?? 'no',
    record_outbound: row.record_outbound ?? 'no',
    call_group: row.call_group ?? '',
    pickup_group: row.pickup_group ?? '',
    account_code: row.account_code ?? '',
    notes: row.notes ?? '',
  };
}

export function payloadFromForm(form: FormState): Record<string, unknown> {
  const body: Record<string, unknown> = {
    number: form.number,
    display_name: form.display_name || form.number,
    email: form.email,
    outbound_cid: form.outbound_cid,
    emergency_cid: form.emergency_cid,
    mobile: form.mobile,
    department: form.department,
    team_id: form.team_id,
    calling_policy_id: form.calling_outside_policy_id || form.calling_policy_id,
    calling_outside_policy_id: form.calling_outside_policy_id || form.calling_policy_id,
    calling_internal_policy_id: form.calling_internal_policy_id,
    device_type: form.device_type,
    transport: form.transport,
    codecs: form.codecs,
    dtmf_mode: form.dtmf_mode,
    max_contacts: Number(form.max_contacts) || 1,
    qualify_frequency: Number(form.qualify_frequency) || 0,
    force_rport: form.force_rport,
    rewrite_contact: form.device_type === 'webrtc' ? true : form.rewrite_contact,
    rtp_symmetric: form.rtp_symmetric,
    direct_media: form.device_type === 'webrtc' ? false : form.direct_media,
    ring_timeout: Number(form.ring_timeout) || 30,
    call_waiting: form.call_waiting,
    dnd: form.dnd,
    vm_enabled: form.vm_enabled,
    vm_pin: form.vm_pin,
    vm_email_mode: form.vm_email_mode,
    vm_attach_format: form.vm_attach_format,
    fwd_always: form.fwd_always,
    fwd_busy: form.fwd_busy,
    fwd_noanswer: form.fwd_noanswer,
    fwd_unavailable: form.fwd_unavailable,
    fmfm_enabled: form.fmfm_enabled,
    fmfm_strategy: form.fmfm_strategy,
    fmfm_list: form.fmfm_list,
    record_inbound: form.record_inbound,
    record_outbound: form.record_outbound,
    call_group: form.call_group,
    pickup_group: form.pickup_group,
    account_code: form.account_code,
    notes: form.notes,
  };
  if (form.user_password.trim() !== '') {
    body.password = form.user_password.trim();
  }
  if (!form.virtual && form.sip_password.trim() !== '') {
    body.sip_secret = form.sip_password.trim();
  }
  return body;
}


export type Policy = { id: string; name: string; kind: string; summary: string };

export function readPolicies(value: unknown): Policy[] {
  return Array.isArray(value)
    ? (value as Array<Partial<Policy> & { id: string; name: string }>).map((p) => ({ id: p.id, name: p.name, kind: p.kind ?? 'outside', summary: p.summary ?? '' }))
    : [];
}

export function isVirtual(row: Row): boolean {
  return row.virtual === true || row.device_count === 0;
}
