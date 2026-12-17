import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { useT } from '@captaincore/i18n';
import { api } from '@captaincore/api';
import { askFirst, Alert, Badge, Button, CellTitle, EmptyState, Field, Fields, Modal, Page, Table, Toggle, useToast, usePageLoading } from '@captaincore/ui';
import './paging.css';

export const routePath = '/paging';

type ExtOpt = { id: string; number: string; display_name: string };
type BusyOpt = { id: string; label: string; help: string };
type AlertOpt = { id: string; label: string; help: string };
type Member = { extension_id: string; number: string; display_name: string; sort: number };
type Group = {
  id: string;
  name: string;
  extension: string;
  duplex: boolean;
  busy_mode: string;
  alert_info: string | null;
  allow_transfer_in: boolean;
  enabled: boolean;
  members: Member[];
  member_ids: string[];
};

type FormState = {
  name: string;
  extension: string;
  duplex: boolean;
  busy_mode: string;
  alert_info: string;
  allow_transfer_in: boolean;
  enabled: boolean;
  member_ids: string[];
};

const EMPTY_FORM: FormState = {
  name: '',
  extension: '',
  duplex: false,
  busy_mode: 'skip',
  alert_info: 'info=alert-autoanswer',
  allow_transfer_in: false,
  enabled: true,
  member_ids: [],
};

const AVAILABLE_LIMIT = 80;

const BUSY_FALLBACK: BusyOpt[] = [
  {
    id: 'skip',
    label: 'Skip busy',
    help: 'Do not page members who are already on a call. Idle members still hear the page. Use this for everyday announce so you do not barge a live conversation.',
  },
  {
    id: 'force',
    label: 'Force',
    help: 'Page every member, even if they are on a call. The phone must support auto-answer barge. Use this for emergency or must-hear pages.',
  },
];

const ALERT_FALLBACK: AlertOpt[] = [
  {
    id: 'info=alert-autoanswer',
    label: 'Standard auto-answer',
    help: 'Sends Alert-Info <http://127.0.0.1>;info=alert-autoanswer first. Most SIP phones and paging speakers look for this. Every page also sends Call-Info answer-after=0, Answer-Mode Auto, and the other tokens below.',
  },
  {
    id: 'Ring Answer',
    label: 'Ring Answer',
    help: 'Sends a bare Alert-Info token Ring Answer first (not wrapped in a URI). Some desk phones only auto-answer when they see this exact token first.',
  },
  {
    id: 'Intercom',
    label: 'Intercom',
    help: 'Sends a bare Alert-Info token Intercom first. Some desk phones use this token for hands-free page.',
  },
  {
    id: 'ring-answer',
    label: 'ring-answer',
    help: 'Sends a bare Alert-Info token ring-answer first (lowercase, hyphen). Some Asterisk-branded desk phones look for this spelling.',
  },
];

const ALERT_CUSTOM = '__custom';
const ALERT_CUSTOM_HELP =
  'Type the exact Alert-Info token your phones are programmed to match. Do not paste Call-Info here. The page still adds Call-Info answer-after=0, Answer-Mode Auto, and the built-in Alert-Info tokens.';

function OptionCards({
  name,
  label,
  options,
  value,
  onChange,
}: {
  name: string;
  label: string;
  options: { id: string; label: string; help: string }[];
  value: string;
  onChange: (id: string) => void;
}) {
  return (
    <div className="pg-choices" role="radiogroup" aria-label={label}>
      {options.map((s) => {
        const selected = value === s.id;
        return (
          <label key={s.id} className={`pg-choice${selected ? ' is-selected' : ''}`}>
            <span className="pg-choice-top">
              <span className="pg-choice-label">{s.label}</span>
              <input
                type="radio"
                name={name}
                value={s.id}
                checked={selected}
                onChange={() => onChange(s.id)}
              />
            </span>
            {s.help ? <span className="pg-choice-help">{s.help}</span> : null}
          </label>
        );
      })}
    </div>
  );
}

function MemberPicker({
  extensions,
  memberIds,
  onChange,
}: {
  extensions: ExtOpt[];
  memberIds: string[];
  onChange: (ids: string[]) => void;
}) {
  const t = useT('paging');
  const [query, setQuery] = useState('');
  const byId = useMemo(() => new Map(extensions.map((e) => [e.id, e])), [extensions]);
  const selectedSet = useMemo(() => new Set(memberIds), [memberIds]);
  const available = useMemo(() => {
    const q = query.trim().toLowerCase();
    const list = extensions.filter((e) => !selectedSet.has(e.id));
    if (q === '') return list.slice(0, AVAILABLE_LIMIT);
    return list
      .filter((e) => e.number.includes(q) || e.display_name.toLowerCase().includes(q))
      .slice(0, AVAILABLE_LIMIT);
  }, [extensions, selectedSet, query]);

  return (
    <div className="pg-picker">
      <div className="pg-picker-pane">
        <div className="pg-picker-head">
          <span>{t('text.available')}</span>
          <span className="pg-picker-count">{extensions.length - memberIds.length}</span>
        </div>
        <input
          className="pg-picker-search"
          type="search"
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          placeholder={t('placeholder.search_number_or_name')}
          aria-label={t('aria_label.search_extensions')}
        />
        <ul className="pg-picker-list">
          {available.length === 0 ? (
            <li className="pg-picker-empty">{query.trim() ? t('text.no_matches') : t('text.all_extensions_are_selected')}</li>
          ) : (
            available.map((ext) => (
              <li key={ext.id}>
                <button type="button" className="pg-picker-add" onClick={() => onChange([...memberIds, ext.id])}>
                  <span className="pg-picker-ext">
                    <strong>{ext.number}</strong>
                    <span>{ext.display_name}</span>
                  </span>
                  <span className="pg-picker-action">{t('text.add')}</span>
                </button>
              </li>
            ))
          )}
        </ul>
      </div>
      <div className="pg-picker-pane">
        <div className="pg-picker-head">
          <span>{t('text.members')}</span>
          <span className="pg-picker-count">{memberIds.length}</span>
        </div>
        <ul className="pg-picker-list pg-picker-selected">
          {memberIds.length === 0 ? (
            <li className="pg-picker-empty">{t('text.add_extensions_from_the_left')}</li>
          ) : (
            memberIds.map((id, idx) => {
              const ext = byId.get(id);
              return (
                <li key={id} className="is-on">
                  <Badge>{idx + 1}</Badge>
                  <span className="pg-picker-ext">
                    <strong>{ext?.number ?? '—'}</strong>
                    <span>{ext?.display_name ?? id}</span>
                  </span>
                  <span className="pg-member-order">
                    <button type="button" onClick={() => onChange(memberIds.filter((x) => x !== id))} aria-label={t('aria_label.remove')}>
                      ×
                    </button>
                  </span>
                </li>
              );
            })
          )}
        </ul>
      </div>
    </div>
  );
}

export function PagingPage() {
  const t = useT('paging');
  const toast = useToast();
  const [rows, setRows] = useState<Group[]>([]);
  const [extensions, setExtensions] = useState<ExtOpt[]>([]);
  const [busyModes, setBusyModes] = useState<BusyOpt[]>([]);
  const [alertTokens, setAlertTokens] = useState<AlertOpt[]>([]);
  const [error, setError] = useState('');
  const [edit, setEdit] = useState<Group | null | undefined>(undefined);
  const [form, setForm] = useState<FormState>(EMPTY_FORM);
  const [loading, finishLoading] = usePageLoading();

  async function reload(): Promise<void> {
    try {
      const res = await api('GET', '/api/v1/paging');
      if (!res.ok) {
        throw new Error(String(res.data.error ?? 'load_failed'));
      }
      setRows(Array.isArray(res.data.groups) ? (res.data.groups as Group[]) : []);
      setExtensions(Array.isArray(res.data.extensions) ? (res.data.extensions as ExtOpt[]) : []);
      setBusyModes(Array.isArray(res.data.busy_modes) ? (res.data.busy_modes as BusyOpt[]) : []);
      setAlertTokens(Array.isArray(res.data.alert_tokens) ? (res.data.alert_tokens as AlertOpt[]) : []);
    } finally {
      finishLoading();
    }
  }

  useEffect(() => {
    reload().catch((e: Error) => setError(e.message));
  }, []);

  function openCreate(): void {
    setEdit(null);
    setForm({ ...EMPTY_FORM, busy_mode: busyModes[0]?.id ?? 'skip' });
  }

  function openEdit(row: Group): void {
    setEdit(row);
    setForm({
      name: row.name,
      extension: row.extension,
      duplex: row.duplex,
      busy_mode: row.busy_mode,
      alert_info: row.alert_info ?? 'info=alert-autoanswer',
      allow_transfer_in: row.allow_transfer_in,
      enabled: row.enabled,
      member_ids: row.member_ids ?? [],
    });
  }

  async function save(e: FormEvent): Promise<void> {
    e.preventDefault();
    setError('');
    try {
      const res = edit
        ? await api('PATCH', `/api/v1/paging/${edit.id}`, form)
        : await api('POST', '/api/v1/paging', form);
      if (!res.ok) {
        throw new Error(String(res.data.error ?? res.data.message ?? 'save_failed'));
      }
      toast.push(edit ? t('msg.page_group_updated') : t('msg.page_group_created'));
      setEdit(undefined);
      await reload();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'save_failed');
    }
  }

  async function remove(row: Group): Promise<void> {
    if (!(await askFirst(t('msg.delete', { name: String(row.name) })))) return;
    const res = await api('DELETE', `/api/v1/paging/${row.id}`);
    if (!res.ok) {
      setError(String(res.data.error ?? 'delete_failed'));
      return;
    }
    toast.success(t('msg.page_group_deleted'));
    await reload();
  }

  const busyOptions = busyModes.length > 0 ? busyModes : BUSY_FALLBACK;
  const alertOptions = alertTokens.length > 0 ? alertTokens : ALERT_FALLBACK;

  return (
    <Page title={t('page.title')} lede={t('lede.broadcast_your_voice_to_auto_answer_speakers')} loading={loading}
      actions={
        <Button variant="primary" onClick={openCreate} disabled={extensions.length === 0}>
          {t('text.add_page_group')}
        </Button>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {extensions.length === 0 ? (
        <EmptyState title={t('title.need_an_extension')} body={t('body.page_groups_need_at_least_one_extension_in_t')} />
      ) : rows.length === 0 ? (
        <EmptyState title={t('title.no_page_groups')} body={t('body.create_a_group_number_and_dial_it_from_an_id')} />
      ) : (
        <Table
          columns={[
            { key: 'name', header: t('header.name') },
            { key: 'ext', header: t('header.number') },
            { key: 'mode', header: t('header.mode') },
            { key: 'members', header: t('text.members') },
            { key: 'state', header: t('header.status') },
            { key: 'actions', header: '' },
          ]}
          rows={rows.map((r) => ({
            key: r.id,
            name: (
              <>
                <CellTitle>{r.name}</CellTitle>
                
              </>
            ),
            ext: r.extension,
            mode: r.duplex ? 'Talkback' : 'Announce',
            members: (r.members ?? []).map((m) => m.number).join(', ') || '—',
            state: <Badge tone={r.enabled ? 'ok' : 'muted'}>{r.enabled ? t('text.on') : t('text.off')}</Badge>,
            actions: (
              <div className="ax-row-actions">
                <Button type="button" variant="ghost" onClick={() => openEdit(r)}>
                  {t('text.edit')}
                </Button>
                <Button type="button" variant="danger" onClick={() => void remove(r)}>
                  {t('text.delete')}
                </Button>
              </div>
            ),
          }))}
        />
      )}

      {edit !== undefined ? (
        <Modal title={edit ? t('title.edit_page_group') : t('text.add_page_group')} size="lg" onClose={() => setEdit(undefined)}>
          <form onSubmit={(e) => void save(e)} className="pg-form">
            <p className="ax-muted">
              {t('text.dial_this_number_from_an_idle_phone_do_not_t')}
            </p>
            <Fields>
              <Field name="name" label={t('header.name')} help={t('help.internal_label_shown_in_the_list_and_in_dest')}>
                <input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required />
              </Field>
              <Field name="extension" label={t('label.group_number')} help={t('help.digits_staff_dial_from_an_idle_phone_to_star')}>
                <input
                  value={form.extension}
                  onChange={(e) => setForm({ ...form, extension: e.target.value })}
                  required
                  pattern="[0-9]{2,8}"
                  placeholder="9000"
                />
              </Field>
              <Field
                name="busy_mode"
                label={t('label.busy_members')}
                help={t('help.what_to_do_when_a_member_is_already_on_a_cal')}
              >
                <OptionCards
                  name="pg-busy"
                  label={t('label.busy_members')}
                  options={busyOptions}
                  value={form.busy_mode}
                  onChange={(busy_mode) => setForm({ ...form, busy_mode })}
                />
              </Field>
              <Field
                name="alert_info"
                label={t('label.preferred_auto_answer_token')}
                help={t('help.which_alert_info_token_to_send_first_every_p')}
              >
                <div className="pg-alert-token">
                  <OptionCards
                    name="pg-alert"
                    label={t('label.preferred_auto_answer_token')}
                    options={[...alertOptions, { id: ALERT_CUSTOM, label: t('label.custom'), help: ALERT_CUSTOM_HELP }]}
                    value={alertOptions.some((s) => s.id === form.alert_info) ? form.alert_info : ALERT_CUSTOM}
                    onChange={(id) => setForm({ ...form, alert_info: id === ALERT_CUSTOM ? '' : id })}
                  />
                  {!alertOptions.some((s) => s.id === form.alert_info) ? (
                    <input
                      value={form.alert_info}
                      onChange={(e) => setForm({ ...form, alert_info: e.target.value })}
                      placeholder="info=alert-autoanswer"
                      aria-label={t('aria_label.custom_alert_info_token')}
                    />
                  ) : null}
                </div>
              </Field>
              <Field
                name="duplex"
                label={t('label.talkback')}
                help={t('help.off_announce_listeners_are_muted_so_only_you')}
              >
                <Toggle checked={form.duplex} onChange={(v) => setForm({ ...form, duplex: v })} />
              </Field>
              <Field
                name="allow_transfer_in"
                label={t('label.allow_transferred_callers')}
                help={t('help.off_recommended_a_live_caller_transferred_on')}
              >
                <Toggle checked={form.allow_transfer_in} onChange={(v) => setForm({ ...form, allow_transfer_in: v })} />
              </Field>
              <Field
                name="enabled"
                label={t('label.enabled')}
                help={t('help.on_the_group_number_is_dialable_after_sync_a')}
              >
                <Toggle checked={form.enabled} onChange={(v) => setForm({ ...form, enabled: v })} />
              </Field>
              <Field
                name="members"
                label={t('text.members')}
                help={t('help.every_extension_that_should_auto_answer_this')}
              >
                <MemberPicker
                  extensions={extensions}
                  memberIds={form.member_ids}
                  onChange={(member_ids) => setForm({ ...form, member_ids })}
                />
              </Field>
            </Fields>
            <div className="ax-form-foot">
              <Button type="button" variant="ghost" onClick={() => setEdit(undefined)}>
                {t('text.cancel')}
              </Button>
              <Button type="submit" variant="primary" disabled={form.member_ids.length === 0}>
                {t('text.save')}
              </Button>
            </div>
          </form>
        </Modal>
      ) : null}
    </Page>
  );
}
