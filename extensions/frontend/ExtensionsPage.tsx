import { useEffect, useState, useRef, type FormEvent, type ReactNode } from 'react';
import { api, errorCodes, type AuthUser, type Tenant } from '@captaincore/api';
import { notifyApplyStateChanged } from '@captaincore/HeaderSyncApply';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, Confirm, Field, Fields, Modal, Page, Pagination, Spinner, Table, Tabs, Toggle, Toolbar, useToast } from '@captaincore/ui';

type UserLink = { id: string; username: string; display_name: string; role: string };
type DeviceLink = {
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
type Row = {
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

const TABS = [
  { id: 'general', label: 'General' },
  { id: 'sip', label: 'SIP' },
  { id: 'voicemail', label: 'Voicemail' },
  { id: 'forwarding', label: 'Forwarding' },
  { id: 'features', label: 'Features' },
] as const;

const PIN_HELP =
  'Each extension can have its own PIN. Use {number} for the full extension, {reverse} for the digits backwards (1024 → 4201), {last4} / {last3} / {last2} for the last digits, or {rand4} for a random 4-digit PIN. Example: 12{number} becomes 121001. Leave empty to use the extension number.';

type Seats = { used: number; max: number; remaining: number };

function apiMessage(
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

function nextFreeRange(startHint: string, remaining: number): { start: string; end: string } {
  const start = Number(startHint);
  const from = Number.isFinite(start) && start >= 100 ? start : 1001;
  const want = Math.min(5, Math.max(1, remaining > 0 ? remaining : 1));
  return { start: String(from), end: String(from + want - 1) };
}

function flag(on: boolean): { tone: 'ok' | 'muted'; label: string } {
  return on ? { tone: 'ok', label: 'On' } : { tone: 'muted', label: 'Off' };
}

function vmEmailFlag(row: Row): { tone: 'ok' | 'muted' | 'warn'; label: string; title: string } {
  if (row.vm_enabled === false) {
    return { tone: 'muted', label: '—', title: 'Voicemail disabled' };
  }
  const mode = (row.vm_email_mode ?? 'off').toLowerCase();
  const hasEmail = (row.email ?? '').trim() !== '';
  if (mode === 'attach') {
    return {
      tone: hasEmail ? 'ok' : 'warn',
      label: 'Attach',
      title: hasEmail ? 'Notify + attach audio' : 'Notify + attach — set an email on the extension',
    };
  }
  if (mode === 'notify') {
    return {
      tone: hasEmail ? 'ok' : 'warn',
      label: 'Notify',
      title: hasEmail ? 'Notify only' : 'Notify only — set an email on the extension',
    };
  }
  return { tone: 'muted', label: 'Off', title: 'Voicemail to email off' };
}

function cfFlag(dest?: string): { tone: 'ok' | 'muted'; label: string; title: string } {
  const target = (dest ?? '').trim();
  const on = target !== '';
  return {
    tone: on ? 'ok' : 'muted',
    label: on ? 'On' : 'Off',
    title: on ? target : '',
  };
}

function lastDigits(number: string, n: number): string {
  return number.padStart(n, '0').slice(-n);
}

function generateSecret(): string {
  const bytes = new Uint8Array(8);
  crypto.getRandomValues(bytes);
  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
}

function expandPinTemplate(template: string, number: string): string {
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

type FormState = {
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

type TeamOpt = { id: string; name: string; seed_key?: string | null };

function pickTeamId(teams: TeamOpt[], preferred?: string, department?: string): string {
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

function formWithSecrets(): FormState {
  return { ...EMPTY, user_password: generateSecret(), sip_password: generateSecret() };
}

function fromRow(row: Row): FormState {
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

function payloadFromForm(form: FormState): Record<string, unknown> {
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

export const routePath = '/extensions';

function canOpenPortal(user: AuthUser | null | undefined): boolean {
  if (!user) {
    return false;
  }
  if (user.platform_readonly) {
    return false;
  }
  if (user.is_platform_admin) {
    return true;
  }
  return (user.permissions ?? []).includes('extensions.portal_open');
}

export function ExtensionsPage({
  tenant = null,
  user = null,
}: {
  tenant?: Tenant | null;
  user?: AuthUser | null;
}) {
  const t = useT('extensions');
  const toast = useToast();
  const portalOpenAllowed = canOpenPortal(user);
  const [rows, setRows] = useState<Row[]>([]);
  const [portalBusyId, setPortalBusyId] = useState<string | null>(null);
  const [filter, setFilter] = useState('');
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(25);
  const [pageCount, setPageCount] = useState(1);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [nextNumber, setNextNumber] = useState('1001');
  const [selected, setSelected] = useState<Record<string, boolean>>({});
  const [confirmBulk, setConfirmBulk] = useState(false);
  const [pageError, setPageError] = useState<string | null>(null);
  const [modalError, setModalError] = useState<string | null>(null);
  const [busy, setBusy] = useState<'add' | 'edit' | 'express' | null>(null);
  const [editSipSecret, setEditSipSecret] = useState<string | null>(null);
  const [sipOriginal, setSipOriginal] = useState<string | null>(null);
  const [sipVisible, setSipVisible] = useState(false);
  const [sipLoading, setSipLoading] = useState(false);
  const [userPasswordVisible, setUserPasswordVisible] = useState(false);
  const [userPasswordOriginal, setUserPasswordOriginal] = useState('');
  const [userPasswordDirty, setUserPasswordDirty] = useState(false);
  const [createSipVisible, setCreateSipVisible] = useState(false);
  const [tab, setTab] = useState('general');
  const [form, setForm] = useState<FormState>(EMPTY);
  const [editing, setEditing] = useState<Row | null>(null);
  const [showAdd, setShowAdd] = useState(false);
  const [showExpress, setShowExpress] = useState(false);
  const [confirmId, setConfirmId] = useState<string | null>(null);
  const [expressStart, setExpressStart] = useState('1001');
  const [expressEnd, setExpressEnd] = useState('1005');
  const [expressPrefix, setExpressPrefix] = useState('User');
  const [expressVm, setExpressVm] = useState(true);
  const [expressPin, setExpressPin] = useState('{number}');
  const [expressSip, setExpressSip] = useState('{number}');
  const [expressSipSameUser, setExpressSipSameUser] = useState(false);
  const [expressVmEmail, setExpressVmEmail] = useState('off');
  const [expressAttachFormat, setExpressAttachFormat] = useState('wav');
  const [seats, setSeats] = useState<Seats | null>(null);
  const [teams, setTeams] = useState<TeamOpt[]>([]);
  const [callingPolicies, setCallingPolicies] = useState<Array<{ id: string; name: string; kind: string; summary: string }>>([]);
  const pendingEditId = useRef<string | null>(
    typeof window !== 'undefined' ? new URLSearchParams(window.location.search).get('edit') : null,
  );
  const loadGen = useRef(0);
  const tenantId = tenant?.id ?? '';

  function setField<K extends keyof FormState>(key: K, value: FormState[K]): void {
    setForm((prev) => {
      const next = { ...prev, [key]: value };
      if (key === 'device_type' && value === 'webrtc') {
        next.direct_media = false;
        next.rewrite_contact = true;
      }
      return next;
    });
  }

  function applyList(data: Record<string, unknown>): void {
    setPageError(null);
    setRows(Array.isArray(data.extensions) ? (data.extensions as Row[]) : []);
    setTotal(typeof data.total === 'number' ? data.total : 0);
    setPageCount(typeof data.page_count === 'number' ? Math.max(1, data.page_count) : 1);
    if (typeof data.next_number === 'string' && data.next_number !== '') {
      setNextNumber(data.next_number);
    }
    const nextSeats = data.seats as Seats | undefined;
    if (nextSeats && typeof nextSeats.remaining === 'number') {
      setSeats(nextSeats);
    }
    if (Array.isArray(data.teams)) {
      setTeams(data.teams as TeamOpt[]);
    }
  }

  async function fetchExtensionList(): Promise<{ ok: boolean; status: number; data: Record<string, unknown> }> {
    const params = new URLSearchParams({
      page: String(page),
      per_page: String(perPage),
    });
    if (query !== '') {
      params.set('q', query);
    }
    let res = await api('GET', '/api/v1/extensions?' + params.toString());
    if (res.status === 409 && tenantId !== '') {
      await new Promise((resolve) => window.setTimeout(resolve, 200));
      res = await api('GET', '/api/v1/extensions?' + params.toString());
    }
    return res;
  }

  async function reload(): Promise<void> {
    const gen = ++loadGen.current;
    if (tenantId === '') {
      setLoading(false);
      setRows([]);
      setTotal(0);
      setPageError(t('error.tenant'));
      return;
    }
    setLoading(true);
    const res = await fetchExtensionList();
    if (gen !== loadGen.current) {
      return;
    }
    setLoading(false);
    if (!res.ok) {
      setPageError(res.status === 409 ? t('error.tenant') : t('error.load'));
      return;
    }
    applyList(res.data);
    const pol = await api('GET', '/api/v1/calling-policy');
    if (gen !== loadGen.current) {
      return;
    }
    if (pol.ok && Array.isArray(pol.data.policies)) {
      setCallingPolicies(
        (pol.data.policies as Array<{ id: string; name: string; kind?: string; summary?: string }>).map((p) => ({
          id: p.id,
          name: p.name,
          kind: p.kind ?? 'outside',
          summary: p.summary ?? '',
        })),
      );
    }
    setSelected({});
  }

  useEffect(() => {
    const timer = window.setTimeout(() => {
      setQuery(filter.trim());
      setPage(1);
    }, 300);
    return () => window.clearTimeout(timer);
  }, [filter]);

  useEffect(() => {
    void reload();
    return () => {
      loadGen.current += 1;
    };
    // reload reads page / perPage / query / tenantId
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [page, perPage, query, tenantId]);

  useEffect(() => {
    const editId = pendingEditId.current;
    if (!editId || loading) {
      return;
    }
    pendingEditId.current = null;
    void (async () => {
      const res = await api('GET', '/api/v1/extensions/' + encodeURIComponent(editId));
      if (!res.ok || !res.data.extension) {
        toast.error(apiMessage(res, t('error.loadOne'), t));
        window.history.replaceState(null, '', '/extensions');
        return;
      }
      await openEdit(res.data.extension as Row);
      window.history.replaceState(null, '', '/extensions');
    })();
    // openEdit is stable enough for one-shot deep link after first list load
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [loading]);

  // Feature codes (*72 toggle / *78) update MariaDB via AMI; refresh list so CF/DND badges stay live.
  useEffect(() => {
    const tick = window.setInterval(() => {
      if (document.visibilityState !== 'visible' || showAdd || editing !== null) {
        return;
      }
      void reloadQuiet();
    }, 5000);
    return () => window.clearInterval(tick);
  }, [page, perPage, query, showAdd, editing]);

  async function reloadQuiet(): Promise<void> {
    if (tenantId === '') {
      return;
    }
    const gen = loadGen.current;
    const res = await fetchExtensionList();
    if (gen !== loadGen.current || !res.ok) {
      return;
    }
    applyList(res.data);
  }

  async function onCreate(event: FormEvent): Promise<void> {
    event.preventDefault();
    if (busy !== null) {
      return;
    }
    const userPassword = form.user_password.trim();
    if (userPassword.length < 10) {
      setModalError(t('error.userPasswordShort'));
      setTab('general');
      return;
    }
    if (!form.virtual && form.sip_password.trim() !== '' && form.sip_password.trim().length < 8) {
      setModalError(t('error.sipPasswordShort'));
      setTab('sip');
      return;
    }
    setBusy('add');
    setModalError(null);
    const res = await api('POST', '/api/v1/extensions', {
      ...payloadFromForm(form),
      virtual: form.virtual,
    });
    setBusy(null);
    if (!res.ok) {
      setModalError(apiMessage(res, t('error.create'), t));
      return;
    }
    setShowAdd(false);
    setForm(EMPTY);
    setTab('general');
    toast.success(t('toast.extension_created'));
    notifyApplyStateChanged();
    await reload();
  }

  async function onSave(event: FormEvent): Promise<void> {
    event.preventDefault();
    if (editing === null || busy !== null) {
      return;
    }
    const body = payloadFromForm(form);
    delete body.password;
    delete body.sip_secret;
    if (userPasswordDirty) {
      const nextPassword = form.user_password.trim();
      if (nextPassword !== '' && nextPassword !== userPasswordOriginal.trim()) {
        if (nextPassword.length < 10) {
          setModalError(t('error.userPasswordShort'));
          setTab('general');
          return;
        }
        body.password = nextPassword;
      }
    }
    setBusy('edit');
    setModalError(null);
    const res = await api('PATCH', '/api/v1/extensions/' + editing.id, body);
    setBusy(null);
    if (!res.ok) {
      setModalError(apiMessage(res, t('error.save'), t));
      return;
    }
    setEditing(null);
    toast.success(t('toast.extension_saved'));
    notifyApplyStateChanged();
    await reload();
  }

  async function onExpress(event: FormEvent): Promise<void> {
    event.preventDefault();
    if (busy !== null) {
      return;
    }
    setBusy('express');
    setModalError(null);
    const res = await api('POST', '/api/v1/extensions/bulk', {
      start: Number(expressStart),
      end: Number(expressEnd),
      name_prefix: expressPrefix,
      vm_enabled: expressVm,
      vm_pin: expressVm ? expressPin : '',
      vm_email_mode: expressVm ? expressVmEmail : 'off',
      vm_attach_format: expressVm && expressVmEmail === 'attach' ? expressAttachFormat : 'wav',
      sip_secret: expressSip.trim() || '{number}',
      sip_same_as_user_password: expressSipSameUser,
    });
    if (!res.ok) {
      setBusy(null);
      setModalError(apiMessage(res, t('error.range'), t));
      return;
    }
    const created = Array.isArray(res.data.extensions) ? (res.data.extensions as Row[]) : [];
    const applyRes = await api('POST', '/api/v1/asterisk/apply', {});
    setBusy(null);
    setShowExpress(false);
    setModalError(null);
    toast.success('Created ' + (res.data.count ?? created.length) + ' extensions');
    if (!applyRes.ok) {
      toast.error(t('error.apply_after_range'));
    }
    notifyApplyStateChanged();
    await reload();
  }

  async function loadWebPassword(id: string, fill = false): Promise<string> {
    const res = await api('GET', '/api/v1/extensions/' + id + '/web-password');
    if (!res.ok) {
      toast.error(apiMessage(res, t('error.userPasswordLoad'), t));
      return '';
    }
    const secret = (res.data.extension as { web_password?: string | null } | undefined)?.web_password ?? '';
    const value = typeof secret === 'string' ? secret : '';
    setUserPasswordOriginal(value);
    if (fill) {
      setField('user_password', value);
    }
    return value;
  }

  async function loadSipSecret(id: string): Promise<string | null> {
    setSipLoading(true);
    const res = await api('GET', '/api/v1/extensions/' + id + '/sip-secret');
    setSipLoading(false);
    if (!res.ok) {
      toast.error(apiMessage(res, t('error.sipLoad'), t));
      return null;
    }
    const body = res.data.extension as { sip_secret?: string | null; sip_secret_unreadable?: boolean } | undefined;
    const secret = body?.sip_secret ?? null;
    setEditSipSecret(secret);
    setSipOriginal(secret);
    if (body?.sip_secret_unreadable) {
      toast.warning(t('error.sipUnreadable'));
    }
    return secret;
  }

  async function copyText(value: string, okKey: string): Promise<void> {
    if (value === '') {
      return;
    }
    try {
      await navigator.clipboard.writeText(value);
      toast.success(t(okKey));
    } catch {
      toast.error(t('toast.could_not_copy_to_clipboard'));
    }
  }

  async function copySipSecret(): Promise<void> {
    if (editing === null) {
      return;
    }
    let value = editSipSecret;
    if (!value) {
      value = await loadSipSecret(editing.id);
    }
    if (!value) {
      return;
    }
    await copyText(value, 'toast.sip_password_copied');
  }

  async function rotateUserPassword(): Promise<void> {
    if (editing === null || busy !== null) {
      return;
    }
    const next = generateSecret();
    setBusy('edit');
    setModalError(null);
    const res = await api('PATCH', '/api/v1/extensions/' + editing.id, { password: next });
    setBusy(null);
    if (!res.ok) {
      setModalError(apiMessage(res, t('error.userPasswordGenerate'), t));
      return;
    }
    setField('user_password', next);
    setUserPasswordOriginal(next);
    setUserPasswordVisible(true);
    toast.success(t('toast.new_user_password_generated_copy_it_now'));
  }

  async function saveSipSecret(): Promise<void> {
    if (editing === null || busy !== null) {
      return;
    }
    const value = (editSipSecret ?? '').trim();
    if (value === (sipOriginal ?? '').trim()) {
      return;
    }
    if (value.length < 8) {
      setModalError(t('error.sipPasswordShort'));
      return;
    }
    setBusy('edit');
    setModalError(null);
    const res = await api('PUT', '/api/v1/extensions/' + editing.id + '/sip-secret', { sip_secret: value });
    setBusy(null);
    if (!res.ok) {
      setModalError(apiMessage(res, t('error.sipUpdate'), t));
      return;
    }
    const next = (res.data as { sip_secret?: string }).sip_secret ?? value;
    setEditSipSecret(next);
    setSipOriginal(next);
    setSipVisible(true);
    notifyApplyStateChanged();
    toast.success(t('toast.sip_password_updated_apply_asterisk_config_when_'));
  }

  async function rotateSecret(id: string): Promise<void> {
    if (busy !== null) {
      return;
    }
    setBusy('edit');
    setModalError(null);
    const res = await api('POST', '/api/v1/extensions/' + id + '/sip-secret', {});
    setBusy(null);
    if (!res.ok) {
      setModalError(apiMessage(res, t('error.sipGenerate'), t));
      return;
    }
    const next = (res.data as { sip_secret?: string }).sip_secret ?? null;
    setEditSipSecret(next);
    setSipOriginal(next);
    setSipVisible(true);
    notifyApplyStateChanged();
    toast.success(t('toast.new_sip_password_generated_copy_it_now'));
  }

  async function onDelete(): Promise<void> {
    if (confirmId === null) {
      return;
    }
    const res = await api('DELETE', '/api/v1/extensions/' + confirmId);
    setConfirmId(null);
    if (!res.ok) {
      toast.error(apiMessage(res, t('error.delete'), t));
      return;
    }
    toast.success(t('toast.extension_deleted'));
    notifyApplyStateChanged();
    await reload();
  }

  const selectedIds = rows.filter((row) => selected[row.id]).map((row) => row.id);
  const allOnPageSelected = rows.length > 0 && selectedIds.length === rows.length;

  function toggleAll(on: boolean): void {
    if (!on) {
      setSelected({});
      return;
    }
    const next: Record<string, boolean> = {};
    for (const row of rows) {
      next[row.id] = true;
    }
    setSelected(next);
  }

  async function openWebPortal(row: Row): Promise<void> {
    if (!portalOpenAllowed || portalBusyId !== null) {
      return;
    }
    setPortalBusyId(row.id);
    try {
      const res = await api('POST', `/api/v1/extensions/${row.id}/portal-open`, {});
      if (!res.ok) {
        toast.error(apiMessage(res, t('toast.portal_open_failed'), t));
        return;
      }
      const path = typeof res.data.open_path === 'string' ? res.data.open_path : '';
      if (path === '') {
        toast.error(t('toast.portal_open_failed'));
        return;
      }
      const win = window.open(path, '_blank');
      if (!win) {
        toast.error(t('toast.portal_popup_blocked'));
        return;
      }
      try {
        win.opener = null;
      } catch {
        /* ignore */
      }
    } finally {
      setPortalBusyId(null);
    }
  }

  async function openEdit(row: Row): Promise<void> {
    const res = await api('GET', '/api/v1/extensions/' + row.id);
    if (!res.ok) {
      toast.error(apiMessage(res, t('error.loadOne'), t));
      return;
    }
    const full = res.data.extension as Row;
    setEditing(full);
    const next = fromRow(full);
    next.team_id = pickTeamId(teams, full.team_id, full.department);
    setForm(next);
    setTab('general');
    setModalError(null);
    setEditSipSecret(null);
    setSipOriginal(null);
    setSipVisible(false);
    setUserPasswordVisible(false);
    setUserPasswordOriginal('');
    setUserPasswordDirty(false);
    void loadWebPassword(full.id, false);
    if (!(full.virtual === true || full.device_count === 0)) {
      void loadSipSecret(full.id);
    }
  }

  async function onBulkDelete(): Promise<void> {
    if (selectedIds.length === 0) {
      return;
    }
    const res = await api('POST', '/api/v1/extensions/bulk-delete', { ids: selectedIds });
    setConfirmBulk(false);
    if (!res.ok) {
      toast.error(apiMessage(res, t('error.deleteMany'), t));
      return;
    }
    toast.success('Deleted ' + String(res.data.deleted ?? selectedIds.length) + ' extensions');
    setSelected({});
    notifyApplyStateChanged();
    await reload();
  }

  function formFields(includeLogin: boolean): ReactNode {
    const isVirtual = form.virtual || (!includeLogin && (editing?.virtual === true || editing?.device_count === 0));
    return (
      <>
        {tab === 'general' ? (
          <Fields compact>
            <Field name="number" label={t('label.number')} help={t('help.unique_inside_this_tenant_3_8_digits')}>
              <input
                value={form.number}
                onChange={(e) => setField('number', e.target.value)}
                required
                disabled={!includeLogin}
                inputMode="numeric"
              />
            </Field>
            <Field name="display_name" label={t('label.display_name')} help={t('help.shown_as_caller_id_changing_this_also_updates_th')}>
              <input value={form.display_name} onChange={(e) => setField('display_name', e.target.value)} required />
            </Field>
            {includeLogin ? (
              <Field
                name="virtual"
                label={t('label.virtual_extension')}
                help={t('help.no_sip_phone_calls_go_to_voicemail_if_enabled_ot')}
              >
                <label className="ax-check">
                  <input
                    type="checkbox"
                    checked={form.virtual}
                    onChange={(e) => {
                      const on = e.target.checked;
                      setField('virtual', on);
                      if (on && tab === 'sip') {
                        setTab('general');
                      }
                    }}
                  />
                  Virtual (no SIP phone)
                </label>
              </Field>
            ) : isVirtual ? (
              <p className="ax-help-text">
                <Badge tone="muted">Virtual</Badge> No SIP endpoint on this extension.
              </p>
            ) : null}
            <Field
              name="email"
              label={t('label.email')}
              help={t('help.user_address_for_this_extension_also_used_for_vo')}
            >
              <input type="email" value={form.email} onChange={(e) => setField('email', e.target.value)} />
            </Field>
            <Field
              name="user_password"
              label={t('label.user_password')}
              help={includeLogin ? t('help.user_password_create') : t('help.user_password_edit')}
            >
              <div className="ax-actions-inline">
                <input
                  type={userPasswordVisible ? 'text' : 'password'}
                  value={form.user_password}
                  onChange={(e) => {
                    setField('user_password', e.target.value);
                    if (!includeLogin) {
                      setUserPasswordDirty(true);
                    }
                  }}
                  autoComplete="new-password"
                  spellCheck={false}
                  minLength={includeLogin ? 10 : undefined}
                  placeholder={includeLogin ? t('placeholder.user_password') : t('placeholder.user_password_keep')}
                />
                <Button type="button" variant="secondary" onClick={() => {
                  if (!includeLogin && form.user_password === '' && editing !== null) {
                    void loadWebPassword(editing.id, true);
                  }
                  setUserPasswordVisible((v) => !v);
                }}>
                  {userPasswordVisible ? t('action.hide') : t('action.show')}
                </Button>
                <Button
                  type="button"
                  variant="secondary"
                  disabled={includeLogin ? form.user_password === '' : editing === null}
                  onClick={() => {
                    void (async () => {
                      let value = form.user_password;
                      if (value === '' && !includeLogin && editing !== null) {
                        value = userPasswordOriginal !== ''
                          ? userPasswordOriginal
                          : await loadWebPassword(editing.id, true);
                      }
                      await copyText(value, 'toast.user_password_copied');
                    })();
                  }}
                >
                  {t('action.copy')}
                </Button>
                <Button
                  type="button"
                  variant="secondary"
                  disabled={busy === 'edit'}
                  onClick={() => {
                    if (includeLogin) {
                      setField('user_password', generateSecret());
                      setUserPasswordVisible(true);
                      return;
                    }
                    void rotateUserPassword();
                  }}
                >
                  {t('action.generate')}
                </Button>
              </div>
            </Field>
            <Field name="mobile" label={t('label.mobile')} help={t('help.mobile')}>
              <input value={form.mobile} onChange={(e) => setField('mobile', e.target.value)} />
            </Field>
            <Field
              name="outbound_cid"
              label={t('label.outbound_cid')}
              help={t('help.caller_id_number_used_when_this_person_dials_out')}
            >
              <input value={form.outbound_cid} onChange={(e) => setField('outbound_cid', e.target.value)} placeholder={t('placeholder.leave_empty_if_not_required')} />
            </Field>
            <Field
              name="emergency_cid"
              label={t('label.emergency_cid')}
              help={t('help.caller_id_sent_on_emergency_calls_so_responders_')}
            >
              <input value={form.emergency_cid} onChange={(e) => setField('emergency_cid', e.target.value)} placeholder={t('placeholder.leave_empty_if_not_required')} />
            </Field>
            <Field name="department" label={t('label.department')} help={t('help.department')}>
              <select value={form.team_id} onChange={(e) => setField('team_id', e.target.value)}>
                {teams.map((row) => (
                  <option key={row.id} value={row.id}>
                    {row.name}
                  </option>
                ))}
              </select>
            </Field>
            <Field
              name="calling_internal_policy_id"
              label={t('label.calling_inside')}
              help={t('help.calling_inside')}
            >
              <select
                value={form.calling_internal_policy_id}
                onChange={(e) => setField('calling_internal_policy_id', e.target.value)}
              >
                <option value="">{t('option.calling_inside_anyone')}</option>
                {callingPolicies.filter((p) => p.kind === 'internal').map((p) => (
                  <option key={p.id} value={p.id}>
                    {p.name}{p.summary ? ` — ${p.summary}` : ''}
                  </option>
                ))}
              </select>
            </Field>
            <Field
              name="calling_outside_policy_id"
              label={t('label.calling_outside')}
              help={t('help.calling_outside')}
            >
              <select
                value={form.calling_outside_policy_id || form.calling_policy_id}
                onChange={(e) => {
                  setField('calling_outside_policy_id', e.target.value);
                  setField('calling_policy_id', e.target.value);
                }}
              >
                <option value="">{t('option.calling_outside_unrestricted')}</option>
                {callingPolicies.filter((p) => p.kind !== 'internal').map((p) => (
                  <option key={p.id} value={p.id}>
                    {p.name}{p.summary ? ` — ${p.summary}` : ''}
                  </option>
                ))}
              </select>
            </Field>
            {(form.calling_outside_policy_id || form.calling_internal_policy_id || form.calling_policy_id) ? (
              <p className="cp-hint" style={{ gridColumn: '1 / -1' }}>
                {t('help.calling_summary_hint')}
              </p>
            ) : null}
            <Field name="notes" label={t('label.notes')} help={t('help.notes')}>
              <input value={form.notes} onChange={(e) => setField('notes', e.target.value)} />
            </Field>
          </Fields>
        ) : null}
        {tab === 'sip' && !isVirtual ? (
          <Fields compact>
            <Field name="device_type" label={t('label.endpoint_type')} help={t('help.endpoint_type')}>
              <select
                value={form.device_type}
                onChange={(e) => setField('device_type', e.target.value)}
              >
                <option value="desk_phone">Desk phone</option>
                <option value="softphone">Softphone</option>
                <option value="webrtc">WebRTC</option>
                <option value="mobile">Mobile</option>
                <option value="ata">ATA</option>
              </select>
            </Field>
            <Field
              name="direct_media"
              label={t('label.direct_media')}
              help={form.device_type === 'webrtc' ? t('help.direct_media_webrtc') : t('help.direct_media')}
            >
              <Toggle
                checked={form.device_type === 'webrtc' ? false : form.direct_media}
                disabled={form.device_type === 'webrtc'}
                onChange={(v) => setField('direct_media', v)}
                onLabel={t('toggle.on')}
                offLabel={t('toggle.off')}
              />
            </Field>
            <Field name="transport" label={t('label.transport')} help={t('help.transport')}>
              <select value={form.transport} onChange={(e) => setField('transport', e.target.value)}>
                <option value="udp">UDP</option>
                <option value="tcp">TCP</option>
                <option value="tls">TLS</option>
                <option value="ws">WS</option>
                <option value="wss">WSS</option>
              </select>
            </Field>
            <Field name="codecs" label={t('label.codecs')} help={t('help.comma_separated_list_the_phone_is_allowed_to_use')}>
              <input value={form.codecs} onChange={(e) => setField('codecs', e.target.value)} />
            </Field>
            <Field name="dtmf_mode" label={t('label.dtmf_mode')} help={t('help.dtmf_mode')}>
              <select value={form.dtmf_mode} onChange={(e) => setField('dtmf_mode', e.target.value)}>
                <option value="rfc4733">RFC 4733</option>
                <option value="inband">Inband</option>
                <option value="info">SIP INFO</option>
                <option value="auto">Auto</option>
              </select>
            </Field>
            <Field name="max_contacts" label={t('label.max_contacts')} help={t('help.max_contacts')}>
              <input type="number" min={1} max={8} value={form.max_contacts} onChange={(e) => setField('max_contacts', e.target.value)} />
            </Field>
            <Field name="qualify_frequency" label={t('label.qualify_frequency')} help={t('help.qualify_frequency')}>
              <input
                type="number"
                min={0}
                max={3600}
                value={form.qualify_frequency}
                onChange={(e) => setField('qualify_frequency', e.target.value)}
              />
            </Field>
            <Field name="force_rport" label={t('label.force_rport')} help={t('help.nat_flags')}>
              <Toggle
                checked={form.force_rport}
                onChange={(v) => setField('force_rport', v)}
                onLabel={t('toggle.on')}
                offLabel={t('toggle.off')}
              />
            </Field>
            <Field
              name="rewrite_contact"
              label={t('label.rewrite_contact')}
              help={form.device_type === 'webrtc' ? t('help.rewrite_contact_webrtc') : t('help.rewrite_contact')}
            >
              <Toggle
                checked={form.device_type === 'webrtc' ? true : form.rewrite_contact}
                disabled={form.device_type === 'webrtc'}
                onChange={(v) => setField('rewrite_contact', v)}
                onLabel={t('toggle.on')}
                offLabel={t('toggle.off')}
              />
            </Field>
            <Field name="rtp_symmetric" label={t('label.rtp_symmetric')} help={t('help.rtp_symmetric')}>
              <Toggle
                checked={form.rtp_symmetric}
                onChange={(v) => setField('rtp_symmetric', v)}
                onLabel={t('toggle.on')}
                offLabel={t('toggle.off')}
              />
            </Field>
            {!editing ? (
              <Field
                name="sip_password"
                label={t('label.sip_password')}
                help={t('help.sip_password_create')}
              >
                <div className="ax-actions-inline">
                  <input
                    type={createSipVisible ? 'text' : 'password'}
                    value={form.sip_password}
                    onChange={(e) => setField('sip_password', e.target.value)}
                    autoComplete="new-password"
                    spellCheck={false}
                    minLength={8}
                    placeholder={t('placeholder.sip_password_create')}
                  />
                  <Button type="button" variant="secondary" onClick={() => setCreateSipVisible((v) => !v)}>
                    {createSipVisible ? t('action.hide') : t('action.show')}
                  </Button>
                  <Button
                    type="button"
                    variant="secondary"
                    disabled={form.sip_password === ''}
                    onClick={() => void copyText(form.sip_password, 'toast.sip_password_copied')}
                  >
                    {t('action.copy')}
                  </Button>
                  <Button
                    type="button"
                    variant="secondary"
                    onClick={() => {
                      setField('sip_password', generateSecret());
                      setCreateSipVisible(true);
                    }}
                  >
                    {t('action.generate')}
                  </Button>
                </div>
              </Field>
            ) : (
              <>
                <Field name="sip_username" label="SIP username" help={t('help.sip_username')}>
                  <input value={editing.sip_username ?? editing.number ?? ''} disabled />
                </Field>
                <Field name="sip_domain" label="SIP domain" help={t('help.sip_domain')}>
                  <input value={editing.sip_domain ?? ''} disabled />
                </Field>
                <Field name="endpoint" label={t('label.sip_endpoint')} help={t('help.sip_endpoint')}>
                  <input value={editing.endpoint ?? ''} disabled />
                </Field>
                <Field
                  name="sip_password"
                  label={t('label.sip_password')}
                  help={t('help.edit_and_click_update_password_to_set_a_custom_s')}
                >
                  <div className="ax-actions-inline">
                    <input
                      type={sipVisible ? 'text' : 'password'}
                      value={editSipSecret ?? (sipLoading ? 'Loading…' : '')}
                      onChange={(e) => setEditSipSecret(e.target.value)}
                      disabled={sipLoading}
                      autoComplete="new-password"
                      spellCheck={false}
                      placeholder={sipLoading ? 'Loading…' : 'SIP password'}
                    />
                    <Button
                      type="button"
                      variant="secondary"
                      disabled={sipLoading || !(editSipSecret ?? '')}
                      onClick={() => setSipVisible((v) => !v)}
                    >
                      {sipVisible ? t('action.hide') : t('action.show')}
                    </Button>
                    <Button type="button" variant="secondary" disabled={sipLoading || !(editSipSecret ?? '')} onClick={() => void copySipSecret()}>
                      {t('action.copy')}
                    </Button>
                    <Button
                      type="button"
                      variant="secondary"
                      disabled={sipLoading || busy === 'edit'}
                      onClick={() => void rotateSecret(editing.id)}
                    >
                      {t('action.generate')}
                    </Button>
                    <Button
                      type="button"
                      variant="primary"
                      disabled={
                        sipLoading ||
                        busy === 'edit' ||
                        !(editSipSecret ?? '').trim() ||
                        (editSipSecret ?? '') === (sipOriginal ?? '')
                      }
                      onClick={() => void saveSipSecret()}
                    >
                      {t('action.update_password')}
                    </Button>
                  </div>
                </Field>
              </>
            )}
          </Fields>
        ) : null}
        {tab === 'voicemail' ? (
          <Fields compact>
            <p className="ax-help-text">{t('help.vm_tab')}</p>
            <Field name="vm_enabled" label={t('label.voicemail')} help={t('help.turn_voicemail_on_for_this_extension')}>
              <Toggle checked={form.vm_enabled} onChange={(next) => setField('vm_enabled', next)} />
            </Field>
            {form.vm_enabled ? (
              <>
                <Field
                  name="vm_pin"
                  label={t('label.voicemail_pin')}
                  help={t('help.leave_empty_if_not_required_use_number_for_the_e')}
                >
                  <input
                    value={form.vm_pin}
                    onChange={(e) => setField('vm_pin', e.target.value)}
                    placeholder={t('placeholder.leave_empty_if_not_required')}
                  />
                </Field>
                <Field
                  name="vm_email_mode"
                  label={t('label.email_mode')}
                  help={t('help.sent_to_this_extension_s_email_on_the_details_ta')}
                >
                  <select value={form.vm_email_mode} onChange={(e) => setField('vm_email_mode', e.target.value)}>
                    <option value="off">Off</option>
                    <option value="notify">Notify only</option>
                    <option value="attach">Notify + attach audio</option>
                  </select>
                </Field>
                {form.vm_email_mode !== 'off' ? (
                  <Field name="email" label={t('label.email')} help={t('help.vm_email_address')}>
                    <input
                      type="email"
                      value={form.email}
                      onChange={(e) => setField('email', e.target.value)}
                      autoComplete="off"
                    />
                  </Field>
                ) : null}
                {form.vm_email_mode === 'attach' ? (
                  <Field name="vm_attach_format" label={t('label.attach_format')} help={t('help.audio_format_for_the_email_attachment')}>
                    <select
                      value={form.vm_attach_format}
                      onChange={(e) => setField('vm_attach_format', e.target.value)}
                    >
                      <option value="wav">WAV</option>
                      <option value="mp3">MP3</option>
                    </select>
                  </Field>
                ) : null}
              </>
            ) : null}
          </Fields>
        ) : null}
        {tab === 'forwarding' ? (
          <Fields compact>
            <Field name="ring_timeout" label={t('label.ring_timeout_seconds')} help={t('help.how_long_this_phone_rings_before_the_call_follow')}>
              <input type="number" min={5} max={120} value={form.ring_timeout} onChange={(e) => setField('ring_timeout', e.target.value)} />
            </Field>
            <Field name="fwd_always" label={t('label.forward_always')} help={t('help.send_every_incoming_call_to_this_number_leave_em')}>
              <input value={form.fwd_always} onChange={(e) => setField('fwd_always', e.target.value)} placeholder={t('placeholder.leave_empty_if_not_required')} />
            </Field>
            <Field name="fwd_busy" label={t('label.forward_on_busy')} help={t('help.where_to_send_the_call_if_this_person_is_already')}>
              <input value={form.fwd_busy} onChange={(e) => setField('fwd_busy', e.target.value)} placeholder={t('placeholder.leave_empty_if_not_required')} />
            </Field>
            <Field name="fwd_noanswer" label={t('label.forward_on_no_answer')} help={t('help.where_to_send_the_call_if_nobody_answers_before_')}>
              <input value={form.fwd_noanswer} onChange={(e) => setField('fwd_noanswer', e.target.value)} placeholder={t('placeholder.leave_empty_if_not_required')} />
            </Field>
            <Field name="fwd_unavailable" label={t('label.forward_when_unavailable')} help={t('help.where_to_send_the_call_if_the_phone_is_offline_o')}>
              <input value={form.fwd_unavailable} onChange={(e) => setField('fwd_unavailable', e.target.value)} placeholder={t('placeholder.leave_empty_if_not_required')} />
            </Field>
            <Field name="fmfm_enabled" label={t('label.fmfm')} help={t('help.fmfm')}>
              <Toggle checked={form.fmfm_enabled} onChange={(next) => setField('fmfm_enabled', next)} />
            </Field>
            {form.fmfm_enabled ? (
              <>
                <Field name="fmfm_strategy" label={t('label.fmfm_strategy')} help={t('help.fmfm_strategy')}>
                  <select value={form.fmfm_strategy} onChange={(e) => setField('fmfm_strategy', e.target.value)}>
                    <option value="hunt">{t('option.fmfm_hunt')}</option>
                    <option value="ringall">{t('option.fmfm_ringall')}</option>
                  </select>
                </Field>
                <Field name="fmfm_list" label={t('label.fmfm_list')} help={t('help.fmfm_list')}>
                  <input
                    value={form.fmfm_list}
                    onChange={(e) => setField('fmfm_list', e.target.value)}
                    placeholder={t('placeholder.fmfm_list')}
                  />
                </Field>
              </>
            ) : null}
          </Fields>
        ) : null}
        {tab === 'features' ? (
          <Fields compact>
            <Field name="call_waiting" label={t('label.call_waiting')} help={t('help.allow_a_second_call_to_wait_while_this_person_is')}>
              <Toggle checked={form.call_waiting} onChange={(next) => setField('call_waiting', next)} />
            </Field>
            <Field name="dnd" label={t('label.do_not_disturb')} help={t('help.incoming_calls_do_not_ring_this_phone_until_dnd_')}>
              <Toggle checked={form.dnd} onChange={(next) => setField('dnd', next)} />
            </Field>
            <Field name="record_inbound" label={t('label.record_inbound')} help={t('help.record_calls_that_arrive_at_this_extension_on_de')}>
              <select value={form.record_inbound} onChange={(e) => setField('record_inbound', e.target.value)}>
                <option value="no">No</option>
                <option value="yes">Yes</option>
                <option value="ondemand">On demand</option>
              </select>
            </Field>
            <Field name="record_outbound" label={t('label.record_outbound')} help={t('help.record_calls_this_person_places_on_demand_lets_t')}>
              <select value={form.record_outbound} onChange={(e) => setField('record_outbound', e.target.value)}>
                <option value="no">No</option>
                <option value="yes">Yes</option>
                <option value="ondemand">On demand</option>
              </select>
            </Field>
            <Field
              name="call_group"
              label={t('label.call_group')}
              help={t('help.the_group_this_phone_belongs_to_other_phones_who')}
            >
              <input value={form.call_group} onChange={(e) => setField('call_group', e.target.value)} placeholder={t('placeholder.leave_empty_if_not_required')} />
            </Field>
            <Field
              name="pickup_group"
              label={t('label.pickup_group')}
              help={t('help.which_ringing_phones_this_person_can_answer_with')}
            >
              <input value={form.pickup_group} onChange={(e) => setField('pickup_group', e.target.value)} placeholder={t('placeholder.leave_empty_if_not_required')} />
            </Field>
            <Field
              name="account_code"
              label={t('label.account_code')}
              help={t('help.optional_code_written_on_call_records_for_billin')}
            >
              <input value={form.account_code} onChange={(e) => setField('account_code', e.target.value)} placeholder={t('placeholder.leave_empty_if_not_required')} />
            </Field>
          </Fields>
        ) : null}
      </>
    );
  }

  const remaining = seats?.remaining ?? Math.max(0, (tenant?.max_extensions ?? 20) - total);
  const seatMax = seats?.max ?? tenant?.max_extensions ?? 20;
  const rangeSize = Math.max(0, Number(expressEnd) - Number(expressStart) + 1);
  const rangeOk = Number.isFinite(rangeSize) && rangeSize >= 1;
  const addTabs = form.virtual ? TABS.filter((t) => t.id !== 'sip') : [...TABS];
  const editTabs =
    editing && (editing.virtual === true || editing.device_count === 0)
      ? TABS.filter((t) => t.id !== 'sip')
      : [...TABS];

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={loading && rows.length === 0}
      actions={
        <>
          <Button
            variant="primary"
            onClick={() => {
              const next = nextFreeRange(nextNumber, remaining);
              setExpressStart(next.start);
              setExpressEnd(next.end);
              setExpressVm(true);
              setExpressPin('{number}');
              setExpressSip('{number}');
              setExpressSipSameUser(false);
              setExpressVmEmail('off');
              setExpressAttachFormat('wav');
              setModalError(
                remaining === 0
                  ? 'No extension seats left. Raise the limit under Tenants.'
                  : null,
              );
              setShowExpress(true);
            }}
          >
            Express create
          </Button>
          <Button
            variant="primary"
            onClick={() => {
              setForm({ ...formWithSecrets(), team_id: pickTeamId(teams) });
              setTab('general');
              setModalError(null);
              setUserPasswordVisible(true);
              setUserPasswordOriginal('');
              setCreateSipVisible(true);
              setShowAdd(true);
            }}
          >
            Add extension
          </Button>
        </>
      }
    >
      {pageError ? <Alert tone="danger">{pageError}</Alert> : null}
      <Toolbar
        value={filter}
        onChange={setFilter}
        placeholder={t('placeholder.number_name_or_email')}
        count={total + ' total'}
      />
      <div className="ax-toolbar">
        <label className="ax-search" style={{ minWidth: 'auto', flex: '0 0 auto' }}>
          <span>Per page</span>
          <select
            value={perPage}
            onChange={(e) => {
              setPerPage(Number(e.target.value));
              setPage(1);
            }}
          >
            <option value={25}>25</option>
            <option value={50}>50</option>
            <option value={100}>100</option>
          </select>
        </label>
        {loading ? (
          <p className="ax-toolbar-count">
            <Spinner /> Loading…
          </p>
        ) : null}
      </div>
      {selectedIds.length > 0 ? (
        <div className="ax-toolbar">
          <p className="ax-toolbar-count">{selectedIds.length} selected on this page</p>
          <Button variant="danger" onClick={() => setConfirmBulk(true)}>
            Delete selected
          </Button>
        </div>
      ) : null}
      <Table
        className="ax-table-compact"
        empty={!loading && rows.length === 0 ? 'No extensions match this filter.' : undefined}
      >
        <thead>
          <tr>
            <th className="ax-col-check">
              <input
                type="checkbox"
                checked={allOnPageSelected}
                onChange={(e) => toggleAll(e.target.checked)}
                aria-label={t('aria-label.select_all_on_this_page')}
              />
            </th>
            <th>Ext</th>
            <th>Name</th>
            <th>Email</th>
            <th title={t('page.title_2')}>Phone</th>
            <th>VM</th>
            <th title={t('label.voicemail_to_email')}>VM email</th>
            <th>DND</th>
            <th>CW</th>
            <th title={t('page.title_4')}>CF</th>
            <th title={t('page.title_5')}>CFB</th>
            <th title={t('page.title_6')}>CFNA</th>
            <th title={t('page.title_7')}>CFU</th>
            <th title={t('label.fmfm')}>FMFM</th>
            <th className="is-end"></th>
          </tr>
        </thead>
        <tbody>
          {rows.map((row) => {
            const vm = flag(row.vm_enabled !== false);
            const vmEmail = vmEmailFlag(row);
            const isVirtual = row.virtual === true || row.device_count === 0;
            const dnd = flag(row.dnd === true);
            const cw = flag(row.call_waiting !== false);
            const cf = cfFlag(row.fwd_always);
            const cfb = cfFlag(row.fwd_busy);
            const cfna = cfFlag(row.fwd_noanswer);
            const cfu = cfFlag(row.fwd_unavailable);
            const fmfm = flag(row.fmfm_enabled === true && Boolean(row.fmfm_list));
            return (
              <tr key={row.id}>
                <td className="ax-col-check">
                  <input
                    type="checkbox"
                    checked={selected[row.id] === true}
                    onChange={(e) =>
                      setSelected((prev) => {
                        const next = { ...prev };
                        if (e.target.checked) {
                          next[row.id] = true;
                        } else {
                          delete next[row.id];
                        }
                        return next;
                      })
                    }
                    aria-label={'Select extension ' + row.number}
                  />
                </td>
                <td>
                  <code>{row.number}</code>
                </td>
                <td>{row.display_name}</td>
                <td>{row.email && row.email !== '' ? row.email : '—'}</td>
                <td title={isVirtual ? 'Virtual — no SIP phone' : 'SIP phone provisioned'}>
                  <Badge tone={isVirtual ? 'muted' : 'ok'}>{isVirtual ? 'Virtual' : 'SIP'}</Badge>
                </td>
                <td>
                  <Badge tone={vm.tone}>{vm.label}</Badge>
                </td>
                <td title={vmEmail.title}>
                  <Badge tone={vmEmail.tone}>{vmEmail.label}</Badge>
                </td>
                <td>
                  <Badge tone={dnd.tone}>{dnd.label}</Badge>
                </td>
                <td>
                  <Badge tone={cw.tone}>{cw.label}</Badge>
                </td>
                <td title={cf.title}>
                  <Badge tone={cf.tone}>{cf.label}</Badge>
                </td>
                <td title={cfb.title}>
                  <Badge tone={cfb.tone}>{cfb.label}</Badge>
                </td>
                <td title={cfna.title}>
                  <Badge tone={cfna.tone}>{cfna.label}</Badge>
                </td>
                <td title={cfu.title}>
                  <Badge tone={cfu.tone}>{cfu.label}</Badge>
                </td>
                <td title={row.fmfm_list || undefined}>
                  <Badge tone={fmfm.tone}>{fmfm.label}</Badge>
                </td>
                <td className="is-end">
                  {portalOpenAllowed && row.has_portal_user ? (
                    <Button
                      variant="ghost"
                      disabled={portalBusyId !== null}
                      busy={portalBusyId === row.id}
                      onClick={() => void openWebPortal(row)}
                      title={t('action.web_portal_help')}
                    >
                      {t('action.web_portal')}
                    </Button>
                  ) : null}
                  <Button variant="ghost" onClick={() => void openEdit(row)}>
                    Edit
                  </Button>
                  <Button variant="ghost" onClick={() => setConfirmId(row.id)}>
                    Delete
                  </Button>
                </td>
              </tr>
            );
          })}
        </tbody>
      </Table>
      <Pagination page={page} pageCount={pageCount} onPage={setPage} total={total} perPage={perPage} />

      {showAdd ? (
        <Modal
          title={t('page.title_8')}
          hint="Creates a linked user and a phone. Set the user password on Details and the SIP password on SIP."
          size="lg"
          onClose={() => {
            if (busy === null) {
              setShowAdd(false);
            }
          }}
          footer={
            <>
              <Button variant="secondary" disabled={busy === 'add'} onClick={() => setShowAdd(false)}>
                Cancel
              </Button>
              <Button type="submit" form="ax-ext-add" variant="primary" disabled={busy === 'add'}>
                {busy === 'add' ? (
                  <>
                    <Spinner /> Creating…
                  </>
                ) : (
                  'Create'
                )}
              </Button>
            </>
          }
        >
          <form id="ax-ext-add" onSubmit={(e) => void onCreate(e)}>
            {modalError ? <Alert tone="danger">{modalError}</Alert> : null}
            <Tabs tabs={addTabs} current={tab} onChange={setTab} />
            {formFields(true)}
          </form>
        </Modal>
      ) : null}

      {editing ? (
        <Modal
          title={'Extension ' + editing.number}
          eyebrow={editing.user?.username}
          hint="Display name is shared with the linked user."
          size="lg"
          onClose={() => {
            if (busy === null) {
              setEditing(null);
              setEditSipSecret(null);
              setSipOriginal(null);
              setSipVisible(false);
            }
          }}
          footer={
            <>
              <Button variant="secondary" viewOk disabled={busy === 'edit'} onClick={() => setEditing(null)}>
                Cancel
              </Button>
              <Button type="submit" form="ax-ext-edit" variant="primary" disabled={busy === 'edit'}>
                {busy === 'edit' ? (
                  <>
                    <Spinner /> Saving…
                  </>
                ) : (
                  'Save'
                )}
              </Button>
            </>
          }
        >
          <form id="ax-ext-edit" noValidate onSubmit={(e) => void onSave(e)}>
            {modalError ? <Alert tone="danger">{modalError}</Alert> : null}
            <Tabs tabs={editTabs} current={tab} onChange={setTab} />
            {formFields(false)}
          </form>
        </Modal>
      ) : null}

      {showExpress ? (
        <Modal
          title={t('page.title_9')}
          hint="Creates a consecutive range. Each number gets a linked user and a phone. Assign roles later under Roles & Permissions. Maximum 50."
          onClose={() => {
            if (busy === null) {
              setShowExpress(false);
            }
          }}
          footer={
            <>
              <Button variant="secondary" disabled={busy === 'express'} onClick={() => setShowExpress(false)}>
                Cancel
              </Button>
              <Button type="submit" form="ax-ext-express" variant="primary" disabled={busy === 'express' || remaining === 0}>
                {busy === 'express' ? (
                  <>
                    <Spinner /> Creating {rangeOk ? rangeSize : ''}…
                  </>
                ) : (
                  'Create range'
                )}
              </Button>
            </>
          }
        >
          <form id="ax-ext-express" onSubmit={(e) => void onExpress(e)}>
            {modalError ? <Alert tone="danger">{modalError}</Alert> : null}
            <Fields compact>
              <Field name="start" label={t('label.start')} help={t('help.express_start')}>
                <input
                  value={expressStart}
                  onChange={(e) => setExpressStart(e.target.value)}
                  required
                  inputMode="numeric"
                  disabled={busy === 'express'}
                />
              </Field>
              <Field name="end" label={t('label.end')} help={t('help.express_end')}>
                <input
                  value={expressEnd}
                  onChange={(e) => setExpressEnd(e.target.value)}
                  required
                  inputMode="numeric"
                  disabled={busy === 'express'}
                />
              </Field>
              <Field name="name_prefix" label={t('label.name_prefix')} help={t('help.display_name_becomes_prefix_1001')}>
                <input value={expressPrefix} onChange={(e) => setExpressPrefix(e.target.value)} disabled={busy === 'express'} />
              </Field>
              <Field name="express_sip" label={t('label.sip_password')} help={t('help.express_sip')}>
                <input
                  value={expressSip}
                  onChange={(e) => setExpressSip(e.target.value)}
                  placeholder="{number}"
                  disabled={busy === 'express'}
                  autoComplete="off"
                />
              </Field>
              <Field name="express_sip_same_user" label={t('label.sip_same_as_user')} help={t('help.express_sip_same_user')}>
                <Toggle
                  checked={expressSipSameUser}
                  onChange={setExpressSipSameUser}
                  disabled={busy === 'express'}
                />
              </Field>
              <Field name="express_vm" label={t('label.voicemail')} help={t('help.enable_voicemail_for_every_extension_in_this_ran')}>
                <Toggle
                  checked={expressVm}
                  onChange={setExpressVm}
                  disabled={busy === 'express'}
                />
              </Field>
              {expressVm ? (
                <>
                  <Field name="express_pin" label={t('label.voicemail_pin')} help={PIN_HELP}>
                    <input
                      value={expressPin}
                      onChange={(e) => setExpressPin(e.target.value)}
                      placeholder="{number}"
                      disabled={busy === 'express'}
                    />
                  </Field>
                  <Field
                    name="express_vm_email"
                    label={t('label.voicemail_to_email')}
                    help={t('help.applied_to_every_extension_in_the_range_notifica')}
                  >
                    <select
                      value={expressVmEmail}
                      onChange={(e) => setExpressVmEmail(e.target.value)}
                      disabled={busy === 'express'}
                    >
                      <option value="off">Off</option>
                      <option value="notify">Notify only</option>
                      <option value="attach">Notify + attach audio</option>
                    </select>
                  </Field>
                  {expressVmEmail === 'attach' ? (
                    <Field
                      name="express_attach_format"
                      label={t('label.attach_format')}
                      help={t('help.audio_format_for_the_email_attachment')}
                    >
                      <select
                        value={expressAttachFormat}
                        onChange={(e) => setExpressAttachFormat(e.target.value)}
                        disabled={busy === 'express'}
                      >
                        <option value="wav">WAV</option>
                        <option value="mp3">MP3</option>
                      </select>
                    </Field>
                  ) : null}
                </>
              ) : null}
            </Fields>
            <p className="lede">
              Will create {rangeOk ? rangeSize : 0} extension{rangeOk && rangeSize === 1 ? '' : 's'}. This tenant has{' '}
              {remaining} of {seatMax} seats left.
            </p>
            <p className="lede">
              <>
                {t('help.express_sip_preview')}: {expressStart} → <code>{expandPinTemplate(expressSip || '{number}', expressStart)}</code>
                {expressEnd !== expressStart ? (
                  <>
                    {' '}
                    · {expressEnd} → <code>{expandPinTemplate(expressSip || '{number}', expressEnd)}</code>
                  </>
                ) : null}
                {expressSipSameUser ? ` · ${t('help.express_sip_preview_same_user')}` : null}
              </>
            </p>
            {expressVm ? (
              <p className="lede">
                PIN preview: {expressStart} → <code>{expandPinTemplate(expressPin, expressStart)}</code>
                {expressEnd !== expressStart ? (
                  <>
                    {' '}
                    · {expressEnd} → <code>{expandPinTemplate(expressPin, expressEnd)}</code>
                  </>
                ) : null}
                {expressVmEmail !== 'off' ? (
                  <>
                    {' '}
                    · Email: {expressVmEmail === 'attach' ? `attach (${expressAttachFormat})` : 'notify'}
                  </>
                ) : null}
              </p>
            ) : null}
          </form>
        </Modal>
      ) : null}

      {confirmId ? (
        <Confirm
          title={t('page.title_10')}
          body="The SIP endpoint and linked user are removed together. This cannot be undone."
          confirmLabel="Delete"
          danger
          onCancel={() => setConfirmId(null)}
          onConfirm={() => void onDelete()}
        />
      ) : null}
      {confirmBulk ? (
        <Confirm
          title={'Delete ' + selectedIds.length + ' extensions?'}
          body="Each selected number, its SIP endpoint, and linked user are removed together."
          confirmLabel="Delete selected"
          danger
          onCancel={() => setConfirmBulk(false)}
          onConfirm={() => void onBulkDelete()}
        />
      ) : null}
    </Page>
  );
}
