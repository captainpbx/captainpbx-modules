import { useEffect, useMemo, useRef, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, EmptyState, Modal, Page, Spinner, askFirst, usePageLoading, useToast, useViewOnly } from '@captaincore/ui';
import { CodeText } from './CodeText';
import { SaveTemplateModal } from './SaveTemplateModal';
import { TemplatePicker } from './TemplatePicker';
import { appendText, type FileRow, type FileText, type Problem, type SaveResult, type Target, type Template, type TemplateDraft } from './forge';
import './captainforge.css';

export const routePath = '/captain-forge/config';

const ROOT = '/api/v1/captainforge';
const customName = (file: string): string => `${file}_custom.conf`;

export function AsteriskConfigPage() {
  const t = useT('captainforge');
  const toast = useToast();
  const viewOnly = useViewOnly();
  const [loading, finishLoading] = usePageLoading();
  const [files, setFiles] = useState<FileRow[]>([]);
  const [available, setAvailable] = useState<string[]>([]);
  const [templates, setTemplates] = useState<{ ready: Template[]; own: Template[]; targets: Target[] }>({ ready: [], own: [], targets: [] });
  const [open, setOpen] = useState<FileText | null>(null);
  const [text, setText] = useState('');
  const [problems, setProblems] = useState<Problem[]>([]);
  const [warnings, setWarnings] = useState<Problem[] | null>(null);
  const [busy, setBusy] = useState<'save' | 'undo' | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [opening, setOpening] = useState(false);
  const [showOurs, setShowOurs] = useState(false);
  const [view, setView] = useState<'files' | 'templates'>('files');
  const [adding, setAdding] = useState(false);
  const [draft, setDraft] = useState<{ template: TemplateDraft; uploaded: boolean } | null>(null);
  const area = useRef<HTMLTextAreaElement>(null);
  const report = useRef<HTMLDivElement>(null);

  const dirty = open !== null && text !== open.contents;
  const badLines = useMemo(() => new Set(problems.map((p) => p.line).filter((n) => n > 0)), [problems]);

  async function loadList(): Promise<FileRow[]> {
    const res = await api('GET', `${ROOT}/config`);
    if (!res.ok) {
      setError(formatApiError(res.data, t('error.load')));
      return [];
    }
    const rows = (res.data.files ?? []) as FileRow[];
    setFiles(rows);
    setAvailable((res.data.available ?? []) as string[]);
    return rows;
  }

  async function loadTemplates(): Promise<void> {
    const res = await api('GET', `${ROOT}/templates?part=config`);
    if (res.ok) {
      setTemplates({ ready: res.data.ready as Template[], own: res.data.own as Template[], targets: res.data.targets as Target[] });
    }
  }

  /** Loads a file into the editor. Text in `added` goes under it and is not saved yet. */
  async function load(file: string, added?: string): Promise<boolean> {
    setOpening(true);
    const res = await api('GET', `${ROOT}/config/${file}`);
    setOpening(false);
    if (!res.ok) {
      setError(formatApiError(res.data, t('error.load')));
      return false;
    }
    const next = res.data as unknown as FileText;
    setOpen(next);
    setText(added === undefined ? next.contents : appendText(next.contents, added));
    setProblems(added === undefined ? next.problems : []);
    setError(null);
    return true;
  }

  useEffect(() => {
    void (async () => {
      try {
        const [rows] = await Promise.all([loadList(), loadTemplates()]);
        if (rows[0]) {
          await load(rows[0].file);
        }
      } finally {
        finishLoading();
      }
    })();
  }, []);

  useEffect(() => {
    if (!dirty) {
      return;
    }
    const warn = (event: BeforeUnloadEvent): void => event.preventDefault();
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [dirty]);

  async function mayLeave(): Promise<boolean> {
    return !dirty || askFirst(t('leave.ask', { file: customName(open?.file ?? '') }), { label: t('leave.yes') });
  }

  async function go(file: string): Promise<void> {
    if (file !== open?.file && (await mayLeave())) {
      await load(file);
    }
  }

  async function addFromTemplate(file: string, added: string): Promise<void> {
    if (file === open?.file) {
      setText((now) => appendText(now, added));
    } else if (!(await mayLeave()) || !(await load(file, added))) {
      return;
    }
    setView('files');
    toast.info(t('toast.added'), t('toast.added_next'));
  }

  function change(next: string): void {
    setText(next);
    setProblems([]);
  }

  async function finish(res: Awaited<ReturnType<typeof api>>, done: string): Promise<void> {
    if (!res.ok) {
      setError(formatApiError(res.data, t('error.save')));
      return;
    }
    const result = res.data as unknown as SaveResult;
    if (result.status === 'warning') {
      setWarnings(result.warnings);
      return;
    }
    if (result.status === 'blocked') {
      setProblems(result.problems);
      window.setTimeout(() => report.current?.focus(), 0);
      return;
    }
    toast.success(done);
    await Promise.all([loadList(), load(open?.file ?? '')]);
  }

  async function save(accept = false): Promise<void> {
    if (!open) {
      return;
    }
    setWarnings(null);
    setBusy('save');
    setError(null);
    try {
      await finish(await api('PUT', `${ROOT}/config/${open.file}`, { contents: text, version: open.version, accept_warnings: accept }), t('toast.applied'));
    } finally {
      setBusy(null);
    }
  }

  async function undo(): Promise<void> {
    if (!open || !(await askFirst(t(dirty ? 'undo.ask_dirty' : 'undo.ask', { file: customName(open.file) }), { label: t('undo.yes'), danger: false }))) {
      return;
    }
    setBusy('undo');
    setError(null);
    try {
      await finish(await api('POST', `${ROOT}/config/${open.file}/undo`, { version: open.version }), t('toast.undone'));
    } finally {
      setBusy(null);
    }
  }

  /** The selected lines, or everything. */
  function saveAsTemplate(): void {
    if (!open) {
      return;
    }
    const { selectionStart: from = 0, selectionEnd: to = 0 } = area.current ?? {};
    const some = text.slice(text.lastIndexOf('\n', from - 1) + 1, text.indexOf('\n', to) < 0 ? undefined : text.indexOf('\n', to));
    const chosen = to > from && some.trim() !== '' ? some : text;
    setDraft({ template: { name: '', description: '', file: open.file, text: chosen.trim(), fields: [] }, uploaded: false });
  }

  function explain(p: Problem): string {
    const target = templates.targets.find((x) => x.id === p.name);
    return t(`problem.${p.code}`, { name: target ? `${target.label} (${target.id})` : p.name, text: p.text ?? '' });
  }

  const modal = draft ? (
    <SaveTemplateModal
      draft={draft.template}
      uploaded={draft.uploaded}
      targets={templates.targets}
      onClose={() => setDraft(null)}
      onSaved={async () => {
        setDraft(null);
        toast.success(t('toast.template_saved'));
        await loadTemplates();
      }}
    />
  ) : null;

  if (view === 'templates') {
    return (
      <>
        <TemplatePicker
          {...templates}
          onClose={() => setView('files')}
          onAdd={addFromTemplate}
          onUpload={(template) => setDraft({ template, uploaded: true })}
          onDeleted={loadTemplates}
        />
        {modal}
      </>
    );
  }

  // A file that was just added or emptied is not in the saved list, but stays on the screen.
  const rows = open && !files.some((f) => f.file === open.file) ? [...files, { file: open.file, left_out: 0, saved_by: null, updated_at: null }] : files;
  const status = !open ? null : dirty ? (
    <Badge tone="warn">{t('status.not_saved')}</Badge>
  ) : problems.length > 0 ? (
    <Badge tone="bad">{t('status.left_out')}</Badge>
  ) : open.contents.trim() === '' ? (
    <Badge tone="muted">{t('status.empty')}</Badge>
  ) : (
    <Badge tone="ok">{t('status.live')}</Badge>
  );

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede')}
      loading={loading}
      actions={
        open ? (
          <>
            {open.can_undo ? <Button busy={busy === 'undo'} disabled={busy !== null} onClick={() => void undo()}>{t('action.undo')}</Button> : null}
            <Button variant="primary" busy={busy === 'save'} disabled={!dirty || busy !== null} onClick={() => void save()}>
              {t(busy === 'save' ? 'action.testing' : 'action.save')}
            </Button>
          </>
        ) : undefined
      }
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {rows.length === 0 ? (
        <section className="ax-panel">
          <EmptyState
            title={t('empty.title')}
            action={
              <div className="fg-actions">
                <Button variant="primary" viewOk onClick={() => setView('templates')}>{t('action.template')}</Button>
                <Button onClick={() => setAdding(true)}>{t('action.add_file')}</Button>
              </div>
            }
          >
            {t('empty.body')}
          </EmptyState>
        </section>
      ) : (
        <div className="fg-split">
          <nav className="ax-panel fg-files" aria-label={t('files.title')}>
            <h2>{t('files.title')}</h2>
            <div className="fg-files-add">
              <Button viewOk onClick={() => setView('templates')}>{t('action.template')}</Button>
              <Button disabled={available.length === 0} onClick={() => setAdding(true)}>{t('action.add_file')}</Button>
            </div>
            <ul>
              {rows.map((f) => (
                <li key={f.file}>
                  <button type="button" className="ax-view-ok" aria-current={f.file === open?.file ? 'true' : undefined} onClick={() => void go(f.file)}>
                    <strong>{customName(f.file)}</strong>
                    <span>{t(`file.${f.file}`)}</span>
                    {f.left_out > 0 ? <Badge tone="bad">{t('status.left_out')}</Badge> : null}
                  </button>
                </li>
              ))}
            </ul>
          </nav>
          <div className="fg-main">
            {opening && !open ? <Spinner block /> : null}
            {open ? (
              <>
                {problems.length > 0 ? (
                  <div ref={report} tabIndex={-1} className="fg-report">
                    <Alert tone="danger">
                      <strong>{t(dirty ? 'problem.title' : 'problem.title_saved')}</strong>
                      <ul>
                        {problems.slice(0, 20).map((p, i) => (
                          <li key={i}>
                            {p.line > 0 ? <b>{t('problem.line', { line: p.line })} </b> : null}
                            {explain(p)}
                          </li>
                        ))}
                      </ul>
                      {problems.length > 20 ? <p>{t('problem.more', { count: problems.length - 20 })}</p> : null}
                    </Alert>
                  </div>
                ) : null}
                <section className="ax-panel" aria-busy={opening || undefined}>
                  <header className="fg-head">
                    <div>
                      <h2>{customName(open.file)}</h2>
                      {status}
                    </div>
                    <Button disabled={text.trim() === ''} onClick={saveAsTemplate}>{t('action.save_template')}</Button>
                  </header>
                  <p className="fg-note">{t('file.yours', { file: `${open.file}.conf` })}</p>
                  <CodeText
                    value={text}
                    onChange={change}
                    badLines={badLines}
                    textRef={area}
                    label={customName(open.file)}
                    readOnly={viewOnly || busy !== null}
                    maxLength={32000}
                    placeholder={t(`example.${open.file}`)}
                  />
                  <p className="fg-note">{t('file.hint')}</p>
                </section>
                <section className="ax-panel">
                  <header className="fg-head">
                    <div>
                      <h2>{open.file}.conf</h2>
                    </div>
                    <Button viewOk aria-expanded={showOurs} onClick={() => setShowOurs(!showOurs)}>{t(showOurs ? 'action.hide' : 'action.show')}</Button>
                  </header>
                  <p className="fg-note">{t('ours.note')}</p>
                  {showOurs ? open.ours.trim() === '' ? <p className="fg-note">{t('ours.empty')}</p> : <CodeText value={open.ours} label={`${open.file}.conf`} /> : null}
                </section>
              </>
            ) : null}
          </div>
        </div>
      )}
      {adding ? (
        <Modal title={t('add.title')} hint={t('add.hint')} onClose={() => setAdding(false)}>
          <ul className="fg-choose">
            {available.map((file) => (
              <li key={file}>
                <button
                  type="button"
                  onClick={() => {
                    setAdding(false);
                    void go(file);
                  }}
                >
                  <strong>{t(`file.${file}`)}</strong>
                  <span>{t(`file.${file}.about`)}</span>
                  <code>{customName(file)}</code>
                </button>
              </li>
            ))}
          </ul>
        </Modal>
      ) : null}
      {warnings ? (
        <Modal
          title={t('warning.title')}
          hint={t('warning.hint')}
          onClose={() => setWarnings(null)}
          footer={
            <>
              <Button onClick={() => setWarnings(null)}>{t('warning.back')}</Button>
              <Button variant="primary" onClick={() => void save(true)}>{t('warning.apply')}</Button>
            </>
          }
        >
          <ul className="fg-warnings">
            {warnings.map((p, i) => (
              <li key={i}>
                {p.line > 0 ? <b>{t('problem.line', { line: p.line })} </b> : null}
                {explain(p)}
              </li>
            ))}
          </ul>
        </Modal>
      ) : null}
      {modal}
    </Page>
  );
}
