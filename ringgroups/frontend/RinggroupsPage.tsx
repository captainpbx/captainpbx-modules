import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { askFirst, Alert, Badge, Button, CellSub, CellTitle, DestinationPicker, EmptyState, Field, Fields, Modal, Page, Table, Toggle, useToast, type DestinationValue, usePageLoading } from '@captaincore/ui';
import './ringgroups.css';

export const routePath = '/ringgroups';

type ExtOpt = { id: string; number: string; display_name: string };
type StrategyOpt = { id: string; label: string; help: string };
type RecordingOpt = { id: string; label: string; help: string };
type MohOpt = { id: string; name: string; asterisk_class: string };
type PromptOpt = { id: string; name: string; status: string };
type Member = { extension_id: string; number: string; display_name: string; sort: number };
type Ringgroup = {
  id: string;
  name: string;
  extension: string;
  strategy: string;
  ring_time: number;
  skip_busy: boolean;
  cid_prefix: string | null;
  recording: string;
  moh_class_id: string | null;
  alert_info: string | null;
  announcement_prompt_id: string | null;
  destination_type: string;
  destination_id: string | null;
  destination_arg: string | null;
  destination_label?: string;
  enabled: boolean;
  members: Member[];
  member_ids: string[];
};

type FormState = {
  name: string;
  extension: string;
  strategy: string;
  ring_time: number;
  skip_busy: boolean;
  cid_prefix: string;
  recording: string;
  moh_class_id: string;
  alert_info: string;
  announcement_prompt_id: string;
  enabled: boolean;
  member_ids: string[];
  destination_type: string;
  destination_id: string | null;
  destination_arg: string | null;
};

const EMPTY_FORM: FormState = {
  name: '',
  extension: '',
  strategy: 'ringall',
  ring_time: 20,
  skip_busy: false,
  cid_prefix: '',
  recording: 'never',
  moh_class_id: '',
  alert_info: '',
  announcement_prompt_id: '',
  enabled: true,
  member_ids: [],
  destination_type: 'hangup',
  destination_id: null,
  destination_arg: null,
};

const AVAILABLE_LIMIT = 80;

function MemberPicker({
  extensions,
  memberIds,
  onChange,
}: {
  extensions: ExtOpt[];
  memberIds: string[];
  onChange: (ids: string[]) => void;
}) {
  const t = useT('ringgroups');
  const [query, setQuery] = useState('');
  const byId = useMemo(() => new Map(extensions.map((e) => [e.id, e])), [extensions]);
  const selectedSet = useMemo(() => new Set(memberIds), [memberIds]);

  const available = useMemo(() => {
    const q = query.trim().toLowerCase();
    const list = extensions.filter((e) => !selectedSet.has(e.id));
    if (q === '') {
      return list.slice(0, AVAILABLE_LIMIT);
    }
    return list
      .filter(
        (e) =>
          e.number.includes(q) ||
          e.display_name.toLowerCase().includes(q) ||
          `${e.number} ${e.display_name}`.toLowerCase().includes(q),
      )
      .slice(0, AVAILABLE_LIMIT);
  }, [extensions, selectedSet, query]);

  const availableTotal = useMemo(() => {
    const q = query.trim().toLowerCase();
    const list = extensions.filter((e) => !selectedSet.has(e.id));
    if (q === '') return list.length;
    return list.filter(
      (e) =>
        e.number.includes(q) ||
        e.display_name.toLowerCase().includes(q) ||
        `${e.number} ${e.display_name}`.toLowerCase().includes(q),
    ).length;
  }, [extensions, selectedSet, query]);

  function add(id: string): void {
    if (selectedSet.has(id)) return;
    onChange([...memberIds, id]);
  }

  function remove(id: string): void {
    onChange(memberIds.filter((x) => x !== id));
  }

  function move(id: string, dir: -1 | 1): void {
    const list = [...memberIds];
    const i = list.indexOf(id);
    if (i < 0) return;
    const j = i + dir;
    if (j < 0 || j >= list.length) return;
    const tmp = list[i];
    list[i] = list[j];
    list[j] = tmp;
    onChange(list);
  }

  return (
    <div className="rg-picker">
      <div className="rg-picker-pane">
        <div className="rg-picker-head">
          <span>Available</span>
          <span className="rg-picker-count">{availableTotal}</span>
        </div>
        <input
          className="rg-picker-search"
          type="search"
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          placeholder={t('placeholder.search_number_or_name')}
          aria-label={t('aria-label.search_extensions')}
        />
        <ul className="rg-picker-list">
          {available.length === 0 ? (
            <li className="rg-picker-empty">
              {query.trim() ? 'No matches — try another search.' : 'All extensions are selected.'}
            </li>
          ) : (
            available.map((ext) => (
              <li key={ext.id}>
                <button type="button" className="rg-picker-add" onClick={() => add(ext.id)}>
                  <span className="rg-picker-ext">
                    <strong>{ext.number}</strong>
                    <span>{ext.display_name}</span>
                  </span>
                  <span className="rg-picker-action">Add</span>
                </button>
              </li>
            ))
          )}
        </ul>
        {availableTotal > available.length ? (
          <p className="rg-picker-hint">Showing {available.length} of {availableTotal}. Type to narrow.</p>
        ) : null}
      </div>
      <div className="rg-picker-pane">
        <div className="rg-picker-head">
          <span>Members (hunt order)</span>
          <span className="rg-picker-count">{memberIds.length}</span>
        </div>
        <ul className="rg-picker-list rg-picker-selected">
          {memberIds.length === 0 ? (
            <li className="rg-picker-empty">Add extensions from the left. Order is used for hunt strategies.</li>
          ) : (
            memberIds.map((id, idx) => {
              const ext = byId.get(id);
              return (
                <li key={id} className="is-on">
                  <Badge tone="muted">{idx + 1}</Badge>
                  <span className="rg-picker-ext">
                    <strong>{ext?.number ?? '—'}</strong>
                    <span>{ext?.display_name ?? id}</span>
                  </span>
                  <span className="rg-member-order">
                    <button type="button" onClick={() => move(id, -1)} aria-label={t('aria-label.move_up')} disabled={idx === 0}>
                      ↑
                    </button>
                    <button
                      type="button"
                      onClick={() => move(id, 1)}
                      aria-label={t('aria-label.move_down')}
                      disabled={idx === memberIds.length - 1}
                    >
                      ↓
                    </button>
                    <button type="button" onClick={() => remove(id)} aria-label={t('aria-label.remove')}>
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

function ChoicePane({
  options,
  value,
  onChange,
  ariaLabel,
}: {
  options: { id: string; label: string; help?: string }[];
  value: string;
  onChange: (id: string) => void;
  ariaLabel: string;
}) {
  const selected = options.find((opt) => opt.id === value);
  return (
    <div className="rg-choice-pane">
      <ul className="rg-picker-list rg-choice-list" role="radiogroup" aria-label={ariaLabel}>
        {options.map((opt) => {
          const on = opt.id === value;
          return (
            <li key={opt.id} className={on ? 'is-on' : undefined}>
              <button
                type="button"
                role="radio"
                aria-checked={on}
                className="rg-picker-add"
                onClick={() => onChange(opt.id)}
              >
                <span className="rg-picker-ext">
                  <strong>{opt.label}</strong>
                </span>
                <span className={`rg-choice-mark${on ? ' is-on' : ''}`} aria-hidden="true" />
              </button>
            </li>
          );
        })}
      </ul>
      {selected?.help ? <p className="rg-picker-hint">{selected.help}</p> : null}
    </div>
  );
}

export function RinggroupsPage() {
  const t = useT('ringgroups');
  const toast = useToast();
  const [rows, setRows] = useState<Ringgroup[]>([]);
  const [extensions, setExtensions] = useState<ExtOpt[]>([]);
  const [strategies, setStrategies] = useState<StrategyOpt[]>([]);
  const [recordingModes, setRecordingModes] = useState<RecordingOpt[]>([]);
  const [mohClasses, setMohClasses] = useState<MohOpt[]>([]);
  const [prompts, setPrompts] = useState<PromptOpt[]>([]);
  const [error, setError] = useState('');
  const [edit, setEdit] = useState<Ringgroup | null | undefined>(undefined);
  const [form, setForm] = useState<FormState>(EMPTY_FORM);

  const [loading, finishLoading] = usePageLoading();

  async function reload(): Promise<void> {
    try {
    const res = await api('GET', '/api/v1/ringgroups');
    if (!res.ok) {
      throw new Error(String(res.data.error ?? 'load_failed'));
    }
    setRows(Array.isArray(res.data.ringgroups) ? (res.data.ringgroups as Ringgroup[]) : []);
    setExtensions(Array.isArray(res.data.extensions) ? (res.data.extensions as ExtOpt[]) : []);
    if (Array.isArray(res.data.strategies) && res.data.strategies.length > 0) {
      const first = res.data.strategies[0];
      if (typeof first === 'string') {
        setStrategies(
          (res.data.strategies as string[]).map((id) => ({ id, label: id, help: '' })),
        );
      } else {
        setStrategies(res.data.strategies as StrategyOpt[]);
      }
    }
    if (Array.isArray(res.data.recording_modes)) {
      setRecordingModes(res.data.recording_modes as RecordingOpt[]);
    }
    setMohClasses(Array.isArray(res.data.moh_classes) ? (res.data.moh_classes as MohOpt[]) : []);
    setPrompts(Array.isArray(res.data.prompts) ? (res.data.prompts as PromptOpt[]) : []);
    } finally {
      finishLoading();
    }
  }

  useEffect(() => {
    reload().catch((e: Error) => setError(e.message));
  }, []);

  function openCreate(): void {
    setEdit(null);
    setForm({
      ...EMPTY_FORM,
      strategy: strategies[0]?.id ?? 'ringall',
      recording: recordingModes[0]?.id ?? 'never',
    });
  }

  function openEdit(row: Ringgroup): void {
    setEdit(row);
    setForm({
      name: row.name,
      extension: row.extension,
      strategy: row.strategy,
      ring_time: row.ring_time,
      skip_busy: row.skip_busy,
      cid_prefix: row.cid_prefix ?? '',
      recording: row.recording ?? 'never',
      moh_class_id: row.moh_class_id ?? '',
      alert_info: row.alert_info ?? '',
      announcement_prompt_id: row.announcement_prompt_id ?? '',
      enabled: row.enabled,
      member_ids: row.member_ids ?? [],
      destination_type: row.destination_type,
      destination_id: row.destination_id,
      destination_arg: row.destination_arg,
    });
  }

  async function save(e: FormEvent): Promise<void> {
    e.preventDefault();
    setError('');
    const body = {
      ...form,
      cid_prefix: form.cid_prefix.trim() === '' ? null : form.cid_prefix.trim(),
      moh_class_id: form.moh_class_id === '' ? null : form.moh_class_id,
      alert_info: form.alert_info.trim() === '' ? null : form.alert_info.trim(),
      announcement_prompt_id: form.announcement_prompt_id === '' ? null : form.announcement_prompt_id,
    };
    try {
      const res = edit
        ? await api('PATCH', `/api/v1/ringgroups/${edit.id}`, body)
        : await api('POST', '/api/v1/ringgroups', body);
      if (!res.ok) {
        throw new Error(String(res.data.error ?? res.data.message ?? 'save_failed'));
      }
      toast.push(edit ? 'Ring group updated' : 'Ring group created');
      setEdit(undefined);
      await reload();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'save_failed');
    }
  }

  async function remove(row: Ringgroup): Promise<void> {
    if (!(await askFirst(`Delete “${row.name}”?`))) return;
    const res = await api('DELETE', `/api/v1/ringgroups/${row.id}`);
    if (!res.ok) {
      setError(String(res.data.error ?? 'delete_failed'));
      return;
    }
    toast.success(t('toast.deleted'));
    await reload();
  }

  const dest: DestinationValue = {
    type: form.destination_type,
    id: form.destination_id,
    arg: form.destination_arg,
  };

  const strategyLabel = (id: string): string => strategies.find((s) => s.id === id)?.label ?? id;

  const strategyOptions =
    strategies.length > 0
      ? strategies
      : [
          {
            id: 'ringall',
            label: 'Ring all',
            help: 'Rings every member at the same time until someone answers or ring time runs out. Choose this when anyone in the group can take the call and you want the fastest answer.',
          },
        ];
  const recordingOptions =
    recordingModes.length > 0
      ? recordingModes
      : [
          {
            id: 'never',
            label: 'Never',
            help: 'This ring group does not start a recording. Someone can still start one later if their extension allows it. Choose this when the group should not record by default.',
          },
          {
            id: 'ondemand',
            label: 'On demand',
            help: 'This ring group does not record automatically. Someone on the call can start recording with the recording feature code when policy allows. Choose this when recording should be optional.',
          },
          {
            id: 'always',
            label: 'Always',
            help: 'Records the call as soon as it enters this ring group (both sides after answer). Choose this when every call to the group should be kept.',
          },
        ];

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={loading}
      actions={
        <Button variant="primary" onClick={openCreate} disabled={extensions.length === 0}>{t('action.add_ring_group')}</Button>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {extensions.length === 0 ? (
        <EmptyState title={t('page.title_2')} body="Ring groups need at least one extension in this tenant." />
      ) : rows.length === 0 ? (
        <EmptyState title={t('page.title_3')} body="Create a group number that rings multiple extensions." />
      ) : (
        <Table
          columns={[
            { key: 'name', header: 'Name' },
            { key: 'ext', header: 'Number' },
            { key: 'strategy', header: 'Strategy' },
            { key: 'members', header: 'Members' },
            { key: 'dest', header: 'No answer' },
            { key: 'actions', header: '', className: 'is-end' },
          ]}
          rows={rows.map((r) => ({
            key: r.id,
            name: (
              <>
                <CellTitle>{r.name}</CellTitle>
                {!r.enabled ? <CellSub>Disabled</CellSub> : null}
              </>
            ),
            ext: r.extension,
            strategy: strategyLabel(r.strategy),
            members: (r.members ?? []).map((m) => m.number).join(', ') || '—',
            dest: r.destination_label ?? r.destination_type,
            actions: (
              <div className="ax-row-actions">
                <Button type="button" variant="ghost" onClick={() => openEdit(r)}>
                  Edit
                </Button>
                <Button type="button" variant="danger" onClick={() => void remove(r)}>
                  Delete
                </Button>
              </div>
            ),
          }))}
        />
      )}

      {edit !== undefined ? (
        <Modal
          title={edit ? 'Edit ring group' : 'Add ring group'}
          size="lg"
          onClose={() => setEdit(undefined)}
        >
          <form onSubmit={(e) => void save(e)} className="rg-form">
            <Fields>
              <Field
                name="name"
                label={t('label.name')}
                help={t('help.internal_label_shown_in_the_list_and_destination')}
              >
                <input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required />
              </Field>

              <Field
                name="extension"
                label={t('label.group_number')}
                help={t('help.digits_callers_dial_to_reach_this_group_2_8_digi')}
              >
                <input
                  value={form.extension}
                  onChange={(e) => setForm({ ...form, extension: e.target.value })}
                  required
                  pattern="[0-9]{2,8}"
                  placeholder="600"
                />
              </Field>

              <Field
                name="strategy"
                label={t('label.ring_strategy')}
                help={t('help.how_members_are_dialed_when_this_group_number_is')}
              >
                <ChoicePane
                  options={strategyOptions}
                  value={form.strategy}
                  onChange={(strategy) => setForm({ ...form, strategy })}
                  ariaLabel={t('aria-label.ring_strategy')}
                />
              </Field>

              <Field
                name="ring_time"
                label={t('label.ring_time_seconds')}
                help={t('help.how_long_each_dial_attempt_rings_before_moving_o')}
              >
                <input
                  type="number"
                  min={5}
                  max={300}
                  value={form.ring_time}
                  onChange={(e) => setForm({ ...form, ring_time: Number(e.target.value) })}
                />
              </Field>

              <Field
                name="cid_prefix"
                label={t('label.cid_name_prefix')}
                help={t('help.text_prepended_to_the_caller_s_name_on_member_ph')}
              >
                <input
                  value={form.cid_prefix}
                  onChange={(e) => setForm({ ...form, cid_prefix: e.target.value })}
                  placeholder="Sales:"
                />
              </Field>

              <Field
                name="recording"
                label={t('label.call_recording')}
                help={t('help.whether_this_group_starts_mixmonitor_every_mode_')}
              >
                <ChoicePane
                  options={recordingOptions}
                  value={form.recording}
                  onChange={(recording) => setForm({ ...form, recording })}
                  ariaLabel={t('aria-label.call_recording')}
                />
              </Field>

              <Field
                name="moh_class_id"
                label={t('label.music_on_hold')}
                help={t('help.while_members_are_ringing_play_this_moh_class_to')}
              >
                <select
                  value={form.moh_class_id}
                  onChange={(e) => setForm({ ...form, moh_class_id: e.target.value })}
                >
                  <option value="">Default ringback</option>
                  {mohClasses.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </select>
              </Field>

              <Field
                name="announcement_prompt_id"
                label={t('label.announcement_before_ring')}
                help={t('help.optional_prompt_played_to_the_caller_before_memb')}
              >
                <select
                  value={form.announcement_prompt_id}
                  onChange={(e) => setForm({ ...form, announcement_prompt_id: e.target.value })}
                >
                  <option value="">None</option>
                  {prompts.map((p) => (
                    <option key={p.id} value={p.id}>
                      {p.name}
                    </option>
                  ))}
                </select>
              </Field>

              <Field
                name="alert_info"
                label={t('label.alert_info')}
                help={t('help.sip_alert_info_value_for_distinctive_ring_on_sup')}
              >
                <input
                  value={form.alert_info}
                  onChange={(e) => setForm({ ...form, alert_info: e.target.value })}
                  placeholder={t('placeholder.optional_distinctive_ring')}
                />
              </Field>

              <Field
                name="skip_busy"
                label={t('label.skip_busy_members')}
                help={t('help.when_on_only_ring_members_whose_devices_report_i')}
              >
                <Toggle checked={form.skip_busy} onChange={(v) => setForm({ ...form, skip_busy: v })} />
              </Field>

              <Field
                name="enabled"
                label={t('label.enabled')}
                help={t('help.disabled_groups_stay_in_the_list_but_are_not_dia')}
              >
                <Toggle checked={form.enabled} onChange={(v) => setForm({ ...form, enabled: v })} />
              </Field>

              <Field
                name="destination"
                label={t('label.if_no_answer')}
                help={t('help.where_to_send_the_call_when_nobody_answers_all_m')}
              >
                <DestinationPicker
                  value={dest}
                  onChange={(v) =>
                    setForm({
                      ...form,
                      destination_type: v.type,
                      destination_id: v.id,
                      destination_arg: v.arg ?? null,
                    })
                  }
                />
              </Field>

              <Field
                name="members"
                label={t('label.members')}
                help={t('help.ordered_list_of_extensions_order_matters_for_hun')}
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
                Cancel
              </Button>
              <Button type="submit" disabled={form.member_ids.length === 0}>{t('action.save')}</Button>
            </div>
          </form>
        </Modal>
      ) : null}
    </Page>
  );
}
