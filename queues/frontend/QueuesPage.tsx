import { useEffect, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { notifyApplyStateChanged } from '@captaincore/HeaderSyncApply';
import { useT } from '@captaincore/i18n';
import {
  Alert,
  Badge,
  Button,
  CellTitle,
  Confirm,
  EmptyState,
  Page,
  Table,
  useToast,
  usePageLoading,
} from '@captaincore/ui';
import { QueueAgents } from './QueueAgents';
import { QueueSettingsForm } from './QueueSettingsForm';
import {
  EMPTY,
  errText,
  formFromRow,
  goQueue,
  occupiedSupervisorIds,
  parseQueuePath,
  parseSupervisorSeats,
  settingsPayload,
  type ExtOpt,
  type FormState,
  type Named,
  type Opt,
  type Queue,
  type SupervisorSeats,
} from './queueForm';
import './queues.css';

export const routePath = '/queues';

function queueSaveError(
  data: Record<string, unknown>,
  t: (key: string, vars?: Record<string, string | number>) => string,
  seats?: SupervisorSeats | null,
): string {
  const fields = data.fields;
  if (fields && typeof fields === 'object' && !Array.isArray(fields)) {
    const members = (fields as Record<string, unknown>).members;
    if (Array.isArray(members) && members.includes('supervisor_cap')) {
      const fromErr = parseSupervisorSeats(data);
      return t('error.supervisor_cap', {
        used: fromErr?.used ?? seats?.used ?? '—',
        max: fromErr?.max ?? seats?.max ?? '—',
      });
    }
  }
  return errText(data, t('save_failed'));
}

function currentPath(): string {
  return window.location.pathname.replace(/\/+$/, '') || '/queues';
}

export function QueuesPage() {
  const t = useT('queues');
  const toast = useToast();
  const [loading, finishLoading] = usePageLoading();
  const [path, setPath] = useState(currentPath);
  const [rows, setRows] = useState<Queue[]>([]);
  const [strategies, setStrategies] = useState<Opt[]>([]);
  const [emptyModes, setEmptyModes] = useState<Opt[]>([]);
  const [recordingModes, setRecordingModes] = useState<Opt[]>([]);
  const [autopauseModes, setAutopauseModes] = useState<Opt[]>([]);
  const [holdAnnounce, setHoldAnnounce] = useState<Opt[]>([]);
  const [positionAnnounce, setPositionAnnounce] = useState<Opt[]>([]);
  const [extensions, setExtensions] = useState<ExtOpt[]>([]);
  const [moh, setMoh] = useState<Named[]>([]);
  const [prompts, setPrompts] = useState<Named[]>([]);
  const [seats, setSeats] = useState<SupervisorSeats | null>(null);
  const [error, setError] = useState('');
  const [form, setForm] = useState<FormState>(EMPTY);
  const [tab, setTab] = useState('general');
  const [busy, setBusy] = useState(false);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const [createdNotice, setCreatedNotice] = useState(false);
  const view = parseQueuePath(path);

  useEffect(() => {
    function onPop(): void {
      setPath(currentPath());
    }
    window.addEventListener('popstate', onPop);
    return () => window.removeEventListener('popstate', onPop);
  }, []);

  async function load() {
    const res = await api('GET', '/api/v1/queues');
    if (!res.ok) throw new Error(errText(res.data, 'load_failed'));
    setRows(Array.isArray(res.data.queues) ? (res.data.queues as Queue[]) : []);
    setStrategies(Array.isArray(res.data.strategies) ? (res.data.strategies as Opt[]) : []);
    setEmptyModes(Array.isArray(res.data.empty_modes) ? (res.data.empty_modes as Opt[]) : []);
    setRecordingModes(Array.isArray(res.data.recording_modes) ? (res.data.recording_modes as Opt[]) : []);
    setAutopauseModes(Array.isArray(res.data.autopause_modes) ? (res.data.autopause_modes as Opt[]) : []);
    setHoldAnnounce(Array.isArray(res.data.hold_announce) ? (res.data.hold_announce as Opt[]) : []);
    setPositionAnnounce(Array.isArray(res.data.position_announce) ? (res.data.position_announce as Opt[]) : []);
    setExtensions(Array.isArray(res.data.extensions) ? (res.data.extensions as ExtOpt[]) : []);
    setMoh(Array.isArray(res.data.moh_classes) ? (res.data.moh_classes as Named[]) : []);
    setPrompts(Array.isArray(res.data.prompts) ? (res.data.prompts as Named[]) : []);
    setSeats(parseSupervisorSeats(res.data));
  }

  useEffect(() => {
    load()
      .catch((e: unknown) => setError(e instanceof Error ? e.message : 'load_failed'))
      .finally(() => finishLoading());
  }, [finishLoading]);

  const viewId = view.kind === 'settings' || view.kind === 'agents' ? view.id : view.kind;
  useEffect(() => {
    setError('');
    setConfirmDelete(false);
    if (view.kind === 'new') {
      setForm(EMPTY);
      setTab('general');
      return;
    }
    if (view.kind === 'settings' || view.kind === 'agents') {
      const row = rows.find((item) => item.id === view.id);
      if (row) {
        setForm(formFromRow(row));
      }
    }
  }, [view.kind, viewId, rows]);

  function backToList() {
    setCreatedNotice(false);
    goQueue('/queues');
  }

  async function saveSettings(event: FormEvent) {
    event.preventDefault();
    setBusy(true);
    setError('');
    try {
      const creating = view.kind === 'new';
      const res = creating
        ? await api('POST', '/api/v1/queues', settingsPayload(form))
        : view.kind === 'settings'
          ? await api('PATCH', `/api/v1/queues/${view.id}`, settingsPayload(form))
          : null;
      if (!res) {
        return;
      }
      if (!res.ok) throw new Error(queueSaveError(res.data, t, seats));
      notifyApplyStateChanged();
      const queue = res.data.queue as Queue;
      await load();
      if (creating) {
        toast.success(t('created'));
        setCreatedNotice(true);
        goQueue(`/queues/${queue.id}/agents`);
      } else {
        toast.success(t('saved'));
      }
    } catch (err) {
      setError(err instanceof Error ? err.message : 'save_failed');
    } finally {
      setBusy(false);
    }
  }

  async function saveAgents(event: FormEvent) {
    event.preventDefault();
    if (view.kind !== 'agents') return;
    setBusy(true);
    setError('');
    try {
      const res = await api('PATCH', `/api/v1/queues/${view.id}`, { members: form.members });
      if (!res.ok) throw new Error(queueSaveError(res.data, t, seats));
      notifyApplyStateChanged();
      toast.success(t('saved.agents'));
      setCreatedNotice(false);
      await load();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'save_failed');
    } finally {
      setBusy(false);
    }
  }

  async function remove() {
    if (view.kind !== 'settings') return;
    setBusy(true);
    try {
      const res = await api('DELETE', `/api/v1/queues/${view.id}`);
      if (!res.ok) throw new Error(errText(res.data, 'delete_failed'));
      notifyApplyStateChanged();
      toast.success(t('deleted'));
      setConfirmDelete(false);
      goQueue('/queues');
      await load();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'delete_failed');
    } finally {
      setBusy(false);
      setConfirmDelete(false);
    }
  }

  const activeId = view.kind === 'settings' || view.kind === 'agents' ? view.id : null;
  const activeQueue = activeId ? rows.find((row) => row.id === activeId) : undefined;
  const missingQueue = Boolean(activeId) && !loading && rows.length > 0 && !activeQueue;

  if (view.kind === 'new' || view.kind === 'settings') {
    return (
      <Page
        className="queues-page"
        title={view.kind === 'new' ? t('action.new') : form.name || t('action.settings')}
        lede={view.kind === 'new' ? t('create.hint') : t('edit.hint')}
        loading={loading}
        actions={
          <div className="queue-page-actions">
            <Button type="button" viewOk onClick={backToList}>{t('action.back')}</Button>
            {view.kind === 'settings' ? (
              <Button type="button" onClick={() => goQueue(`/queues/${view.id}/agents`)}>{t('action.agents')}</Button>
            ) : null}
          </div>
        }
      >
        {error ? <Alert tone="danger">{error}</Alert> : null}
        {missingQueue ? <Alert tone="danger">{t('load_failed')}</Alert> : (
          <QueueSettingsForm
            form={form}
            setForm={setForm}
            tab={tab}
            setTab={setTab}
            creating={view.kind === 'new'}
            busy={busy}
            strategies={strategies}
            emptyModes={emptyModes}
            recordingModes={recordingModes}
            autopauseModes={autopauseModes}
            holdAnnounce={holdAnnounce}
            positionAnnounce={positionAnnounce}
            moh={moh}
            prompts={prompts}
            onSubmit={(event) => void saveSettings(event)}
            onDelete={view.kind === 'settings' ? () => setConfirmDelete(true) : undefined}
            onCancel={backToList}
          />
        )}
        {confirmDelete && view.kind === 'settings' ? (
          <Confirm
            title={t('confirm.delete.title')}
            body={t('confirm.delete.body', { name: form.name || form.number })}
            confirmLabel={t('action.delete')}
            danger
            onCancel={() => setConfirmDelete(false)}
            onConfirm={() => void remove()}
          />
        ) : null}
      </Page>
    );
  }

  if (view.kind === 'agents') {
    return (
      <Page
        className="queues-page queue-agents-page"
        title={t('agents.title', { name: form.name || activeQueue?.name || t('page.title') })}
        lede={t('agents.lede')}
        loading={loading}
        actions={
          <div className="queue-page-actions">
            <Button type="button" viewOk onClick={backToList}>{t('action.back')}</Button>
            <Button type="button" onClick={() => goQueue(`/queues/${view.id}`)}>{t('action.settings')}</Button>
          </div>
        }
      >
        {createdNotice ? <Alert tone="success">{t('created.body', { name: form.name, number: form.number })}</Alert> : null}
        {error ? <Alert tone="danger">{error}</Alert> : null}
        {missingQueue ? <Alert tone="danger">{t('load_failed')}</Alert> : (
          <form className="queue-form" onSubmit={(event) => void saveAgents(event)}>
            <QueueAgents
              extensions={extensions}
              members={form.members}
              seats={seats}
              occupiedIds={occupiedSupervisorIds(rows, view.id, form.members)}
              onChange={(members) => setForm({ ...form, members })}
            />
            <div className="queue-agents-savebar">
              <Button type="submit" variant="primary" disabled={busy}>{t('action.save_agents')}</Button>
              <Button type="button" viewOk onClick={backToList}>{t('action.done')}</Button>
            </div>
          </form>
        )}
      </Page>
    );
  }

  return (
    <Page
      className="queues-page"
      title={t('page.title')}
      lede={t('page.lede')}
      loading={loading}
      actions={<Button variant="primary" onClick={() => goQueue('/queues/new')}>{t('action.new')}</Button>}
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {seats && seats.max > 0 && seats.used >= seats.max ? (
        <Alert tone="warning">
          <strong>{t('seats.full.title', { used: seats.used, max: seats.max })}</strong>
          <p>{t('seats.full.body', { used: seats.used, max: seats.max })}</p>
          <p>{t('seats.full.next')}</p>
        </Alert>
      ) : null}
      {rows.length === 0 ? (
        <EmptyState title={t('empty.title')}>{t('empty.body')}</EmptyState>
      ) : (
        <Table
          columns={[
            { key: 'number', header: t('col.number'), className: 'queue-col-num' },
            { key: 'name', header: t('col.name') },
            { key: 'strategy', header: t('col.strategy') },
            { key: 'members', header: t('col.members'), className: 'queue-col-count' },
            { key: 'enabled', header: t('col.enabled'), className: 'queue-col-status' },
            { key: 'actions', header: t('col.actions'), className: 'queue-col-actions' },
          ]}
          rows={rows.map((row) => ({
            key: row.id,
            number: (
              <button type="button" className="queue-link" onClick={() => goQueue(`/queues/${row.id}`)}>
                <CellTitle>{row.number}</CellTitle>
              </button>
            ),
            name: row.name,
            strategy: strategies.find((s) => s.id === row.strategy)?.label ?? row.strategy,
            members: (
              <button type="button" className="queue-link" onClick={() => goQueue(`/queues/${row.id}/agents`)}>
                {t('action.agents.n', { count: String(row.members?.length ?? 0) })}
              </button>
            ),
            enabled: row.enabled ? <Badge tone="ok">{t('status.on')}</Badge> : <Badge>{t('status.off')}</Badge>,
            actions: (
              <div className="queue-row-actions">
                <Button type="button" variant="ghost" onClick={() => goQueue(`/queues/${row.id}`)}>{t('action.settings')}</Button>
                <Button type="button" variant="ghost" onClick={() => goQueue(`/queues/${row.id}/agents`)}>{t('action.agents')}</Button>
              </div>
            ),
          }))}
        />
      )}
    </Page>
  );
}
