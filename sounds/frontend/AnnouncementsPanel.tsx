import { useEffect, useState, type FormEvent } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { notifyApplyStateChanged } from '@captaincore/HeaderSyncApply';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  Badge,
  Button,
  CellSub,
  CellTitle,
  Confirm,
  DestinationPicker,
  EmptyState,
  Field,
  Fields,
  Modal,
  Table,
  Toggle,
  useToast,
  type DestinationValue,
} from '@captaincore/ui';
import './announcements.css';

type PromptOpt = { id: string; name: string; status: string };
type Announcement = {
  id: string;
  name: string;
  prompt_id: string;
  prompt_name?: string;
  destination_type: string;
  destination_id: string | null;
  destination_arg: string | null;
  destination_label?: string;
  allow_skip: boolean;
  return_to_ivr: boolean;
  no_answer: boolean;
  enabled: boolean;
};

type Props = {
  onAddPrompt?: () => void;
  reloadToken?: number;
};

export function AnnouncementsPanel({ onAddPrompt, reloadToken = 0 }: Props) {
  const t = useT('sounds');
  const toast = useToast();
  const [rows, setRows] = useState<Announcement[]>([]);
  const [prompts, setPrompts] = useState<PromptOpt[]>([]);
  const [error, setError] = useState('');
  const [edit, setEdit] = useState<Announcement | null | undefined>(undefined);
  const [confirmDelete, setConfirmDelete] = useState<Announcement | null>(null);
  const [form, setForm] = useState({
    name: '',
    prompt_id: '',
    allow_skip: false,
    return_to_ivr: false,
    no_answer: false,
    enabled: true,
    destination_type: 'hangup',
    destination_id: null as string | null,
    destination_arg: null as string | null,
  });

  async function reload(): Promise<void> {
    const res = await api('GET', '/api/v1/announcements');
    if (!res.ok) {
      throw new Error(String(res.data.error ?? 'load_failed'));
    }
    setRows(Array.isArray(res.data.announcements) ? (res.data.announcements as Announcement[]) : []);
    setPrompts(Array.isArray(res.data.prompts) ? (res.data.prompts as PromptOpt[]) : []);
  }

  useEffect(() => {
    reload().catch((e: Error) => setError(e.message));
  }, [reloadToken]);

  function openCreate(): void {
    setEdit(null);
    setForm({
      name: '',
      prompt_id: prompts[0]?.id ?? '',
      allow_skip: false,
      return_to_ivr: false,
      no_answer: false,
      enabled: true,
      destination_type: 'hangup',
      destination_id: null,
      destination_arg: null,
    });
  }

  function openEdit(row: Announcement): void {
    setEdit(row);
    setForm({
      name: row.name,
      prompt_id: row.prompt_id,
      allow_skip: row.allow_skip,
      return_to_ivr: row.return_to_ivr,
      no_answer: row.no_answer,
      enabled: row.enabled,
      destination_type: row.destination_type,
      destination_id: row.destination_id,
      destination_arg: row.destination_arg,
    });
  }

  async function save(e: FormEvent): Promise<void> {
    e.preventDefault();
    setError('');
    try {
      if (edit) {
        const res = await api('PATCH', `/api/v1/announcements/${edit.id}`, form);
        if (!res.ok) throw new Error(formatApiError(res.data, 'save_failed'));
        toast.success(t('toast.announcement_updated'));
      } else {
        const res = await api('POST', '/api/v1/announcements', form);
        if (!res.ok) throw new Error(formatApiError(res.data, 'save_failed'));
        toast.success(t('toast.announcement_created'));
      }
      notifyApplyStateChanged();
      setEdit(undefined);
      await reload();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'save_failed');
    }
  }

  async function removeConfirmed(): Promise<void> {
    const row = confirmDelete;
    if (!row) return;
    setConfirmDelete(null);
    setError('');
    try {
      const res = await api('DELETE', `/api/v1/announcements/${row.id}`);
      if (!res.ok) throw new Error(formatApiError(res.data, 'delete_failed'));
      toast.success(t('toast.deleted'));
      notifyApplyStateChanged();
      await reload();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'delete_failed');
    }
  }

  const dest: DestinationValue = {
    type: form.destination_type,
    id: form.destination_id,
    arg: form.destination_arg,
  };

  return (
    <div className="sounds-panel">
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <div className="ann-toolbar">
        {prompts.length === 0 ? (
          <Button type="button" variant="primary" onClick={() => onAddPrompt?.()}>
            {t('action.add_prompt')}
          </Button>
        ) : (
          <Button type="button" variant="primary" onClick={openCreate}>
            {t('action.add_announcement')}
          </Button>
        )}
      </div>
      {prompts.length === 0 ? (
        <EmptyState title={t('page.add_prompt_first')}>{t('body.announcements_need_a_ready_prompt')}</EmptyState>
      ) : rows.length === 0 ? (
        <EmptyState title={t('page.announcements_empty')}>{t('body.create_a_play_then_route_profile_for_inbound_and')}</EmptyState>
      ) : (
        <Table
          columns={[
            { key: 'name', header: t('label.name') },
            { key: 'prompt', header: t('label.prompt') },
            { key: 'dest', header: t('header.then') },
            { key: 'flags', header: t('header.options') },
            { key: 'actions', header: '' },
          ]}
          rows={rows.map((r) => ({
            key: r.id,
            name: (
              <>
                <CellTitle>{r.name}</CellTitle>
                {!r.enabled ? <CellSub>{t('badge.disabled')}</CellSub> : null}
              </>
            ),
            prompt: r.prompt_name ?? r.prompt_id,
            dest: r.destination_label ?? r.destination_type,
            flags: (
              <span className="ann-flags">
                {r.allow_skip ? <Badge>{t('text.skip')}</Badge> : null}
                {r.return_to_ivr ? <Badge>{t('text.return_ivr')}</Badge> : null}
                {r.no_answer ? <Badge>{t('text.no_answer')}</Badge> : null}
              </span>
            ),
            actions: (
              <div className="ax-row-actions">
                <Button type="button" variant="ghost" onClick={() => openEdit(r)}>
                  {t('action.edit')}
                </Button>
                <Button type="button" variant="danger" onClick={() => setConfirmDelete(r)}>
                  {t('action.delete')}
                </Button>
              </div>
            ),
          }))}
        />
      )}

      {edit !== undefined ? (
        <Modal
          title={edit ? t('page.edit_announcement') : t('action.add_announcement')}
          hint={t('hint.add_announcement')}
          onClose={() => setEdit(undefined)}
        >
          <form onSubmit={(e) => void save(e)}>
            <Fields>
              <Field name="name" label={t('label.name')} help={t('help.announcement_name')}>
                <input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required />
              </Field>
              <Field name="prompt_id" label={t('label.prompt')} help={t('help.announcement_prompt')}>
                <select
                  value={form.prompt_id}
                  onChange={(e) => setForm({ ...form, prompt_id: e.target.value })}
                  required
                >
                  <option value="">{t('option.select_prompt')}</option>
                  {prompts.map((p) => (
                    <option key={p.id} value={p.id}>
                      {p.name}
                    </option>
                  ))}
                </select>
              </Field>
              <Field name="destination" label={t('label.after_playback')} help={t('help.announcement_after_playback')}>
                <DestinationPicker
                  value={dest}
                  onChange={(v) =>
                    setForm({
                      ...form,
                      destination_type: v.type,
                      destination_id: v.id,
                      destination_arg: v.arg,
                    })
                  }
                  categoryHelp={t('help.destination_category')}
                  targetHelp={t('help.destination_target')}
                />
              </Field>
              <Field name="allow_skip" label={t('label.allow_skip_any_key')} help={t('help.announcement_allow_skip')}>
                <Toggle checked={form.allow_skip} onChange={(v) => setForm({ ...form, allow_skip: v })} />
              </Field>
              <Field name="return_to_ivr" label={t('label.return_to_ivr_when_set')} help={t('help.announcement_return_to_ivr')}>
                <Toggle checked={form.return_to_ivr} onChange={(v) => setForm({ ...form, return_to_ivr: v })} />
              </Field>
              <Field name="no_answer" label={t('label.do_not_answer')} help={t('help.announcement_no_answer')}>
                <Toggle checked={form.no_answer} onChange={(v) => setForm({ ...form, no_answer: v })} />
              </Field>
              <Field name="enabled" label={t('label.enabled')} help={t('help.announcement_enabled')}>
                <Toggle checked={form.enabled} onChange={(v) => setForm({ ...form, enabled: v })} />
              </Field>
            </Fields>
            <div className="ax-form-foot">
              <Button type="button" variant="ghost" onClick={() => setEdit(undefined)}>
                {t('action.cancel')}
              </Button>
              <Button variant="primary" type="submit">{t('action.save_announcement')}</Button>
            </div>
          </form>
        </Modal>
      ) : null}

      {confirmDelete ? (
        <Confirm
          title={t('confirm.delete_announcement_title')}
          body={t('confirm.delete_announcement_body', { name: confirmDelete.name })}
          confirmLabel={t('action.delete')}
          danger
          onCancel={() => setConfirmDelete(null)}
          onConfirm={() => void removeConfirmed()}
        />
      ) : null}
    </div>
  );
}
