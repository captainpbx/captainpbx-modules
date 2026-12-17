import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { askFirst, Alert, Badge, Button, CellSub, CellTitle, EmptyState, Field, Fields, Modal, Page, Table, Toggle, useToast, usePageLoading } from '@captaincore/ui';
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
          <span>Available</span>
          <span className="pg-picker-count">{extensions.length - memberIds.length}</span>
        </div>
        <input
          className="pg-picker-search"
          type="search"
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          placeholder="Search number or name"
          aria-label="Search extensions"
        />
        <ul className="pg-picker-list">
          {available.length === 0 ? (
            <li className="pg-picker-empty">{query.trim() ? 'No matches.' : 'All extensions are selected.'}</li>
          ) : (
            available.map((ext) => (
              <li key={ext.id}>
                <button type="button" className="pg-picker-add" onClick={() => onChange([...memberIds, ext.id])}>
                  <span className="pg-picker-ext">
                    <strong>{ext.number}</strong>
                    <span>{ext.display_name}</span>
                  </span>
                  <span className="pg-picker-action">Add</span>
                </button>
              </li>
            ))
          )}
        </ul>
      </div>
      <div className="pg-picker-pane">
        <div className="pg-picker-head">
          <span>Members</span>
          <span className="pg-picker-count">{memberIds.length}</span>
        </div>
        <ul className="pg-picker-list pg-picker-selected">
          {memberIds.length === 0 ? (
            <li className="pg-picker-empty">Add extensions from the left.</li>
          ) : (
            memberIds.map((id, idx) => {
              const ext = byId.get(id);
              return (
                <li key={id} className="is-on">
                  <Badge tone="muted">{idx + 1}</Badge>
                  <span className="pg-picker-ext">
                    <strong>{ext?.number ?? '—'}</strong>
                    <span>{ext?.display_name ?? id}</span>
                  </span>
                  <span className="pg-member-order">
                    <button type="button" onClick={() => onChange(memberIds.filter((x) => x !== id))} aria-label="Remove">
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
      toast.push(edit ? 'Page group updated' : 'Page group created');
      setEdit(undefined);
      await reload();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'save_failed');
    }
  }

  async function remove(row: Group): Promise<void> {
    if (!(await askFirst(`Delete “${row.name}”?`))) return;
    const res = await api('DELETE', `/api/v1/paging/${row.id}`);
    if (!res.ok) {
      setError(String(res.data.error ?? 'delete_failed'));
      return;
    }
    toast.success('Page group deleted');
    await reload();
  }

  const busyOptions = busyModes.length > 0 ? busyModes : BUSY_FALLBACK;
  const alertOptions = alertTokens.length > 0 ? alertTokens : ALERT_FALLBACK;

  return (
    <Page title="Paging" lede="Broadcast your voice to auto-answer speakers. Intercom a single extension with *80 plus the number." loading={loading}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <div className="pg-toolbar">
        <Button type="button" onClick={openCreate} disabled={extensions.length === 0}>
          Add page group
        </Button>
      </div>
      {extensions.length === 0 ? (
        <EmptyState title="Need an extension" body="Page groups need at least one extension in this tenant." />
      ) : rows.length === 0 ? (
        <EmptyState title="No page groups" body="Create a group number and dial it from an idle phone. Do not transfer a live caller here." />
      ) : (
        <Table
          columns={[
            { key: 'name', header: 'Name' },
            { key: 'ext', header: 'Number' },
            { key: 'mode', header: 'Mode' },
            { key: 'members', header: 'Members' },
            { key: 'actions', header: '' },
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
            mode: r.duplex ? 'Talkback' : 'Announce',
            members: (r.members ?? []).map((m) => m.number).join(', ') || '—',
            actions: (
              <div className="ax-row-actions">
                <Button type="button" variant="ghost" onClick={() => openEdit(r)}>
                  Edit
                </Button>
                <Button type="button" variant="ghost" onClick={() => void remove(r)}>
                  Delete
                </Button>
              </div>
            ),
          }))}
        />
      )}

      {edit !== undefined ? (
        <Modal title={edit ? 'Edit page group' : 'Add page group'} size="lg" onClose={() => setEdit(undefined)}>
          <form onSubmit={(e) => void save(e)} className="pg-form">
            <p className="pg-hint">
              Dial this number from an idle phone. Do not transfer a live caller onto speakers unless you explicitly allow transfers below. Program phone keys as dial, not blind-transfer. Phones must allow intercom or auto-answer in their own settings — the page INVITE already includes the usual auto-answer SIP headers.
            </p>
            <Fields>
              <Field name="name" label="Name" help="Internal label shown in the list and in destination pickers. Callers dial the group number, not this name.">
                <input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required />
              </Field>
              <Field name="extension" label="Group number" help="Digits staff dial from an idle phone to start this page (2–8 digits). Must not collide with an extension, parking slot, or ring group. After you save, run Sync & Apply before the number works.">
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
                label="Busy members"
                help="What to do when a member is already on a call. Skip is the usual choice. Force barges only if the phone supports auto-answer while busy."
              >
                <OptionCards
                  name="pg-busy"
                  label="Busy members"
                  options={busyOptions}
                  value={form.busy_mode}
                  onChange={(busy_mode) => setForm({ ...form, busy_mode })}
                />
              </Field>
              <Field
                name="alert_info"
                label="Preferred auto-answer token"
                help="Which Alert-Info token to send first. Every page also sends Ring Answer, Intercom, ring-answer, the standard URI form, Call-Info answer-after=0, and Answer-Mode Auto. The phone must still allow intercom or auto-answer in its own settings."
              >
                <div className="pg-alert-token">
                  <OptionCards
                    name="pg-alert"
                    label="Preferred auto-answer token"
                    options={[...alertOptions, { id: ALERT_CUSTOM, label: 'Custom', help: ALERT_CUSTOM_HELP }]}
                    value={alertOptions.some((s) => s.id === form.alert_info) ? form.alert_info : ALERT_CUSTOM}
                    onChange={(id) => setForm({ ...form, alert_info: id === ALERT_CUSTOM ? '' : id })}
                  />
                  {!alertOptions.some((s) => s.id === form.alert_info) ? (
                    <input
                      value={form.alert_info}
                      onChange={(e) => setForm({ ...form, alert_info: e.target.value })}
                      placeholder="info=alert-autoanswer"
                      aria-label="Custom Alert-Info token"
                    />
                  ) : null}
                </div>
              </Field>
              <Field
                name="duplex"
                label="Talkback"
                help="Off (announce): listeners are muted so only you are heard — use for overhead speakers. On (talkback): listeners can speak back — use for a quick meeting. Same group number either way."
              >
                <div className="pg-toggle-block">
                  <Toggle checked={form.duplex} onChange={(v) => setForm({ ...form, duplex: v })} />
                  <p className="pg-choice-help">
                    {form.duplex
                      ? 'On — listeners can speak back (meeting / talkback).'
                      : 'Off — listeners are muted (overhead announce).'}
                  </p>
                </div>
              </Field>
              <Field
                name="allow_transfer_in"
                label="Allow transferred callers"
                help="Off (recommended): a live caller transferred onto this group hears an error and is not put on speakers. On: a transferred caller is paged out. Program phone keys as Dial, not Blind Transfer."
              >
                <div className="pg-toggle-block">
                  <Toggle checked={form.allow_transfer_in} onChange={(v) => setForm({ ...form, allow_transfer_in: v })} />
                  <p className="pg-choice-help">
                    {form.allow_transfer_in
                      ? 'On — a transferred caller is paged out over the speakers.'
                      : 'Off — a transferred caller hears an error and is not put on speakers (recommended).'}
                  </p>
                </div>
              </Field>
              <Field
                name="enabled"
                label="Enabled"
                help="On: the group number is dialable after Sync & Apply. Off: the group stays in the list but cannot be dialed until you turn it on and apply again."
              >
                <div className="pg-toggle-block">
                  <Toggle checked={form.enabled} onChange={(v) => setForm({ ...form, enabled: v })} />
                  <p className="pg-choice-help">
                    {form.enabled
                      ? 'On — staff can dial this group after Sync & Apply.'
                      : 'Off — the group stays in the list but is not dialable until you enable it and apply.'}
                  </p>
                </div>
              </Field>
              <Field
                name="members"
                label="Members"
                help="Every extension that should auto-answer this page, including SIP paging speakers (they are just extensions). An extension can belong to more than one group. Order does not change who hears the page."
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
              <Button type="submit" disabled={form.member_ids.length === 0}>
                Save
              </Button>
            </div>
          </form>
        </Modal>
      ) : null}
    </Page>
  );
}
