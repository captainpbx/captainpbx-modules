import { useEffect, useRef, useState } from 'react';
import { api, fetchCsrf, formatApiError, surfaceHeaders } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, useToast, useViewOnly } from '@captaincore/ui';

const CHUNK = 4 * 1024 * 1024;

type InboxFile = { name: string; bytes: number; added?: string | null; taken?: string | null; version?: string | null };

type Job = { id: string };

function hex(buffer: ArrayBuffer): string {
  return [...new Uint8Array(buffer)].map((b) => b.toString(16).padStart(2, '0')).join('');
}

export function SourceStep({
  job,
  onStarted,
}: {
  job: Job | null;
  onStarted: (job: Job) => void;
}) {
  const t = useT('captainimport');
  const toast = useToast();
  const viewOnly = useViewOnly();
  const fileRef = useRef<HTMLInputElement>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [sent, setSent] = useState(0);
  const [pieces, setPieces] = useState(0);
  const [sending, setSending] = useState('');
  const [dir, setDir] = useState('');
  const [files, setFiles] = useState<InboxFile[]>([]);
  const [boxReady, setBoxReady] = useState(false);
  const [file, setFile] = useState('');
  const [orgFile, setOrgFile] = useState('');
  const [orgName, setOrgName] = useState('');
  const [existing, setExisting] = useState<{ id: string; name: string } | null>(null);
  const [dragging, setDragging] = useState(false);
  const [find, setFind] = useState('');

  useEffect(() => {
    let stop = false;
    void api('GET', '/api/v1/captainimport/inbox').then((res) => {
      if (stop || !res.ok) {
        return;
      }
      setBoxReady(true);
      setDir(typeof res.data.dir === 'string' ? res.data.dir : '');
      const rows = res.data.files;
      setFiles(Array.isArray(rows) ? (rows as InboxFile[]) : []);
    });
    return () => {
      stop = true;
    };
  }, [job?.id]);

  async function upload(picked: File): Promise<void> {
    if (viewOnly || busy) {
      return;
    }
    setBusy(true);
    setNotice(null);
    setSending(picked.name);
    setSent(0);
    setPieces(Math.max(1, Math.ceil(picked.size / CHUNK)));
    try {
      const started = await api('POST', '/api/v1/captainimport/inbox/uploads', {
        filename: picked.name,
        size: picked.size,
        chunk_size: CHUNK,
      });
      if (!started.ok) {
        throw new Error(formatApiError(started.data, t('error.start')));
      }
      const upload = started.data.upload as { id?: string; chunks_total?: number };
      const uploadId = String(upload.id ?? '');
      const total = Number(upload.chunks_total ?? Math.ceil(picked.size / CHUNK));
      setPieces(total);
      for (let index = 0; index < total; index += 1) {
        const slice = picked.slice(index * CHUNK, Math.min(picked.size, (index + 1) * CHUNK));
        const bytes = await slice.arrayBuffer();
        const sha = hex(await crypto.subtle.digest('SHA-256', bytes));
        const csrf = await fetchCsrf();
        const res = await fetch(`/api/v1/captainimport/inbox/uploads/${uploadId}/chunks/${index}`, {
          method: 'PUT',
          credentials: 'include',
          headers: {
            ...surfaceHeaders(),
            'X-CSRF-Token': csrf,
            'X-Chunk-Sha256': sha,
            'Content-Type': 'application/octet-stream',
          },
          body: bytes,
        });
        if (!res.ok) {
          throw new Error(t('land.upload_failed'));
        }
        setSent(index + 1);
      }
      const done = await api('POST', `/api/v1/captainimport/inbox/uploads/${uploadId}/complete`, {});
      if (!done.ok) {
        throw new Error(formatApiError(done.data, t('land.upload_failed')));
      }
      setOrgFile(String(done.data.file ?? picked.name));
      setOrgName(String(done.data.name ?? ''));
      setExisting((done.data.existing as { id: string; name: string } | null) ?? null);
    } catch (e) {
      setNotice(e instanceof Error ? e.message : t('land.upload_failed'));
    } finally {
      setBusy(false);
    }
  }

  async function useInbox(name: string): Promise<void> {
    if (viewOnly || busy || name === '') {
      return;
    }
    setFile(name);
    setBusy(true);
    setNotice(null);
    try {
      const named = await api('GET', `/api/v1/captainimport/inbox/name?file=${encodeURIComponent(name)}`);
      if (!named.ok) {
        throw new Error(formatApiError(named.data, t('error.start')));
      }
      setOrgFile(String(named.data.file ?? name));
      setOrgName(String(named.data.name ?? ''));
      setExisting((named.data.existing as { id: string; name: string } | null) ?? null);
    } catch (e) {
      setNotice(e instanceof Error ? e.message : t('error.start'));
    } finally {
      setBusy(false);
      setFile('');
    }
  }

  useEffect(() => {
    if (orgFile === '') {
      return;
    }
    const name = orgName.trim();
    if (name === '') {
      setExisting(null);
      return;
    }
    let stop = false;
    const timer = window.setTimeout(() => {
      void api('GET', `/api/v1/captainimport/organizations/lookup?name=${encodeURIComponent(name)}`).then((res) => {
        if (!stop && res.ok) {
          setExisting((res.data.existing as { id: string; name: string } | null) ?? null);
        }
      });
    }, 300);
    return () => {
      stop = true;
      window.clearTimeout(timer);
    };
  }, [orgName, orgFile]);

  async function createOrganization(): Promise<void> {
    if (viewOnly || busy || orgFile === '' || orgName.trim() === '') {
      return;
    }
    setBusy(true);
    setNotice(null);
    try {
      const res = await api('POST', '/api/v1/captainimport/organizations', { name: orgName.trim(), file: orgFile });
      if (!res.ok) {
        throw new Error(formatApiError(res.data, t('error.start')));
      }
      const reused = (res.data.organization as { reused?: boolean } | undefined)?.reused === true;
      toast.success(reused ? t('toast.org_reused') : t('toast.org'));
      onStarted(res.data.job as Job);
    } catch (e) {
      setNotice(e instanceof Error ? e.message : t('error.start'));
    } finally {
      setBusy(false);
    }
  }

  async function copyPath(): Promise<void> {
    if (dir === '') {
      return;
    }
    try {
      await navigator.clipboard.writeText(dir);
      toast.success(t('toast.path_copied'));
    } catch {
      setNotice(dir);
    }
  }

  const pct = pieces > 0 ? Math.round((sent / pieces) * 100) : 0;
  const stage = orgFile !== '' && sending === '' ? 1 : 0;
  const shownFiles = files.filter((row) => row.name.toLowerCase().includes(find.trim().toLowerCase()));

  const header = (
    <header className="ci-start-head">
      <h2>{t('land.title')}</h2>
      <p className="ci-lede">{t('land.lede')}</p>
      <ol className="ci-start-steps" aria-label={t('start.stages')}>
        {['start.stage.backup', 'start.stage.org', 'start.stage.review'].map((key, i) => (
          <li key={key} className={i < stage ? 'is-done' : i === stage ? 'is-current' : undefined} aria-current={i === stage ? 'step' : undefined}>
            <span className="ci-start-num" aria-hidden="true">
              {i < stage ? '✓' : i + 1}
            </span>
            {t(key)}
          </li>
        ))}
      </ol>
    </header>
  );

  if (stage === 1) {
    return (
      <section className="ci-start">
        {header}
        <div className="ci-start-card ci-start-org">
          <h3>{t('org.title')}</h3>
          <p className="ci-lede">{t('org.lede')}</p>
          <div className="ci-start-file">
            <span className="ci-start-file-icon" aria-hidden="true">
              ▤
            </span>
            <span className="ci-start-file-name" title={orgFile}>
              {orgFile}
            </span>
          </div>
          {notice ? <Alert tone="danger">{notice}</Alert> : null}
          <label className="ci-fix ci-start-name">
            <span className="ci-fix-label">{t('org.name')}</span>
            <input value={orgName} autoFocus onChange={(event) => setOrgName(event.target.value)} disabled={viewOnly || busy} />
            <small>{existing ? t('org.exists', { name: existing.name }) : t('org.help')}</small>
          </label>
          <div className="ci-start-actions">
            <Button
              variant="secondary"
              disabled={busy}
              onClick={() => {
                setOrgFile('');
                setOrgName('');
                setExisting(null);
                setNotice(null);
              }}
            >
              ← {t('start.back')}
            </Button>
            <Button variant="primary" disabled={viewOnly || busy || orgName.trim() === ''} title={existing ? t('org.reuse_help') : undefined} onClick={() => void createOrganization()}>
              {existing ? t('org.reuse_button', { name: existing.name }) : t('start.create')} →
            </Button>
          </div>
        </div>
      </section>
    );
  }

  if (busy && sending !== '') {
    return (
      <section className="ci-start">
        {header}
        <div className="ci-start-card ci-start-upload">
          <h3>{t('land.upload_title')}</h3>
          <div className="ci-start-file">
            <span className="ci-start-file-icon" aria-hidden="true">
              ▤
            </span>
            <span className="ci-start-file-name" title={sending}>
              {sending}
            </span>
            <span className="ci-start-pct">{pct}%</span>
          </div>
          <div className="captainimport-bar is-large" role="progressbar" aria-valuenow={pct} aria-valuemin={0} aria-valuemax={100}>
            <span style={{ width: `${pct}%` }} />
          </div>
          <p className="ci-lede">{t('land.uploading', { done: String(sent), total: String(pieces) })}</p>
          <p className="ci-dim">{t('start.keep_open')}</p>
          {notice ? <Alert tone="danger">{notice}</Alert> : null}
        </div>
      </section>
    );
  }

  const uploadCard = (
    <div className="ci-start-card">
      <h3>{t('land.upload_title')}</h3>
      <p className="ci-lede">{t('land.upload_body')}</p>
      <input
        ref={fileRef}
        type="file"
        hidden
        onChange={(event) => {
          const picked = event.target.files?.[0];
          event.target.value = '';
          if (picked) {
            void upload(picked);
          }
        }}
      />
      <button
        type="button"
        className={`ci-drop${dragging ? ' is-over' : ''}`}
        disabled={viewOnly || busy}
        title={t('help.upload')}
        onClick={() => fileRef.current?.click()}
        onDragOver={(e) => {
          e.preventDefault();
          setDragging(true);
        }}
        onDragLeave={() => setDragging(false)}
        onDrop={(e) => {
          e.preventDefault();
          setDragging(false);
          const picked = e.dataTransfer.files?.[0];
          if (picked) {
            void upload(picked);
          }
        }}
      >
        <span className="ci-drop-icon" aria-hidden="true">
          ⇪
        </span>
        <strong>{t('start.drop')}</strong>
        <span className="ci-dim">{t('start.drop_or')}</span>
        <span className="ci-drop-btn">{t('land.choose_file')}</span>
      </button>
      <p className="ci-dim ci-start-hint">{t('start.formats')}</p>
    </div>
  );

  const pathRow =
    dir !== '' ? (
      <div className="ci-start-path">
        <span className="ci-dim">{t('start.folder')}</span>
        <code title={dir}>{dir}</code>
        <button type="button" className="ci-row-btn" aria-label={t('land.copy')} onClick={() => void copyPath()}>
          {t('start.copy')}
        </button>
      </div>
    ) : null;

  const serverCard = boxReady ? (
    <div className="ci-start-card ci-start-server">
      <div className="ci-start-server-head">
        <div>
          <h3>
            {t('land.box_title')} {files.length > 0 ? <span className="ci-dim">({files.length})</span> : null}
          </h3>
          <p className="ci-lede">{t('land.box_body')}</p>
        </div>
        {files.length > 5 ? (
          <label className="ci-search ci-start-find">
            <span className="ci-search-icon" aria-hidden="true">
              ⌕
            </span>
            <span className="ci-sr">{t('grid.search')}</span>
            <input type="search" value={find} placeholder={t('start.find')} onChange={(e) => setFind(e.target.value)} />
          </label>
        ) : null}
      </div>
      {files.length === 0 ? (
        <div className="ci-empty">{t('inbox.empty')}</div>
      ) : (
        <div className="ci-table-wrap ci-start-table">
          <table className="ci-table">
            <thead>
              <tr>
                <th scope="col">{t('start.col.file')}</th>
                <th scope="col" className="ci-num">
                  {t('start.col.size')}
                </th>
                <th scope="col" className="ci-col-act">
                  <span className="ci-sr">{t('grid.col.actions')}</span>
                </th>
              </tr>
            </thead>
            <tbody>
              {shownFiles.length === 0 ? (
                <tr>
                  <td colSpan={3}>
                    <div className="ci-empty">{t('grid.none_filtered')}</div>
                  </td>
                </tr>
              ) : (
                shownFiles.map((row, i) => {
                  const facts = [
                    row.taken ? t('start.taken_on', { when: when(row.taken) }) : null,
                    row.version ? t('start.version', { v: row.version }) : null,
                    row.added ? t('start.added_on', { when: when(row.added) }) : null,
                  ].filter((x): x is string => x !== null);
                  return (
                    <tr key={row.name} className={`ci-row${row.name === file ? ' is-selected' : ''}`}>
                      <td className="ci-col-main">
                        <div className="ci-title ci-mono" title={row.name}>
                          {row.name}
                        </div>
                        <div className="ci-sub">
                          {i === 0 && shownFiles.length > 1 && find === '' ? <span className="ci-kind">{t('start.newest')}</span> : null} {facts.join(' · ')}
                        </div>
                      </td>
                      <td className="ci-num">{size(row.bytes)}</td>
                      <td className="ci-col-act">
                        <Button
                          variant={i === 0 ? 'primary' : 'secondary'}
                          disabled={viewOnly || busy}
                          title={t('help.scan')}
                          onClick={() => void useInbox(row.name)}
                        >
                          {row.name === file ? t('start.opening') : `${t('start.use')} →`}
                        </Button>
                      </td>
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </div>
      )}
      {pathRow}
    </div>
  ) : null;

  return (
    <section className="ci-start">
      {header}
      {notice ? <Alert tone="danger">{notice}</Alert> : null}
      <div className="ci-start-grid">
        {uploadCard}
        {serverCard}
      </div>
    </section>
  );
}

/** "added" carries a Z (server clock); "taken" has none and is shown as the old system's wall time. */
function when(iso: string): string {
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) {
    return iso;
  }
  return d.toLocaleString(undefined, { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
}

function size(bytes: number): string {
  if (!Number.isFinite(bytes) || bytes <= 0) {
    return '—';
  }
  const units = ['B', 'KB', 'MB', 'GB', 'TB'];
  let n = bytes;
  let i = 0;
  while (n >= 1024 && i < units.length - 1) {
    n /= 1024;
    i += 1;
  }
  return `${n >= 10 || i === 0 ? Math.round(n) : n.toFixed(1)} ${units[i]}`;
}
