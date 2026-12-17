import { useEffect, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  Button,
  CellSub,
  CellTitle,
  DestinationPicker,
  EmptyState,
  Field,
  Fields,
  Modal,
  Page,
  Table,
  Tabs,
  Toggle,
  useToast,
  useViewOnly,
  usePageLoading,
  type DestinationValue,
} from '@captaincore/ui';
import './conferences.css';

export const routePath = '/conferences';

type MohOpt = { id: string; name: string };
type PromptOpt = { id: string; name: string };
type AclRow = { user_id: string; can_manage: boolean; can_invite: boolean; can_listen_mix: boolean };
type Room = {
  id: string;
  number: string;
  name: string;
  user_pin: string;
  admin_pin: string;
  leader_wait: boolean;
  end_when_leader_leaves: boolean;
  mute_on_join: boolean;
  quiet: boolean;
  announce_join_leave: boolean;
  announce_user_count: boolean;
  drop_silence: boolean;
  max_users: number;
  moh_class_id: string | null;
  join_prompt_id: string | null;
  allow_menu: boolean;
  record_mix: boolean;
  window_enabled: boolean;
  window_timespec: string;
  dest_closed_type: string;
  dest_closed_id: string | null;
  dest_closed_arg: string | null;
  dest_closed_label?: string;
  enabled: boolean;
  acl: AclRow[];
};
type Directory = {
  id: string;
  number: string;
  name: string;
  greeting_prompt_id: string | null;
  digits: number;
  dest_invalid_type: string;
  dest_invalid_id: string | null;
  dest_invalid_arg: string | null;
  dest_invalid_label?: string;
  enabled: boolean;
};
type Member = { channel: string; caller_number: string; caller_name: string; admin: boolean; muted: boolean; talking: boolean };
type LiveRoom = { id: string; number: string; name: string; members: Member[]; can_manage: boolean; can_invite: boolean };
type RoomForm = {
  name: string;
  number: string;
  user_pin: string;
  admin_pin: string;
  leader_wait: boolean;
  end_when_leader_leaves: boolean;
  mute_on_join: boolean;
  quiet: boolean;
  announce_join_leave: boolean;
  announce_user_count: boolean;
  drop_silence: boolean;
  max_users: number;
  moh_class_id: string;
  join_prompt_id: string;
  allow_menu: boolean;
  record_mix: boolean;
  window_enabled: boolean;
  window_timespec: string;
  dest_closed_type: string;
  dest_closed_id: string | null;
  dest_closed_arg: string | null;
  enabled: boolean;
  acl: AclRow[];
};

const EMPTY_ROOM: RoomForm = {
  name: '',
  number: '',
  user_pin: '',
  admin_pin: '',
  leader_wait: false,
  end_when_leader_leaves: false,
  mute_on_join: false,
  quiet: false,
  announce_join_leave: false,
  announce_user_count: false,
  drop_silence: true,
  max_users: 0,
  moh_class_id: '',
  join_prompt_id: '',
  allow_menu: true,
  record_mix: false,
  window_enabled: false,
  window_timespec: '',
  dest_closed_type: 'hangup',
  dest_closed_id: null,
  dest_closed_arg: null,
  enabled: true,
  acl: [],
};

function roomToForm(r: Room): RoomForm {
  return {
    name: r.name,
    number: r.number,
    user_pin: r.user_pin,
    admin_pin: r.admin_pin,
    leader_wait: r.leader_wait,
    end_when_leader_leaves: r.end_when_leader_leaves,
    mute_on_join: r.mute_on_join,
    quiet: r.quiet,
    announce_join_leave: r.announce_join_leave,
    announce_user_count: r.announce_user_count,
    drop_silence: r.drop_silence,
    max_users: r.max_users,
    moh_class_id: r.moh_class_id ?? '',
    join_prompt_id: r.join_prompt_id ?? '',
    allow_menu: r.allow_menu,
    record_mix: r.record_mix,
    window_enabled: r.window_enabled,
    window_timespec: r.window_timespec,
    dest_closed_type: r.dest_closed_type,
    dest_closed_id: r.dest_closed_id,
    dest_closed_arg: r.dest_closed_arg,
    enabled: r.enabled,
    acl: r.acl ?? [],
  };
}

export function ConferencesPage() {
  const viewOnly = useViewOnly();
  const t = useT('conferences');
  const toast = useToast();
  const [tab, setTab] = useState('rooms');
  const [error, setError] = useState('');
  const [liveError, setLiveError] = useState('');
  const [rooms, setRooms] = useState<Room[]>([]);
  const [directories, setDirectories] = useState<Directory[]>([]);
  const [moh, setMoh] = useState<MohOpt[]>([]);
  const [prompts, setPrompts] = useState<PromptOpt[]>([]);
  const [live, setLive] = useState<LiveRoom[]>([]);
  const [edit, setEdit] = useState<Room | null | undefined>(undefined);
  const [form, setForm] = useState<RoomForm>(EMPTY_ROOM);
  const [dirEdit, setDirEdit] = useState<Directory | null | undefined>(undefined);
  const [dirForm, setDirForm] = useState({
    name: '',
    number: '',
    greeting_prompt_id: '',
    digits: 4,
    dest_invalid_type: 'hangup',
    dest_invalid_id: null as string | null,
    dest_invalid_arg: null as string | null,
    enabled: true,
  });
  const [inviteId, setInviteId] = useState<Record<string, string>>({});
  const [extensions, setExtensions] = useState<Array<{ id: string; number: string; display_name: string }>>([]);
  const [people, setPeople] = useState<Array<{ id: string; username: string; display_name: string }>>([]);
  const [aclAdd, setAclAdd] = useState('');
  const [loading, finishLoading] = usePageLoading();

  async function load(): Promise<void> {
    const res = await api('GET', '/api/v1/conferences');
    if (!res.ok) {
      throw new Error(String(res.data.message ?? res.data.error ?? 'load_failed'));
    }
    setRooms((res.data.rooms as Room[]) ?? []);
    setDirectories((res.data.directories as Directory[]) ?? []);
    setMoh((res.data.moh_classes as MohOpt[]) ?? []);
    setPrompts((res.data.prompts as PromptOpt[]) ?? []);
  }

  useEffect(() => {
    (async () => {
      try {
        await load();
        const ex = await api('GET', '/api/v1/extensions?per_page=100');
        if (ex.ok) {
          const rows = (ex.data.items ?? ex.data.extensions) as Array<{ id: string; number: string; display_name: string }> | undefined;
          setExtensions(rows ?? []);
        }
        const pe = await api('GET', '/api/v1/users?per_page=50&compact=1');
        if (pe.ok) {
          setPeople((pe.data.users as Array<{ id: string; username: string; display_name: string }>) ?? []);
        }
        setError('');
      } catch (err) {
        setError(err instanceof Error ? err.message : 'load_failed');
      } finally {
        finishLoading();
      }
    })();
  }, [finishLoading]);

  useEffect(() => {
    if (tab !== 'live') return;
    let stop = false;
    const tick = async () => {
      const res = await api('GET', '/api/v1/conferences/live');
      if (stop) return;
      if (!res.ok) {
        setLiveError(String(res.data.message ?? res.data.error ?? 'load_failed'));
        return;
      }
      setLiveError('');
      setLive((res.data.rooms as LiveRoom[]) ?? []);
    };
    void tick();
    const id = window.setInterval(() => void tick(), 4000);
    return () => {
      stop = true;
      window.clearInterval(id);
    };
  }, [tab]);

  async function saveRoom(e: FormEvent): Promise<void> {
    e.preventDefault();
    if (viewOnly) {
      return;
    }
    const payload = {
      ...form,
      moh_class_id: form.moh_class_id || null,
      join_prompt_id: form.join_prompt_id || null,
    };
    const res = edit
      ? await api('PATCH', `/api/v1/conferences/${edit.id}`, payload)
      : await api('POST', '/api/v1/conferences', payload);
    if (!res.ok) {
      setError(String(res.data.message ?? res.data.error ?? 'save_failed'));
      return;
    }
    setEdit(undefined);
    toast.success(t('toast.saved'));
    await load();
  }

  async function removeRoom(row: Room): Promise<void> {
    if (viewOnly) {
      return;
    }
    const res = await api('DELETE', `/api/v1/conferences/${row.id}`, {});
    if (!res.ok) {
      setError(String(res.data.message ?? 'delete_failed'));
      return;
    }
    toast.success(t('toast.deleted'));
    await load();
  }

  async function saveDir(e: FormEvent): Promise<void> {
    e.preventDefault();
    if (viewOnly) {
      return;
    }
    const payload = { ...dirForm, greeting_prompt_id: dirForm.greeting_prompt_id || null };
    const res = dirEdit
      ? await api('PATCH', `/api/v1/conferences/directories/${dirEdit.id}`, payload)
      : await api('POST', '/api/v1/conferences/directories', payload);
    if (!res.ok) {
      setError(String(res.data.message ?? 'save_failed'));
      return;
    }
    setDirEdit(undefined);
    toast.success(t('toast.saved'));
    await load();
  }

  async function act(roomId: string, action: string, extra?: Record<string, string>): Promise<void> {
    if (viewOnly) {
      return;
    }
    const res = await api('POST', `/api/v1/conferences/${roomId}/actions`, { action, ...extra });
    if (!res.ok || res.data.ok === false) {
      toast.error(t('toast.action_fail'));
      return;
    }
    toast.success(t('toast.action_ok'));
  }

  const destClosed: DestinationValue = {
    type: form.dest_closed_type,
    id: form.dest_closed_id,
    arg: form.dest_closed_arg,
  };
  const destInvalid: DestinationValue = {
    type: dirForm.dest_invalid_type,
    id: dirForm.dest_invalid_id,
    arg: dirForm.dest_invalid_arg,
  };

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={loading}
      actions={
        tab === 'rooms' ? (
          <Button variant="primary" disabled={viewOnly} onClick={() => { if (!viewOnly) { setForm(EMPTY_ROOM); setEdit(null); } }}>
            {t('action.add_room')}
          </Button>
        ) : tab === 'directory' ? (
          <Button variant="primary" disabled={viewOnly} onClick={() => { if (!viewOnly) { setDirForm({ name: '', number: '', greeting_prompt_id: '', digits: 4, dest_invalid_type: 'hangup', dest_invalid_id: null, dest_invalid_arg: null, enabled: true }); setDirEdit(null); } }}>
            {t('action.add_directory')}
          </Button>
        ) : undefined
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <Tabs
        tabs={[
          { id: 'rooms', label: t('tab.rooms') },
          { id: 'directory', label: t('tab.directory') },
          { id: 'live', label: t('tab.live') },
        ]}
        current={tab}
        onChange={setTab}
      />

      {tab === 'rooms' ? (
        <>
          {rooms.length === 0 ? (
            <EmptyState title={t('rooms.empty')}>{t('rooms.empty_hint')}</EmptyState>
          ) : (
            <Table
              columns={[
                { key: 'name', header: t('col.name') },
                { key: 'number', header: t('col.number') },
                { key: 'pin', header: t('col.pin') },
                { key: 'actions', header: '', className: 'is-end' },
              ]}
              rows={rooms.map((r) => ({
                key: r.id,
                name: (
                  <>
                    <CellTitle>{r.name}</CellTitle>
                    <CellSub>{r.enabled ? '' : t('status.off')}</CellSub>
                  </>
                ),
                number: r.number,
                pin: r.user_pin || t('pin.none'),
                actions: (
                  <div className="ax-row-actions">
                    <Button type="button" variant="ghost" viewOk onClick={() => { setForm(roomToForm(r)); setEdit(r); }}>
                      {t('action.edit')}
                    </Button>
                    <Button type="button" variant="danger" disabled={viewOnly} onClick={() => { if (!viewOnly) void removeRoom(r); }}>
                      {t('action.delete')}
                    </Button>
                  </div>
                ),
              }))}
            />
          )}
        </>
      ) : null}

      {tab === 'directory' ? (
        <>
          {directories.length === 0 ? (
            <EmptyState title={t('dir.empty')}>{t('dir.empty_hint')}</EmptyState>
          ) : (
            <Table
              columns={[
                { key: 'name', header: t('col.name') },
                { key: 'number', header: t('col.number') },
                { key: 'actions', header: '', className: 'is-end' },
              ]}
              rows={directories.map((d) => ({
                key: d.id,
                name: d.name,
                number: d.number,
                actions: (
                  <div className="ax-row-actions">
                    <Button
                      type="button"
                      variant="ghost"
                      viewOk
                      onClick={() => {
                        setDirForm({
                          name: d.name,
                          number: d.number,
                          greeting_prompt_id: d.greeting_prompt_id ?? '',
                          digits: d.digits,
                          dest_invalid_type: d.dest_invalid_type,
                          dest_invalid_id: d.dest_invalid_id,
                          dest_invalid_arg: d.dest_invalid_arg,
                          enabled: d.enabled,
                        });
                        setDirEdit(d);
                      }}
                    >
                      {t('action.edit')}
                    </Button>
                    <Button type="button" variant="danger" disabled={viewOnly} onClick={() => { if (!viewOnly) void api('DELETE', `/api/v1/conferences/directories/${d.id}`, {}).then(() => load()); }}>
                      {t('action.delete')}
                    </Button>
                  </div>
                ),
              }))}
            />
          )}
        </>
      ) : null}

      {tab === 'live' ? (
        <>
          {liveError ? <Alert tone="danger">{liveError}</Alert> : null}
          {live.length === 0 ? (
            <EmptyState title={t('live.empty')}>{t('live.empty_hint')}</EmptyState>
          ) : (
            live.map((r) => (
              <section key={r.id} className="conf-live-room">
                <h2>
                  {r.name} ({r.number})
                </h2>
                {r.can_manage ? (
                  <div className="ax-row-actions">
                    <Button type="button" variant="secondary" disabled={viewOnly} onClick={() => void act(r.id, 'lock')}>{t('action.lock')}</Button>
                    <Button type="button" variant="secondary" disabled={viewOnly} onClick={() => void act(r.id, 'unlock')}>{t('action.unlock')}</Button>
                  </div>
                ) : null}
                {r.members.length === 0 ? <p className="conf-live-idle">{t('live.idle')}</p> : null}
                {r.members.map((m) => (
                  <div key={m.channel} className="conf-member">
                    <div className="conf-member__meta">
                      <strong>{m.caller_name || m.caller_number || m.channel}</strong>
                      <small>
                        {m.caller_number}
                        {m.admin ? t('text.leader') : ''}
                        {m.talking ? t('text.talking') : ''}
                        {m.muted ? t('text.muted') : ''}
                      </small>
                    </div>
                    {r.can_manage ? (
                      <div className="ax-row-actions">
                        <Button type="button" variant="ghost" disabled={viewOnly} onClick={() => void act(r.id, m.muted ? 'unmute' : 'mute', { channel: m.channel })}>
                          {m.muted ? t('action.unmute') : t('action.mute')}
                        </Button>
                        <Button type="button" variant="ghost" disabled={viewOnly} onClick={() => void act(r.id, 'kick', { channel: m.channel })}>
                          {t('action.kick')}
                        </Button>
                      </div>
                    ) : null}
                  </div>
                ))}
                {r.can_invite ? (
                  <div className="conf-invite">
                    <Field name={`invite-${r.id}`} label={t('label.invite_ext')} help={t('help.invite_ext')}>
                      <select value={inviteId[r.id] ?? ''} onChange={(e) => setInviteId({ ...inviteId, [r.id]: e.target.value })}>
                        <option value="">{t('prompt.none')}</option>
                        {extensions.map((x) => (
                          <option key={x.id} value={x.id}>
                            {x.number} {x.display_name}
                          </option>
                        ))}
                      </select>
                    </Field>
                    <Button variant="primary" type="button" disabled={viewOnly || !inviteId[r.id]} onClick={() => void act(r.id, 'invite', { extension_id: inviteId[r.id] })}>
                      {t('action.invite')}
                    </Button>
                  </div>
                ) : null}
              </section>
            ))
          )}
        </>
      ) : null}

      {edit !== undefined ? (
        <Modal title={edit ? t('modal.room_edit') : t('modal.room_add')} size="lg" onClose={() => setEdit(undefined)}>
          <form onSubmit={(e) => void saveRoom(e)} className="conf-form">
            <Fields>
              <Field name="name" label={t('label.name')} help={t('help.name')}>
                <input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required />
              </Field>
              <Field name="number" label={t('label.number')} help={t('help.number')}>
                <input value={form.number} onChange={(e) => setForm({ ...form, number: e.target.value })} required pattern="[0-9]{2,8}" />
              </Field>
              <Field name="user_pin" label={t('label.user_pin')} help={t('help.user_pin')}>
                <input value={form.user_pin} onChange={(e) => setForm({ ...form, user_pin: e.target.value })} />
              </Field>
              <Field name="admin_pin" label={t('label.admin_pin')} help={t('help.admin_pin')}>
                <input value={form.admin_pin} onChange={(e) => setForm({ ...form, admin_pin: e.target.value })} />
              </Field>
              <Field name="leader_wait" label={t('label.leader_wait')} help={t('help.leader_wait')}>
                <Toggle checked={form.leader_wait} onChange={(v) => setForm({ ...form, leader_wait: v })} />
              </Field>
              <Field name="end_when_leader_leaves" label={t('label.end_when_leader_leaves')} help={t('help.end_when_leader_leaves')}>
                <Toggle checked={form.end_when_leader_leaves} onChange={(v) => setForm({ ...form, end_when_leader_leaves: v })} />
              </Field>
              <Field name="mute_on_join" label={t('label.mute_on_join')} help={t('help.mute_on_join')}>
                <Toggle checked={form.mute_on_join} onChange={(v) => setForm({ ...form, mute_on_join: v })} />
              </Field>
              <Field name="quiet" label={t('label.quiet')} help={t('help.quiet')}>
                <Toggle checked={form.quiet} onChange={(v) => setForm({ ...form, quiet: v })} />
              </Field>
              <Field name="announce_join_leave" label={t('label.announce_join_leave')} help={t('help.announce_join_leave')}>
                <Toggle checked={form.announce_join_leave} onChange={(v) => setForm({ ...form, announce_join_leave: v })} />
              </Field>
              <Field name="announce_user_count" label={t('label.announce_user_count')} help={t('help.announce_user_count')}>
                <Toggle checked={form.announce_user_count} onChange={(v) => setForm({ ...form, announce_user_count: v })} />
              </Field>
              <Field name="drop_silence" label={t('label.drop_silence')} help={t('help.drop_silence')}>
                <Toggle checked={form.drop_silence} onChange={(v) => setForm({ ...form, drop_silence: v })} />
              </Field>
              <Field name="max_users" label={t('label.max_users')} help={t('help.max_users')}>
                <input type="number" min={0} max={50} value={form.max_users} onChange={(e) => setForm({ ...form, max_users: Number(e.target.value) })} />
              </Field>
              <Field name="moh" label={t('label.moh')} help={t('help.moh')}>
                <select value={form.moh_class_id} onChange={(e) => setForm({ ...form, moh_class_id: e.target.value })}>
                  <option value="">{t('moh.none')}</option>
                  {moh.map((m) => (
                    <option key={m.id} value={m.id}>{m.name}</option>
                  ))}
                </select>
              </Field>
              <Field name="join_prompt" label={t('label.join_prompt')} help={t('help.join_prompt')}>
                <select value={form.join_prompt_id} onChange={(e) => setForm({ ...form, join_prompt_id: e.target.value })}>
                  <option value="">{t('prompt.none')}</option>
                  {prompts.map((p) => (
                    <option key={p.id} value={p.id}>{p.name}</option>
                  ))}
                </select>
              </Field>
              <Field name="allow_menu" label={t('label.allow_menu')} help={t('help.allow_menu')}>
                <Toggle checked={form.allow_menu} onChange={(v) => setForm({ ...form, allow_menu: v })} />
              </Field>
              <Field name="record_mix" label={t('label.record_mix')} help={t('help.record_mix')}>
                <Toggle checked={form.record_mix} onChange={(v) => setForm({ ...form, record_mix: v })} />
              </Field>
              <Field name="window_enabled" label={t('label.window_enabled')} help={t('help.window_enabled')}>
                <Toggle checked={form.window_enabled} onChange={(v) => setForm({ ...form, window_enabled: v })} />
              </Field>
              {form.window_enabled ? (
                <Field name="window_timespec" label={t('label.window_timespec')} help={t('help.window_timespec')}>
                  <input value={form.window_timespec} onChange={(e) => setForm({ ...form, window_timespec: e.target.value })} placeholder="09:00-17:00,mon-fri,*,*" />
                </Field>
              ) : null}
              {form.window_enabled ? (
                <DestinationPicker
                  value={destClosed}
                  onChange={(v) => setForm({ ...form, dest_closed_type: v.type, dest_closed_id: v.id, dest_closed_arg: v.arg ?? null })}
                  categoryLabel={t('label.dest_closed')}
                  categoryHelp={t('help.dest_closed')}
                />
              ) : null}
              <Field name="enabled" label={t('label.enabled')} help={t('help.enabled')}>
                <Toggle checked={form.enabled} onChange={(v) => setForm({ ...form, enabled: v })} />
              </Field>
              <Field name="acl" label={t('label.acl')} help={t('help.acl')}>
                <div className="conf-acl">
                  {form.acl.length === 0 ? <p className="conf-acl__empty">{t('acl.empty')}</p> : null}
                  {form.acl.map((row) => {
                    const person = people.find((p) => p.id === row.user_id);
                    return (
                      <div key={row.user_id} className="conf-acl__row">
                        <strong>{person?.display_name || person?.username || row.user_id}</strong>
                        <Field name={`acl-manage-${row.user_id}`} label={t('label.acl_manage')} help={t('help.acl_manage')}>
                          <Toggle
                            checked={row.can_manage}
                            onChange={(v) => setForm({
                              ...form,
                              acl: form.acl.map((a) => (a.user_id === row.user_id ? { ...a, can_manage: v } : a)),
                            })}
                          />
                        </Field>
                        <Field name={`acl-invite-${row.user_id}`} label={t('label.acl_invite')} help={t('help.acl_invite')}>
                          <Toggle
                            checked={row.can_invite}
                            onChange={(v) => setForm({
                              ...form,
                              acl: form.acl.map((a) => (a.user_id === row.user_id ? { ...a, can_invite: v } : a)),
                            })}
                          />
                        </Field>
                        <Field name={`acl-listen-${row.user_id}`} label={t('label.acl_listen')} help={t('help.acl_listen')}>
                          <Toggle
                            checked={row.can_listen_mix}
                            onChange={(v) => setForm({
                              ...form,
                              acl: form.acl.map((a) => (a.user_id === row.user_id ? { ...a, can_listen_mix: v } : a)),
                            })}
                          />
                        </Field>
                        <Button
                          type="button"
                          variant="ghost"
                          disabled={viewOnly}
                          onClick={() => { if (!viewOnly) setForm({ ...form, acl: form.acl.filter((a) => a.user_id !== row.user_id) }); }}
                        >
                          {t('action.delete')}
                        </Button>
                      </div>
                    );
                  })}
                  <div className="conf-invite">
                    <Field name="acl_person" label={t('label.acl_person')} help={t('help.acl_person')}>
                      <select value={aclAdd} onChange={(e) => setAclAdd(e.target.value)}>
                        <option value="">{t('prompt.none')}</option>
                        {people.filter((p) => !form.acl.some((a) => a.user_id === p.id)).map((p) => (
                          <option key={p.id} value={p.id}>
                            {p.display_name || p.username}
                          </option>
                        ))}
                      </select>
                    </Field>
                    <Button
                      type="button"
                      disabled={viewOnly || !aclAdd}
                      onClick={() => {
                        setForm({
                          ...form,
                          acl: [...form.acl, { user_id: aclAdd, can_manage: true, can_invite: true, can_listen_mix: true }],
                        });
                        setAclAdd('');
                      }}
                    >
                      {t('action.add_person')}
                    </Button>
                  </div>
                </div>
              </Field>
            </Fields>
            <Button variant="primary" type="submit" disabled={viewOnly}>{t('action.save')}</Button>
          </form>
        </Modal>
      ) : null}

      {dirEdit !== undefined ? (
        <Modal title={dirEdit ? t('modal.dir_edit') : t('modal.dir_add')} onClose={() => setDirEdit(undefined)}>
          <form onSubmit={(e) => void saveDir(e)} className="conf-form">
            <Fields>
              <Field name="dir_name" label={t('label.dir_name')} help={t('help.dir_name')}>
                <input value={dirForm.name} onChange={(e) => setDirForm({ ...dirForm, name: e.target.value })} required />
              </Field>
              <Field name="dir_number" label={t('label.dir_number')} help={t('help.dir_number')}>
                <input value={dirForm.number} onChange={(e) => setDirForm({ ...dirForm, number: e.target.value })} required pattern="[0-9]{2,8}" />
              </Field>
              <Field name="dir_greeting" label={t('label.dir_greeting')} help={t('help.dir_greeting')}>
                <select value={dirForm.greeting_prompt_id} onChange={(e) => setDirForm({ ...dirForm, greeting_prompt_id: e.target.value })}>
                  <option value="">{t('prompt.none')}</option>
                  {prompts.map((p) => (
                    <option key={p.id} value={p.id}>{p.name}</option>
                  ))}
                </select>
              </Field>
              <Field name="dir_digits" label={t('label.dir_digits')} help={t('help.dir_digits')}>
                <input type="number" min={2} max={8} value={dirForm.digits} onChange={(e) => setDirForm({ ...dirForm, digits: Number(e.target.value) })} />
              </Field>
              <Field name="dir_enabled" label={t('label.enabled')} help={t('help.enabled')}>
                <Toggle checked={dirForm.enabled} onChange={(v) => setDirForm({ ...dirForm, enabled: v })} />
              </Field>
            </Fields>
            <DestinationPicker
              value={destInvalid}
              onChange={(v) => setDirForm({ ...dirForm, dest_invalid_type: v.type, dest_invalid_id: v.id, dest_invalid_arg: v.arg ?? null })}
              categoryLabel={t('label.dest_invalid')}
              categoryHelp={t('help.dest_invalid')}
            />
            <Button variant="primary" type="submit" disabled={viewOnly}>{t('action.save')}</Button>
          </form>
        </Modal>
      ) : null}
    </Page>
  );
}
