import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { api } from '@captaincore/api';
import { notifyApplyStateChanged } from '@captaincore/HeaderSyncApply';
import { useT } from '@captaincore/i18n';
import { openPath } from '@captaincore/nav';
import { Alert, Button, Confirm, Field, FormSection, Page, RecordForm, SaveBar, SecretInput, Tabs, Toggle, useToast } from '@captaincore/ui';
import {
  apiMessage,
  formWithSecrets,
  fromRow,
  generateSecret,
  isVirtual,
  payloadFromForm,
  pickTeamId,
  readPolicies,
  type FormState,
  type Policy,
  type Row,
  type TeamOpt,
} from './extensionForm';

const LIST = '/extensions';
const TABS = ['general', 'sip', 'voicemail', 'forwarding', 'features'] as const;
type Tab = (typeof TABS)[number];

type Props = {
  /** Empty for a new extension. */
  id: string;
  portalButton?: (row: Row) => ReactNode;
};

/** One extension on its own page. Nothing is sent until Save. */
export function ExtensionRecord({ id, portalButton }: Props) {
  const t = useT('extensions');
  const toast = useToast();
  const creating = id === '';
  const [row, setRow] = useState<Row | null>(null);
  const [form, setForm] = useState<FormState>(formWithSecrets);
  const [tab, setTab] = useState<Tab>('general');
  const [teams, setTeams] = useState<TeamOpt[]>([]);
  const [policies, setPolicies] = useState<Policy[]>([]);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [deleting, setDeleting] = useState(false);
  /** The form as it was loaded. Anything different from it is not saved yet. */
  const saved = useRef('');
  const savedSip = useRef('');
  const savedWeb = useRef('');
  const dirty = !loading && JSON.stringify(form) !== saved.current;
  const virtual = creating ? form.virtual : row !== null && isVirtual(row);

  const start = useCallback((next: FormState) => {
    saved.current = JSON.stringify(next);
    setForm(next);
  }, []);

  const load = useCallback(async () => {
    setLoadError(null);
    const [list, rules, one] = await Promise.all([
      api('GET', '/api/v1/extensions?page=1&per_page=25'),
      api('GET', '/api/v1/calling-policy'),
      creating ? null : api('GET', `/api/v1/extensions/${encodeURIComponent(id)}`),
    ]);
    const nextTeams = list.ok && Array.isArray(list.data.teams) ? (list.data.teams as TeamOpt[]) : [];
    setTeams(nextTeams);
    setPolicies(rules.ok ? readPolicies(rules.data.policies) : []);
    if (one === null) {
      const number = list.ok && typeof list.data.next_number === 'string' ? list.data.next_number : '';
      start({ ...formWithSecrets(), number, team_id: pickTeamId(nextTeams) });
      setLoading(false);
      return;
    }
    if (!one.ok || !one.data.extension) {
      setLoadError(apiMessage(one, t('error.loadOne'), t));
      setLoading(false);
      return;
    }
    const full = one.data.extension as Row;
    const next = { ...fromRow(full), team_id: pickTeamId(nextTeams, full.team_id, full.department) };
    savedWeb.current = '';
    savedSip.current = '';
    if (!isVirtual(full)) {
      const res = await api('GET', `/api/v1/extensions/${full.id}/sip-secret`);
      const body = res.data.extension as { sip_secret?: string | null; sip_secret_unreadable?: boolean } | undefined;
      if (!res.ok) {
        toast.error(apiMessage(res, t('error.sipLoad'), t));
      } else if (body?.sip_secret_unreadable) {
        toast.warning(t('error.sipUnreadable'));
      }
      savedSip.current = body?.sip_secret ?? '';
      next.sip_password = savedSip.current;
    }
    setRow(full);
    start(next);
    setLoading(false);
  }, [creating, id, start, t, toast]);

  // One load per record. The texts and the toast helper may change identity while it is open.
  // eslint-disable-next-line react-hooks/exhaustive-deps
  useEffect(() => void load(), [id]);

  function set<K extends keyof FormState>(key: K, value: FormState[K]): void {
    setError(null);
    setForm((current) => {
      const next = { ...current, [key]: value };
      if (key === 'device_type' && value === 'webrtc') {
        next.direct_media = false;
        next.rewrite_contact = true;
      }
      return next;
    });
  }

  async function loadWebPassword(): Promise<string> {
    const res = await api('GET', `/api/v1/extensions/${id}/web-password`);
    if (!res.ok) {
      toast.error(apiMessage(res, t('error.userPasswordLoad'), t));
      return '';
    }
    const value = (res.data.extension as { web_password?: string | null } | undefined)?.web_password ?? '';
    savedWeb.current = value;
    const before = JSON.parse(saved.current) as FormState;
    saved.current = JSON.stringify({ ...before, user_password: value });
    setForm((current) => ({ ...current, user_password: value }));
    return value;
  }

  function fail(message: string, where?: Tab): void {
    setError(message);
    if (where) {
      setTab(where);
    }
  }

  async function save(): Promise<void> {
    if (busy) {
      return;
    }
    const password = form.user_password.trim();
    const newPassword = creating || (password !== '' && password !== savedWeb.current.trim());
    const sip = form.sip_password.trim();
    const newSip = !virtual && sip !== savedSip.current.trim();
    if (form.number.trim() === '') {
      return fail(t('error.number_missing'), 'general');
    }
    if (newPassword && password.length < 10) {
      return fail(t('error.userPasswordShort'), 'general');
    }
    if (newSip && sip.length < 8 && !(creating && sip === '')) {
      return fail(t('error.sipPasswordShort'), 'sip');
    }
    setBusy(true);
    setError(null);
    const body = payloadFromForm(form);
    if (creating) {
      const res = await api('POST', '/api/v1/extensions', { ...body, virtual: form.virtual });
      setBusy(false);
      if (!res.ok) {
        return fail(apiMessage(res, t('error.create'), t));
      }
      toast.success(t('toast.extension_created'));
      notifyApplyStateChanged();
      openPath(LIST);
      return;
    }
    delete body.password;
    delete body.sip_secret;
    if (newPassword) {
      body.password = password;
    }
    const res = await api('PATCH', `/api/v1/extensions/${id}`, body);
    if (!res.ok) {
      setBusy(false);
      return fail(apiMessage(res, t('error.save'), t));
    }
    if (newSip) {
      const secret = await api('PUT', `/api/v1/extensions/${id}/sip-secret`, { sip_secret: sip });
      if (!secret.ok) {
        setBusy(false);
        return fail(apiMessage(secret, t('error.sipUpdate'), t), 'sip');
      }
      savedSip.current = (secret.data as { sip_secret?: string }).sip_secret ?? sip;
    }
    toast.success(t('toast.extension_saved'));
    notifyApplyStateChanged();
    await load();
    setBusy(false);
  }

  async function remove(): Promise<void> {
    const res = await api('DELETE', `/api/v1/extensions/${id}`);
    setDeleting(false);
    if (!res.ok) {
      toast.error(apiMessage(res, t('error.delete'), t));
      return;
    }
    toast.success(t('toast.extension_deleted'));
    notifyApplyStateChanged();
    openPath(LIST);
  }

  const none = t('placeholder.leave_empty_if_not_required');
  const text = (key: keyof FormState & string, label: string, help: string, placeholder?: string): ReactNode => (
    <Field name={key} label={t(label)} help={t(help)}>
      <input value={String(form[key])} placeholder={placeholder} onChange={(event) => set(key, event.target.value)} />
    </Field>
  );
  const number = (key: keyof FormState & string, label: string, help: string, min: number, max: number): ReactNode => (
    <Field name={key} label={t(label)} help={t(help)}>
      <input type="number" min={min} max={max} value={String(form[key])} onChange={(event) => set(key, event.target.value)} />
    </Field>
  );
  const choice = (key: keyof FormState & string, label: string, help: string, options: string[]): ReactNode => (
    <Field name={key} label={t(label)} help={t(help)}>
      <select value={String(form[key])} onChange={(event) => set(key, event.target.value)}>
        {options.map((value) => (
          <option key={value} value={value}>
            {t(`option.${value}`)}
          </option>
        ))}
      </select>
    </Field>
  );
  const toggle = (key: keyof FormState & string, label: string, help: string): ReactNode => (
    <Field name={key} label={t(label)} help={t(help)}>
      <Toggle checked={form[key] === true} onChange={(next) => set(key, next)} />
    </Field>
  );
  const fixed = (name: string, label: string, help: string, value?: string | null): ReactNode => (
    <Field name={name} label={t(label)} help={t(help)}>
      <input value={value ?? ''} readOnly />
    </Field>
  );
  const policy = (kind: 'internal' | 'outside', value: string, label: string, help: string, empty: string, onPick: (next: string) => void): ReactNode => (
    <Field name={`calling_${kind}`} label={t(label)} help={t(help)}>
      <select value={value} onChange={(event) => onPick(event.target.value)}>
        <option value="">{t(empty)}</option>
        {policies
          .filter((p) => (p.kind === 'internal') === (kind === 'internal'))
          .map((p) => (
            <option key={p.id} value={p.id}>
              {p.summary ? `${p.name} (${p.summary})` : p.name}
            </option>
          ))}
      </select>
    </Field>
  );

  const browser = form.device_type === 'webrtc';
  const email = (help: string): ReactNode => (
    <Field name="email" label={t('label.email')} help={t(help)}>
      <input type="email" value={form.email} autoComplete="off" onChange={(event) => set('email', event.target.value)} />
    </Field>
  );

  return (
    <Page
      title={creating ? t('page.title_8') : t('record.title', { number: row?.number ?? '', name: row?.display_name ?? '' })}
      back={{ label: t('page.title'), onClick: () => openPath(LIST), dirty: dirty && !creating }}
      loading={loading}
      actions={
        row ? (
          <>
            {portalButton?.(row)}
            <Button variant="danger" onClick={() => setDeleting(true)}>
              {t('action.delete')}
            </Button>
          </>
        ) : undefined
      }
    >
      {loadError ? (
        <Alert tone="danger">{loadError}</Alert>
      ) : (
        <form
          noValidate
          onSubmit={(event) => {
            event.preventDefault();
            void save();
          }}
        >
          <Tabs
            tabs={TABS.filter((key) => key !== 'sip' || !virtual).map((key) => ({ id: key, label: t(`tab.${key}`) }))}
            current={tab}
            onChange={(next) => setTab(next as Tab)}
          />
          <RecordForm>
            {tab === 'general' ? (
              <>
                <FormSection title={t('section.person')} note={t(virtual ? 'help.virtual_no_endpoint' : 'section.person_note')}>
                  <Field name="number" label={t('label.number')} help={t('help.unique_inside_this_tenant_3_8_digits')}>
                    <input value={form.number} inputMode="numeric" readOnly={!creating} onChange={(event) => set('number', event.target.value)} />
                  </Field>
                  {text('display_name', 'label.display_name', 'help.shown_as_caller_id_changing_this_also_updates_th')}
                  {email('help.user_address_for_this_extension_also_used_for_vo')}
                  {text('mobile', 'label.mobile', 'help.mobile')}
                  <Field name="department" label={t('label.department')} help={t('help.department')}>
                    <select value={form.team_id} onChange={(event) => set('team_id', event.target.value)}>
                      {teams.map((team) => (
                        <option key={team.id} value={team.id}>
                          {team.name}
                        </option>
                      ))}
                    </select>
                  </Field>
                  {text('notes', 'label.notes', 'help.notes')}
                  {creating ? (
                    <Field name="virtual" label={t('label.virtual_extension')} help={t('help.no_sip_phone_calls_go_to_voicemail_if_enabled_ot')}>
                      <Toggle checked={form.virtual} onChange={(next) => set('virtual', next)} />
                    </Field>
                  ) : null}
                </FormSection>
                <FormSection title={t('section.sign_in')} note={t('section.sign_in_note')}>
                  <Field name="user_password" label={t('label.user_password')} help={t(creating ? 'help.user_password_create' : 'help.user_password_edit')}>
                    <SecretInput
                      value={form.user_password}
                      onChange={(next) => set('user_password', next)}
                      shown={creating}
                      copied={t('toast.user_password_copied')}
                      load={creating ? undefined : loadWebPassword}
                      placeholder={t(creating ? 'placeholder.user_password' : 'placeholder.user_password_keep')}
                      onGenerate={() => set('user_password', generateSecret())}
                    />
                  </Field>
                </FormSection>
                <FormSection title={t('section.calling')} note={t('help.calling_summary_hint')}>
                  {policy('internal', form.calling_internal_policy_id, 'label.calling_inside', 'help.calling_inside', 'option.calling_inside_anyone', (next) =>
                    set('calling_internal_policy_id', next),
                  )}
                  {policy(
                    'outside',
                    form.calling_outside_policy_id || form.calling_policy_id,
                    'label.calling_outside',
                    'help.calling_outside',
                    'option.calling_outside_unrestricted',
                    (next) => {
                      set('calling_outside_policy_id', next);
                      set('calling_policy_id', next);
                    },
                  )}
                  {text('outbound_cid', 'label.outbound_cid', 'help.caller_id_number_used_when_this_person_dials_out', none)}
                  {text('emergency_cid', 'label.emergency_cid', 'help.caller_id_sent_on_emergency_calls_so_responders_', none)}
                </FormSection>
              </>
            ) : null}
            {tab === 'sip' && !virtual ? (
              <>
                <FormSection title={t('section.phone')} note={t('section.phone_note')}>
                  {choice('device_type', 'label.endpoint_type', 'help.endpoint_type', ['desk_phone', 'softphone', 'webrtc', 'mobile', 'ata'])}
                  {number('max_contacts', 'label.max_contacts', 'help.max_contacts', 1, 8)}
                  {row ? (
                    <>
                      {fixed('sip_username', 'label.sip_username', 'help.sip_username', row.sip_username ?? row.number)}
                      {fixed('sip_domain', 'label.sip_domain', 'help.sip_domain', row.sip_domain)}
                      {fixed('endpoint', 'label.sip_endpoint', 'help.sip_endpoint', row.endpoint)}
                    </>
                  ) : null}
                  <Field name="sip_password" label={t('label.sip_password')} help={t(creating ? 'help.sip_password_create' : 'help.sip_password_edit')}>
                    <SecretInput
                      value={form.sip_password}
                      onChange={(next) => set('sip_password', next)}
                      shown={creating}
                      copied={t('toast.sip_password_copied')}
                      placeholder={t('placeholder.sip_password')}
                      onGenerate={() => set('sip_password', generateSecret())}
                    />
                  </Field>
                </FormSection>
                <FormSection title={t('section.network')} note={t('section.network_note')} advanced>
                  {choice('transport', 'label.transport', 'help.transport', ['udp', 'tcp', 'tls', 'ws', 'wss'])}
                  {text('codecs', 'label.codecs', 'help.comma_separated_list_the_phone_is_allowed_to_use')}
                  {choice('dtmf_mode', 'label.dtmf_mode', 'help.dtmf_mode', ['rfc4733', 'inband', 'info', 'auto'])}
                  {number('qualify_frequency', 'label.qualify_frequency', 'help.qualify_frequency', 0, 3600)}
                  {toggle('force_rport', 'label.force_rport', 'help.nat_flags')}
                  <Field name="rewrite_contact" label={t('label.rewrite_contact')} help={t(browser ? 'help.rewrite_contact_webrtc' : 'help.rewrite_contact')}>
                    <Toggle checked={browser || form.rewrite_contact} disabled={browser} onChange={(next) => set('rewrite_contact', next)} />
                  </Field>
                  {toggle('rtp_symmetric', 'label.rtp_symmetric', 'help.rtp_symmetric')}
                  <Field name="direct_media" label={t('label.direct_media')} help={t(browser ? 'help.direct_media_webrtc' : 'help.direct_media')}>
                    <Toggle checked={!browser && form.direct_media} disabled={browser} onChange={(next) => set('direct_media', next)} />
                  </Field>
                </FormSection>
              </>
            ) : null}
            {tab === 'voicemail' ? (
              <FormSection title={t('label.voicemail')} note={t('help.vm_tab')}>
                {toggle('vm_enabled', 'label.voicemail', 'help.turn_voicemail_on_for_this_extension')}
                {form.vm_enabled ? (
                  <>
                    {text('vm_pin', 'label.voicemail_pin', 'help.leave_empty_if_not_required_use_number_for_the_e', none)}
                    {choice('vm_email_mode', 'label.email_mode', 'help.sent_to_this_extension_s_email_on_the_details_ta', ['off', 'notify', 'attach'])}
                    {form.vm_email_mode !== 'off' ? email('help.vm_email_address') : null}
                    {form.vm_email_mode === 'attach'
                      ? choice('vm_attach_format', 'label.attach_format', 'help.audio_format_for_the_email_attachment', ['wav', 'mp3'])
                      : null}
                  </>
                ) : null}
              </FormSection>
            ) : null}
            {tab === 'forwarding' ? (
              <>
                <FormSection title={t('section.forward')} note={t('section.forward_note')}>
                  {number('ring_timeout', 'label.ring_timeout_seconds', 'help.how_long_this_phone_rings_before_the_call_follow', 5, 120)}
                  {text('fwd_always', 'label.forward_always', 'help.send_every_incoming_call_to_this_number_leave_em', none)}
                  {text('fwd_busy', 'label.forward_on_busy', 'help.where_to_send_the_call_if_this_person_is_already', none)}
                  {text('fwd_noanswer', 'label.forward_on_no_answer', 'help.where_to_send_the_call_if_nobody_answers_before_', none)}
                  {text('fwd_unavailable', 'label.forward_when_unavailable', 'help.where_to_send_the_call_if_the_phone_is_offline_o', none)}
                </FormSection>
                <FormSection title={t('label.fmfm')} note={t('help.fmfm')}>
                  {toggle('fmfm_enabled', 'label.fmfm', 'help.fmfm')}
                  {form.fmfm_enabled ? (
                    <>
                      <Field name="fmfm_strategy" label={t('label.fmfm_strategy')} help={t('help.fmfm_strategy')}>
                        <select value={form.fmfm_strategy} onChange={(event) => set('fmfm_strategy', event.target.value)}>
                          <option value="hunt">{t('option.fmfm_hunt')}</option>
                          <option value="ringall">{t('option.fmfm_ringall')}</option>
                        </select>
                      </Field>
                      {text('fmfm_list', 'label.fmfm_list', 'help.fmfm_list', t('placeholder.fmfm_list'))}
                    </>
                  ) : null}
                </FormSection>
              </>
            ) : null}
            {tab === 'features' ? (
              <>
                <FormSection title={t('section.during')}>
                  {toggle('call_waiting', 'label.call_waiting', 'help.allow_a_second_call_to_wait_while_this_person_is')}
                  {toggle('dnd', 'label.do_not_disturb', 'help.incoming_calls_do_not_ring_this_phone_until_dnd_')}
                </FormSection>
                <FormSection title={t('section.recording')}>
                  {choice('record_inbound', 'label.record_inbound', 'help.record_calls_that_arrive_at_this_extension_on_de', ['no', 'yes', 'ondemand'])}
                  {choice('record_outbound', 'label.record_outbound', 'help.record_calls_this_person_places_on_demand_lets_t', ['no', 'yes', 'ondemand'])}
                </FormSection>
                <FormSection title={t('section.groups')}>
                  {text('call_group', 'label.call_group', 'help.the_group_this_phone_belongs_to_other_phones_who', none)}
                  {text('pickup_group', 'label.pickup_group', 'help.which_ringing_phones_this_person_can_answer_with', none)}
                  {text('account_code', 'label.account_code', 'help.optional_code_written_on_call_records_for_billin', none)}
                </FormSection>
              </>
            ) : null}
          </RecordForm>
          <SaveBar
            dirty={dirty || creating}
            busy={busy}
            error={error}
            message={creating ? t('record.new_hint') : undefined}
            saveLabel={creating ? t('action.create') : undefined}
            discardLabel={creating ? t('action.cancel') : undefined}
            onSave={() => void save()}
            onDiscard={() => {
              if (creating) {
                openPath(LIST);
                return;
              }
              setError(null);
              setForm(JSON.parse(saved.current) as FormState);
            }}
          />
        </form>
      )}
      {deleting ? (
        <Confirm
          title={t('page.title_10')}
          body={t('body.the_sip_endpoint_and_linked_user_are_removed_tog')}
          confirmLabel={t('action.delete')}
          danger
          onCancel={() => setDeleting(false)}
          onConfirm={() => void remove()}
        />
      ) : null}
    </Page>
  );
}
