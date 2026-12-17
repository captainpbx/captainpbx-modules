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
  EmptyState,
  Field,
  Fields,
  Modal,
  PromptPicker,
  Table,
  Toggle,
  useToast,
} from '@captaincore/ui';
import './answergreetings.css';

type Team = { id: string; name: string };
type Greeting = {
  id: string;
  name: string;
  enabled: boolean;
  sort_order: number;
  prompt_id: string;
  prompt_name?: string;
  on_outside: boolean;
  on_internal: boolean;
  audience: string;
  team_ids: string[];
  pause_ms: number;
};

type Props = {
  reloadToken?: number;
};

const emptyForm = {
  name: '',
  enabled: true,
  prompt_id: '',
  on_outside: true,
  on_internal: false,
  audience: 'all',
  team_ids: [] as string[],
  pause_ms: 500,
};

export function AnswerGreetingsPanel({ reloadToken = 0 }: Props) {
  const t = useT('sounds');
  const toast = useToast();
  const [rows, setRows] = useState<Greeting[]>([]);
  const [teams, setTeams] = useState<Team[]>([]);
  const [error, setError] = useState('');
  const [edit, setEdit] = useState<Greeting | null | undefined>(undefined);
  const [confirmDelete, setConfirmDelete] = useState<Greeting | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [createToken, setCreateToken] = useState(0);
  const [ttsSeed, setTtsSeed] = useState('');

  async function reload(): Promise<void> {
    const res = await api('GET', '/api/v1/answer-greetings');
    if (!res.ok) {
      throw new Error(formatApiError(res.data, t('error.load')));
    }
    setRows(Array.isArray(res.data.greetings) ? (res.data.greetings as Greeting[]) : []);
    setTeams(Array.isArray(res.data.teams) ? (res.data.teams as Team[]) : []);
  }

  useEffect(() => {
    reload().catch((e: Error) => setError(e.message));
  }, [reloadToken]);

  function openCreate(seed?: { name?: string; tts?: string }): void {
    setEdit(null);
    setForm({ ...emptyForm, name: seed?.name ?? '' });
    setTtsSeed(seed?.tts ?? '');
    setCreateToken((n) => n + 1);
  }

  function openEdit(row: Greeting): void {
    setEdit(row);
    setTtsSeed('');
    setForm({
      name: row.name,
      enabled: row.enabled,
      prompt_id: row.prompt_id,
      on_outside: row.on_outside,
      on_internal: row.on_internal,
      audience: row.audience === 'teams' ? 'teams' : 'all',
      team_ids: row.team_ids ?? [],
      pause_ms: row.pause_ms,
    });
  }

  async function save(e: FormEvent): Promise<void> {
    e.preventDefault();
    setError('');
    try {
      const body = { ...form };
      if (edit) {
        const res = await api('PATCH', `/api/v1/answer-greetings/${edit.id}`, body);
        if (!res.ok) throw new Error(formatApiError(res.data, t('error.save')));
        toast.success(t('toast.greeting_updated'));
      } else {
        const res = await api('POST', '/api/v1/answer-greetings', body);
        if (!res.ok) throw new Error(formatApiError(res.data, t('error.save')));
        toast.success(t('toast.greeting_created'));
      }
      notifyApplyStateChanged();
      setEdit(undefined);
      await reload();
    } catch (err) {
      setError(err instanceof Error ? err.message : t('error.save'));
    }
  }

  async function removeConfirmed(): Promise<void> {
    const row = confirmDelete;
    if (!row) return;
    setConfirmDelete(null);
    setError('');
    try {
      const res = await api('DELETE', `/api/v1/answer-greetings/${row.id}`);
      if (!res.ok) throw new Error(formatApiError(res.data, t('error.delete')));
      toast.success(t('toast.deleted'));
      notifyApplyStateChanged();
      await reload();
    } catch (err) {
      setError(err instanceof Error ? err.message : t('error.delete'));
    }
  }

  async function setEnabled(row: Greeting, enabled: boolean): Promise<void> {
    const res = await api('PATCH', `/api/v1/answer-greetings/${row.id}`, { enabled });
    if (!res.ok) {
      setError(formatApiError(res.data, t('error.save')));
      return;
    }
    notifyApplyStateChanged();
    await reload();
  }

  async function move(index: number, dir: -1 | 1): Promise<void> {
    const next = [...rows];
    const j = index + dir;
    if (j < 0 || j >= next.length) return;
    const tmp = next[index];
    next[index] = next[j];
    next[j] = tmp;
    const res = await api('PUT', '/api/v1/answer-greetings/order', { ids: next.map((r) => r.id) });
    if (!res.ok) {
      setError(formatApiError(res.data, t('error.save')));
      return;
    }
    notifyApplyStateChanged();
    await reload();
  }

  function whoLabel(row: Greeting): string {
    if (row.audience !== 'teams') {
      return t('greeting.who_everyone');
    }
    const names = row.team_ids
      .map((id) => teams.find((tm) => tm.id === id)?.name ?? id)
      .filter(Boolean);
    return names.join(', ') || t('greeting.who_teams');
  }

  return (
    <div className="sounds-panel">
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <div className="ag-toolbar">
        <Button type="button" variant="ghost" onClick={() => openCreate({ name: t('greeting.template_name'), tts: t('greeting.template_tts') })}>
          {t('action.recording_notice')}
        </Button>
        <Button type="button" variant="primary" onClick={() => openCreate()}>
          {t('action.add_greeting')}
        </Button>
      </div>
      {rows.length === 0 ? (
        <EmptyState title={t('page.greetings_empty')}>{t('body.greetings_empty')}</EmptyState>
      ) : (
        <Table
          columns={[
            { key: 'order', header: '' },
            { key: 'name', header: t('label.name') },
            { key: 'prompt', header: t('label.message') },
            { key: 'plays', header: t('label.plays_on') },
            { key: 'who', header: t('label.who') },
            { key: 'enabled', header: t('label.enabled') },
            { key: 'actions', header: '' },
          ]}
          rows={rows.map((r, i) => ({
            key: r.id,
            order: (
              <div className="ag-order">
                <Button type="button" variant="ghost" disabled={i === 0} onClick={() => void move(i, -1)}>
                  ↑
                </Button>
                <Button type="button" variant="ghost" disabled={i === rows.length - 1} onClick={() => void move(i, 1)}>
                  ↓
                </Button>
              </div>
            ),
            name: (
              <>
                <CellTitle>{r.name}</CellTitle>
                {!r.enabled ? <CellSub>{t('badge.disabled')}</CellSub> : null}
              </>
            ),
            prompt: r.prompt_name ?? r.prompt_id,
            plays: (
              <span className="ag-flags">
                {r.on_outside ? <Badge>{t('greeting.outside')}</Badge> : null}
                {r.on_internal ? <Badge>{t('greeting.desks')}</Badge> : null}
              </span>
            ),
            who: whoLabel(r),
            enabled: <Toggle checked={r.enabled} onChange={(v) => void setEnabled(r, v)} />,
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
      <div className="ag-info">
        <Alert>{t('body.greeting_info')}</Alert>
      </div>

      {edit !== undefined ? (
        <Modal
          title={edit ? t('page.edit_greeting') : t('action.add_greeting')}
          hint={t('hint.add_greeting')}
          onClose={() => setEdit(undefined)}
        >
          <form onSubmit={(e) => void save(e)}>
            <Fields>
              <Field name="name" label={t('label.name')} help={t('help.greeting_name')}>
                <input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required />
              </Field>
              <Field name="enabled" label={t('label.enabled')} help={t('help.greeting_enabled')}>
                <Toggle checked={form.enabled} onChange={(v) => setForm({ ...form, enabled: v })} />
              </Field>
              <PromptPicker
                value={form.prompt_id}
                onChange={(id) => setForm({ ...form, prompt_id: id })}
                initialTtsText={ttsSeed}
                openCreateToken={edit ? 0 : createToken}
                label={t('label.message')}
                help={t('help.greeting_message')}
                createLabel={t('action.create_prompt')}
                emptyLabel={t('option.select_prompt')}
                unavailableHint={t('body.tts_unavailable')}
              />
              <Field name="plays_on" label={t('label.plays_on')} help={t('help.greeting_plays_on')}>
                <div className="ag-choice-stack">
                  <div className="ag-choice-row">
                    <span>{t('greeting.outside_calls')}</span>
                    <Toggle
                      checked={form.on_outside}
                      onChange={(v) => setForm({ ...form, on_outside: v })}
                      onLabel={t('toggle.on')}
                      offLabel={t('toggle.off')}
                    />
                  </div>
                  <div className="ag-choice-row">
                    <span>{t('greeting.desk_calls')}</span>
                    <Toggle
                      checked={form.on_internal}
                      onChange={(v) => setForm({ ...form, on_internal: v })}
                      onLabel={t('toggle.on')}
                      offLabel={t('toggle.off')}
                    />
                  </div>
                </div>
              </Field>
              <Field name="who" label={t('label.who')} help={t('help.greeting_who')}>
                <Toggle
                  checked={form.audience === 'all'}
                  onChange={(all) => setForm({ ...form, audience: all ? 'all' : 'teams' })}
                  choice
                  onLabel={t('greeting.who_everyone')}
                  offLabel={t('greeting.who_teams')}
                />
                {form.audience === 'teams' ? (
                  <div className="ag-team-list">
                    <p className="ax-help-text">{t('help.greeting_who_teams')}</p>
                    {teams.map((tm) => {
                      const on = form.team_ids.includes(tm.id);
                      return (
                        <label key={tm.id} className="ax-check">
                          <input
                            type="checkbox"
                            checked={on}
                            onChange={(e) => {
                              const next = e.target.checked
                                ? [...form.team_ids, tm.id]
                                : form.team_ids.filter((id) => id !== tm.id);
                              setForm({ ...form, team_ids: next });
                            }}
                          />
                          <span>{tm.name}</span>
                        </label>
                      );
                    })}
                  </div>
                ) : (
                  <p className="ax-help-text ag-who-hint">{t('help.greeting_who_all')}</p>
                )}
              </Field>
              <details className="ag-advanced">
                <summary>{t('label.advanced')}</summary>
                <Field name="pause_ms" label={t('label.pause_ms')} help={t('help.greeting_pause')}>
                  <input
                    type="number"
                    min={0}
                    max={3000}
                    value={form.pause_ms}
                    onChange={(e) => setForm({ ...form, pause_ms: Number(e.target.value) })}
                  />
                </Field>
              </details>
            </Fields>
            <div className="ax-form-foot">
              <Button type="button" variant="ghost" onClick={() => setEdit(undefined)}>
                {t('action.cancel')}
              </Button>
              <Button variant="primary" type="submit">{t('action.save_greeting')}</Button>
            </div>
          </form>
        </Modal>
      ) : null}

      {confirmDelete ? (
        <Confirm
          title={t('confirm.delete_greeting_title')}
          body={t('confirm.delete_greeting_body', { name: confirmDelete.name })}
          confirmLabel={t('action.delete')}
          danger
          onCancel={() => setConfirmDelete(null)}
          onConfirm={() => void removeConfirmed()}
        />
      ) : null}
    </div>
  );
}
