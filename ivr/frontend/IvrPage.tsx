import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { api } from '@captaincore/api';
import { notifyApplyStateChanged } from '@captaincore/HeaderSyncApply';
import { useT } from '@captaincore/i18n';
import { askFirst, Alert, Button, CellSub, DataTable, EmptyState, Field, Fields, Modal, Page, useToast, usePageLoading, useViewOnly } from '@captaincore/ui';
import { IvrBuilder, type IvrGraph } from './IvrBuilder';
import { IvrFormEditor } from './IvrFormEditor';
import type { IvrEditorMode } from './ivrFormModel';
import { formToGraph, graphToForm } from './ivrFormModel';
import { findCircle } from './stepRules';
import './ivr.css';

type FlowRow = {
  id: string;
  name: string;
  description: string;
  enabled: boolean;
  has_published: boolean;
  dirty: boolean;
  published_at: string | null;
  draft_updated_at: string | null;
};

type FlowDetail = FlowRow & {
  entry_node_id: string | null;
  record: string;
  graph: IvrGraph;
};

export const routePath = '/ivr';

/** Two drafts with the same steps and paths give the same text. */
function graphKey(graph: IvrGraph): string {
  return JSON.stringify([
    graph.entry_node_id,
    graph.nodes.map((n) => [n.id, n.kind, n.label, Object.entries(n.config).sort(), Math.round(n.canvas_x), Math.round(n.canvas_y)]).sort(),
    graph.edges.map((e) => [e.from_node_id, e.match_key || 'next', e.to_node_id]).sort(),
  ]);
}

export function IvrPage() {
  const t = useT('ivr');
  const toast = useToast();
  const viewOnly = useViewOnly();
  const [rows, setRows] = useState<FlowRow[]>([]);
  const [error, setError] = useState('');
  const [creating, setCreating] = useState(false);
  const [name, setName] = useState('');
  const [template, setTemplate] = useState('classic_menu');
  const [editing, setEditing] = useState<FlowDetail | null>(null);
  const [graph, setGraph] = useState<IvrGraph | null>(null);
  /** The steps and paths as last loaded or saved. */
  const [savedKey, setSavedKey] = useState('');
  const [busy, setBusy] = useState(false);
  const [editorMode, setEditorMode] = useState<IvrEditorMode>('canvas');

  const [loading, finishLoading] = usePageLoading();

  async function reload(): Promise<void> {
    try {
    const res = await api('GET', '/api/v1/ivr/flows');
    if (!res.ok) {
      setError(t('error.load'));
      return;
    }
    setRows(Array.isArray(res.data.flows) ? (res.data.flows as FlowRow[]) : []);
    setError('');
    } finally {
      finishLoading();
    }
  }

  useEffect(() => {
    void reload();
    void api('GET', '/api/v1/auth/preferences').then((res) => {
      if (!res.ok || !res.data.preferences || typeof res.data.preferences !== 'object') {
        return;
      }
      const mode = (res.data.preferences as { ivr_editor_mode?: string }).ivr_editor_mode;
      if (mode === 'form' || mode === 'canvas') {
        setEditorMode(mode);
      }
    });
  }, []);

  async function setMode(mode: IvrEditorMode): Promise<void> {
    if (graph) {
      // Round-trip through form model so Form and Canvas share the same skeleton fields.
      const next = formToGraph(graphToForm(graph), graph);
      if (graphKey(graph) === savedKey) {
        setSavedKey(graphKey(next));
      }
      setGraph(next);
    }
    setEditorMode(mode);
    void api('PUT', '/api/v1/auth/preferences', { ivr_editor_mode: mode });
  }

  async function openEditor(id: string): Promise<void> {
    const res = await api('GET', `/api/v1/ivr/flows/${id}`);
    if (!res.ok) {
      setError(t('error.open'));
      return;
    }
    const flow = res.data.flow as FlowDetail;
    setEditing(flow);
    setGraph(flow.graph);
    setSavedKey(graphKey(flow.graph));
  }

  async function create(event: FormEvent): Promise<void> {
    event.preventDefault();
    setBusy(true);
    const res = await api('POST', '/api/v1/ivr/flows', { name, template });
    setBusy(false);
    if (!res.ok) {
      setError(t('error.create'));
      return;
    }
    toast.success(t('toast.ivr_flow_created'));
    notifyApplyStateChanged();
    setCreating(false);
    setName('');
    await reload();
    const flow = res.data.flow as FlowDetail;
    setEditing(flow);
    setGraph(flow.graph);
    setSavedKey(graphKey(flow.graph));
  }

  async function saveGraph(): Promise<void> {
    if (viewOnly || !editing || !graph) return;
    setBusy(true);
    const res = await api('PUT', `/api/v1/ivr/flows/${editing.id}/graph`, graph);
    setBusy(false);
    if (!res.ok) {
      setError(res.status === 422 ? t('error.invalid') : t('error.save'));
      return;
    }
    toast.success(t('toast.draft_saved'));
    notifyApplyStateChanged();
    const flow = res.data.flow as FlowDetail;
    setEditing(flow);
    setGraph(flow.graph);
    setSavedKey(graphKey(flow.graph));
    await reload();
  }

  async function publish(): Promise<void> {
    if (viewOnly || !editing || !graph) return;
    const circle = findCircle(graph);
    if (circle.length > 0 && !(await askFirst(t('confirm.circle', { steps: circle.join(', ') }), { label: t('confirm.circle_yes'), danger: false }))) return;
    setBusy(true);
    const save = await api('PUT', `/api/v1/ivr/flows/${editing.id}/graph`, graph);
    if (!save.ok) {
      setBusy(false);
      setError(t('error.save'));
      return;
    }
    const res = await api('POST', `/api/v1/ivr/flows/${editing.id}/publish`, {});
    setBusy(false);
    if (!res.ok) {
      setError(res.status === 422 ? blockedBy(res.data) : t('error.publish'));
      return;
    }
    toast.success(t('toast.ivr_published_sync_apply_to_push_dialplan'));
    notifyApplyStateChanged();
    const flow = res.data.flow as FlowDetail;
    setEditing(flow);
    setGraph(flow.graph);
    setSavedKey(graphKey(flow.graph));
    await reload();
  }

  /** Says which script or dialplan step stops the publish, by its name on the canvas. */
  function blockedBy(data: Record<string, unknown>): string {
    const found = [...JSON.stringify(data).matchAll(/(step_missing|step_unknown|step_without_else):([0-9A-Z]{26})/g)].map(([, code, id]) =>
      t(`error.${code}`, { step: graph?.nodes.find((n) => n.id === id)?.label ?? '' }),
    );
    return found.length > 0 ? found.join(' ') : t('error.blocked');
  }

  async function remove(row: FlowRow): Promise<void> {
    if (!(await askFirst(t('confirm.delete', { name: row.name })))) return;
    if ((await api('DELETE', `/api/v1/ivr/flows/${row.id}`, {})).ok) {
      toast.success(t('toast.ivr_deleted'));
      notifyApplyStateChanged();
      if (editing?.id === row.id) {
        setEditing(null);
        setGraph(null);
      }
      await reload();
    }
  }

  function status(row: FlowRow): ReactNode {
    const [tone, key] = !row.enabled ? ['off', 'off'] : !row.has_published ? ['off', 'draft'] : row.dirty ? ['warn', 'changes'] : ['ok', 'published'];
    return <span className={`ax-status is-${tone}`}>{t(`status.${key}`)}</span>;
  }

  function close(): void {
    setEditing(null);
    setGraph(null);
    setError('');
    void reload();
  }

  if (editing && graph) {
    const dirty = graphKey(graph) !== savedKey;
    return (
      <Page
        title={editing.name}
        back={{ label: t('page.title_3'), onClick: close, dirty }}
        meta={<span className="ivr-state">{dirty ? <span className="ax-status is-warn">{t('status.unsaved')}</span> : status(editing)}</span>}
        actions={
          <>
            <div className="ax-seg" role="group" aria-label={t('aria-label.editor_mode')}>
              {(['form', 'canvas'] as const).map((mode) => (
                <button key={mode} type="button" className="ax-view-ok" aria-pressed={editorMode === mode} title={t(`mode.${mode}.help`)} onClick={() => void setMode(mode)}>
                  {t(`mode.${mode}`)}
                </button>
              ))}
            </div>
            <Button disabled={busy} onClick={() => void saveGraph()}>
              {t('action.save_draft')}
            </Button>
            <Button variant="primary" disabled={busy} onClick={() => void publish()}>
              {t('action.publish')}
            </Button>
          </>
        }
      >
        {error ? <Alert tone="danger">{error}</Alert> : null}
        {editorMode === 'form' ? (
          <IvrFormEditor key={`form-${editing.id}`} graph={graph} onChange={setGraph} />
        ) : (
          <IvrBuilder key={`canvas-${editing.id}`} graph={graph} onChange={setGraph} />
        )}
      </Page>
    );
  }

  return (
    <Page
      title={t('page.title_3')}
      lede={t('page.lede')}
      loading={loading}
      actions={
        <Button variant="primary" onClick={() => setCreating(true)}>
          {t('page.title_5')}
        </Button>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <DataTable
        label={t('page.title_3')}
        rows={rows}
        rowKey={(row) => row.id}
        onRow={(row) => void openEditor(row.id)}
        empty={<EmptyState title={t('page.title_4')}>{t('empty.body')}</EmptyState>}
        columns={[
          {
            key: 'name',
            label: t('label.name'),
            render: (row) => (
              <>
                <button type="button" className="ax-linkbtn ax-view-ok" onClick={() => void openEditor(row.id)}>
                  {row.name}
                </button>
                {row.description ? <CellSub>{row.description}</CellSub> : null}
              </>
            ),
          },
          { key: 'status', label: t('label.status'), help: t('help.status'), render: status },
          { key: 'published', label: t('label.published'), render: (row) => (row.published_at ? new Date(row.published_at).toLocaleString() : '—') },
          {
            key: 'actions',
            label: t('label.actions'),
            hideLabel: true,
            align: 'end',
            render: (row) => (
              <div className="ax-row-actions">
                <Button variant="ghost" viewOk onClick={() => void openEditor(row.id)}>
                  {t('action.edit')}
                </Button>
                <Button variant="danger" onClick={() => void remove(row)}>
                  {t('action.delete')}
                </Button>
              </div>
            ),
          },
        ]}
      />

      {creating ? (
        <Modal title={t('page.title_5')} onClose={() => setCreating(false)}>
          <form onSubmit={(event) => void create(event)}>
            <Fields>
              <Field name="name" label={t('label.name')} help={t('help.name')}>
                <input value={name} onChange={(event) => setName(event.target.value)} required autoFocus />
              </Field>
              <Field name="template" label={t('label.template')} help={t('help.template')}>
                <select value={template} onChange={(event) => setTemplate(event.target.value)}>
                  <option value="classic_menu">{t('template.classic')}</option>
                  <option value="greeting_dest">{t('template.greeting')}</option>
                  <option value="blank">{t('template.blank')}</option>
                </select>
              </Field>
            </Fields>
            <div className="ax-form-foot">
              <Button type="button" variant="secondary" onClick={() => setCreating(false)}>
                {t('action.cancel')}
              </Button>
              <Button type="submit" variant="primary" disabled={busy || name.trim() === ''}>{t('action.create')}</Button>
            </div>
          </form>
        </Modal>
      ) : null}
    </Page>
  );
}
