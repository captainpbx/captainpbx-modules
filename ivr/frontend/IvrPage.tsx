import { useEffect, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { notifyApplyStateChanged } from '@captaincore/HeaderSyncApply';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, CellSub, CellTitle, EmptyState, Field, Fields, Modal, Page, Table, useToast, usePageLoading, useViewOnly } from '@captaincore/ui';
import { IvrBuilder, type IvrGraph } from './IvrBuilder';
import { IvrFormEditor } from './IvrFormEditor';
import type { IvrEditorMode } from './ivrFormModel';
import { formToGraph, graphToForm } from './ivrFormModel';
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
  const [busy, setBusy] = useState(false);
  const [editorMode, setEditorMode] = useState<IvrEditorMode>('canvas');

  const [loading, finishLoading] = usePageLoading();

  async function reload(): Promise<void> {
    try {
    const res = await api('GET', '/api/v1/ivr/flows');
    if (!res.ok) {
      setError('Unable to load IVR flows');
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

  async function setMode(next: IvrEditorMode): Promise<void> {
    if (graph) {
      // Round-trip through form model so Form and Canvas share the same skeleton fields.
      setGraph(formToGraph(graphToForm(graph), graph));
    }
    setEditorMode(next);
    void api('PUT', '/api/v1/auth/preferences', { ivr_editor_mode: next });
  }

  async function openEditor(id: string): Promise<void> {
    const res = await api('GET', `/api/v1/ivr/flows/${id}`);
    if (!res.ok) {
      setError('Unable to open flow');
      return;
    }
    const flow = res.data.flow as FlowDetail;
    setEditing(flow);
    setGraph(flow.graph);
  }

  async function create(event: FormEvent): Promise<void> {
    event.preventDefault();
    setBusy(true);
    const res = await api('POST', '/api/v1/ivr/flows', { name, template });
    setBusy(false);
    if (!res.ok) {
      setError('Unable to create flow');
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
  }

  async function saveGraph(): Promise<void> {
    if (viewOnly || !editing || !graph) return;
    setBusy(true);
    const res = await api('PUT', `/api/v1/ivr/flows/${editing.id}/graph`, graph);
    setBusy(false);
    if (!res.ok) {
      setError(res.status === 422 ? 'Graph invalid — check nodes and wires.' : 'Unable to save draft');
      return;
    }
    toast.success(t('toast.draft_saved'));
    notifyApplyStateChanged();
    const flow = res.data.flow as FlowDetail;
    setEditing(flow);
    setGraph(flow.graph);
    await reload();
  }

  async function publish(): Promise<void> {
    if (viewOnly || !editing || !graph) return;
    setBusy(true);
    const save = await api('PUT', `/api/v1/ivr/flows/${editing.id}/graph`, graph);
    if (!save.ok) {
      setBusy(false);
      setError('Save failed before publish');
      return;
    }
    const res = await api('POST', `/api/v1/ivr/flows/${editing.id}/publish`, {});
    setBusy(false);
    if (!res.ok) {
      setError(res.status === 422 ? 'Publish blocked — every menu key, no-key, and wrong-key path must be set.' : 'Unable to publish');
      return;
    }
    toast.success(t('toast.ivr_published_sync_apply_to_push_dialplan'));
    notifyApplyStateChanged();
    const flow = res.data.flow as FlowDetail;
    setEditing(flow);
    setGraph(flow.graph);
    await reload();
  }

  async function remove(row: FlowRow): Promise<void> {
    if (!window.confirm(`Delete IVR “${row.name}”?`)) return;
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

  const statusText = editing
    ? editing.has_published
      ? editing.dirty
        ? 'Unpublished changes — publish to update live dialplan.'
        : `Published ${editing.published_at ?? ''}`
      : 'Never published'
    : undefined;

  if (editing && graph) {
    return (
      <Page
        title={editing.name}
        lede={
          editorMode === 'form'
            ? 'Form editor. Same draft as Canvas — switch anytime. Publish when paths are ready.'
            : 'Click a step → set where each key goes on the right → publish. Switch to Form if you prefer a classic layout.'
        }
        actions={
          <>
            <div className="ivr-mode-toggle" role="group" aria-label={t('aria-label.editor_mode')}>
              <button
                type="button"
                className={`ivr-mode-toggle__btn ax-view-ok${editorMode === 'form' ? ' is-active' : ''}`}
                onClick={() => void setMode('form')}
                title="Classic form editor"
              >
                Form
              </button>
              <button
                type="button"
                className={`ivr-mode-toggle__btn ax-view-ok${editorMode === 'canvas' ? ' is-active' : ''}`}
                onClick={() => void setMode('canvas')}
                title="Visual canvas builder"
              >
                Canvas
              </button>
            </div>
            <Button
              variant="secondary"
              viewOk
              onClick={() => {
                setEditing(null);
                setGraph(null);
                void reload();
              }}
            >
              Back to list
            </Button>
          </>
        }
      >
        {error ? <Alert tone="danger">{error}</Alert> : null}
        <div className="ivr-layout">
          {editorMode === 'form' ? (
            <IvrFormEditor
              key={`form-${editing.id}`}
              graph={graph}
              onChange={setGraph}
              onSave={() => void saveGraph()}
              onPublish={() => void publish()}
              busy={busy}
              status={statusText}
            />
          ) : (
            <IvrBuilder
              key={`canvas-${editing.id}`}
              graph={graph}
              onChange={setGraph}
              onSave={() => void saveGraph()}
              onPublish={() => void publish()}
              busy={busy}
              status={statusText}
            />
          )}
        </div>
      </Page>
    );
  }

  return (
    <Page
      title={t('page.title_3')}
      lede={t('page.lede')}
      loading={loading}
      actions={
        <>
          <Button variant="primary" onClick={() => setCreating(true)}>
            New IVR
          </Button>
        </>
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {rows.length === 0 ? (
        <EmptyState
          title={t('page.title_4')}
          action={
            <Button variant="primary" onClick={() => setCreating(true)}>
              New IVR
            </Button>
          }
        >
          Create a classic menu template, set destinations in Form or Canvas, and publish.
        </EmptyState>
      ) : (
        <Table>
          <thead>
            <tr>
              <th>Name</th>
              <th>Status</th>
              <th />
            </tr>
          </thead>
          <tbody>
            {rows.map((row) => (
              <tr key={row.id}>
                <td>
                  <CellTitle>{row.name}</CellTitle>
                  {row.description ? <CellSub>{row.description}</CellSub> : null}
                </td>
                <td>
                  {!row.enabled ? <Badge tone="muted">Disabled</Badge> : null}
                  {row.has_published ? (
                    row.dirty ? <Badge tone="warn">Draft changes</Badge> : <Badge tone="ok">Published</Badge>
                  ) : (
                    <Badge tone="muted">Draft</Badge>
                  )}
                </td>
                <td className="ax-table-actions">
                  <Button variant="secondary" viewOk onClick={() => void openEditor(row.id)}>
                    Edit
                  </Button>
                  <Button variant="danger" onClick={() => void remove(row)}>
                    Delete
                  </Button>
                </td>
              </tr>
            ))}
          </tbody>
        </Table>
      )}

      {creating ? (
        <Modal title={t('page.title_5')} onClose={() => setCreating(false)}>
          <form onSubmit={(event) => void create(event)}>
            <Fields>
              <Field name="name" label={t('label.name')}>
                <input value={name} onChange={(event) => setName(event.target.value)} required autoFocus />
              </Field>
              <Field name="template" label={t('label.template')}>
                <select value={template} onChange={(event) => setTemplate(event.target.value)}>
                  <option value="classic_menu">Classic menu (welcome → menu → digits)</option>
                  <option value="greeting_dest">Greeting then destination</option>
                  <option value="blank">Blank canvas</option>
                </select>
              </Field>
            </Fields>
            <div className="ax-modal-actions">
              <Button type="button" variant="secondary" onClick={() => setCreating(false)}>
                Cancel
              </Button>
              <Button type="submit" variant="primary" disabled={busy || name.trim() === ''}>{t('action.create')}</Button>
            </div>
          </form>
        </Modal>
      ) : null}
    </Page>
  );
}
