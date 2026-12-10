import { useEffect, useRef, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Field, Fields, useToast, useViewOnly } from '@captaincore/ui';

type Ssh = {
  host?: string;
  port?: number;
  user?: string;
  auth?: string;
  confirmed?: boolean;
  fingerprint?: string;
  offered_fingerprint?: string;
  pulled_at?: string;
  needs_confirm?: boolean;
  host_key_changed?: boolean;
  phase?: string;
  files?: number;
  warnings?: string;
  progress_done?: number;
  progress_total?: number;
};

type InboxFile = { name: string; bytes: number };

type Job = {
  id: string;
  current_step?: string | null;
  steps?: { key: string; status: string }[];
  settings?: { ssh?: Ssh } | null;
};

export function SourceStep({ job, onSaved }: { job: Job; onSaved: () => Promise<void> }) {
  const t = useT('captainimport');
  const toast = useToast();
  const viewOnly = useViewOnly();
  const saved = job.settings?.ssh;
  const [host, setHost] = useState(saved?.host ?? '');
  const [port, setPort] = useState(String(saved?.port ?? 22));
  const [user, setUser] = useState(saved?.user ?? '');
  const [auth, setAuth] = useState(saved?.auth === 'key' ? 'key' : 'password');
  const [password, setPassword] = useState('');
  const [keyText, setKeyText] = useState('');
  const [notice, setNotice] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [files, setFiles] = useState<InboxFile[]>([]);
  const [file, setFile] = useState('');
  const fingerprint = saved?.offered_fingerprint || saved?.fingerprint || '';
  const pulling = saved?.phase === 'queued' || saved?.phase === 'running';
  const scanning = (job.steps ?? []).some((step) => (step.key === 'found' || step.key === 'stage') && (step.status === 'queued' || step.status === 'running'));
  const savedRef = useRef(onSaved);
  savedRef.current = onSaved;
  useEffect(() => {
    if (!pulling && !scanning) {
      return;
    }
    const timer = window.setInterval(() => {
      void savedRef.current();
    }, 3000);
    return () => window.clearInterval(timer);
  }, [pulling, scanning]);

  useEffect(() => {
    let stop = false;
    void api('GET', '/api/v1/captainimport/inbox').then((res) => {
      if (stop || !res.ok) {
        return;
      }
      const rows = res.data.files;
      setFiles(Array.isArray(rows) ? (rows as InboxFile[]) : []);
    });
    return () => {
      stop = true;
    };
  }, [job.id]);

  async function save(): Promise<void> {
    setBusy(true);
    setNotice(null);
    try {
      const res = await api('POST', `/api/v1/captainimport/jobs/${job.id}/ssh`, {
        host,
        port: Number(port),
        user,
        auth,
        password,
        key: keyText,
      });
      if (!res.ok) {
        throw new Error(formatApiError(res.data, t('ssh.failed')));
      }
      setPassword('');
      setKeyText('');
      toast.success(t('toast.ssh_saved'));
      await onSaved();
    } catch (e) {
      setNotice(e instanceof Error ? e.message : t('ssh.failed'));
    } finally {
      setBusy(false);
    }
  }

  async function run(path: string, ok: string, body?: Record<string, unknown>): Promise<void> {
    setBusy(true);
    setNotice(null);
    try {
      const payload = body ?? (path === 'ssh/confirm' ? { fingerprint } : {});
      const res = await api('POST', `/api/v1/captainimport/jobs/${job.id}/${path}`, payload);
      if (!res.ok) {
        throw new Error(formatApiError(res.data, t('ssh.failed')));
      }
      const ssh = (res.data.ssh ?? {}) as Ssh;
      const pull = res.data.pull as { queued?: boolean } | undefined;
      if (ssh.host_key_changed) {
        setNotice(t('ssh.changed'));
      } else if (ssh.needs_confirm) {
        setNotice(t('ssh.needs_confirm'));
      } else if (pull?.queued) {
        toast.success(t('toast.queued'));
      } else {
        toast.success(t(ok));
      }
      await onSaved();
    } catch (e) {
      setNotice(e instanceof Error ? e.message : t('ssh.failed'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <section className="captainimport-ssh">
      <h2>{t('ssh.title')}</h2>
      <p className="captainimport-lede">{t('ssh.lede')}</p>
      {notice ? <Alert tone="danger">{notice}</Alert> : null}
      {saved?.warnings ? <Alert tone="warning">{t('ssh.warning', { code: saved.warnings })}</Alert> : null}
      {pulling ? (
        <p className="captainimport-lede">
          {t('ssh.queued')} {t('ssh.progress', { done: String(saved?.progress_done ?? 0), total: String(saved?.progress_total ?? 0), files: String(saved?.files ?? 0) })}
        </p>
      ) : null}
      {saved?.confirmed ? <p className="captainimport-lede">{t('ssh.confirmed')}</p> : null}
      {saved?.pulled_at ? <p className="captainimport-lede">{t('ssh.pulled', { at: saved.pulled_at })}</p> : null}
      <Fields>
        <Field name="inbox" label={t('field.inbox')} help={t('help.inbox')}>
          <select value={file} onChange={(e) => setFile(e.target.value)} disabled={files.length === 0}>
            <option value="">{files.length === 0 ? t('inbox.empty') : t('inbox.choose')}</option>
            {files.map((row) => (
              <option key={row.name} value={row.name}>
                {row.name}
              </option>
            ))}
          </select>
        </Field>
        <Field name="scan" label={t('action.scan')} help={t('help.scan')}>
          <Button variant="primary" disabled={viewOnly || busy || scanning || file === ''} onClick={() => void run('scan', 'toast.scan', { source: 'inbox', file })}>
            {t('action.scan')}
          </Button>
        </Field>
      </Fields>
      {scanning ? <p className="captainimport-lede">{t('inbox.reading')}</p> : null}
      <Fields>
        <Field name="host" label={t('field.host')} help={t('help.host')}>
          <input value={host} onChange={(e) => setHost(e.target.value)} autoComplete="off" />
        </Field>
        <Field name="port" label={t('field.port')} help={t('help.port')}>
          <input value={port} onChange={(e) => setPort(e.target.value)} inputMode="numeric" />
        </Field>
        <Field name="user" label={t('field.user')} help={t('help.user')}>
          <input value={user} onChange={(e) => setUser(e.target.value)} autoComplete="off" />
        </Field>
        <Field name="auth" label={t('field.auth')} help={t('help.auth')}>
          <select value={auth} onChange={(e) => setAuth(e.target.value)}>
            <option value="password">{t('field.password')}</option>
            <option value="key">{t('field.key')}</option>
          </select>
        </Field>
        {auth === 'password' ? (
          <Field name="password" label={t('field.password')} help={t('help.password')}>
            <input type="password" value={password} onChange={(e) => setPassword(e.target.value)} autoComplete="new-password" />
          </Field>
        ) : (
          <Field name="key" label={t('field.key')} help={t('help.key')}>
            <textarea value={keyText} onChange={(e) => setKeyText(e.target.value)} rows={4} spellCheck={false} />
          </Field>
        )}
      </Fields>
      <div className="captainimport-ssh-actions">
        <Field name="save_ssh" label={t('action.save_ssh')} help={t('help.save_ssh')}>
          <Button variant="secondary" disabled={viewOnly || busy} onClick={() => void save()}>
            {t('action.save_ssh')}
          </Button>
        </Field>
        <Field name="test" label={t('action.test')} help={t('help.test')}>
          <Button variant="secondary" disabled={viewOnly || busy} onClick={() => void run('ssh/test', 'toast.ssh_tested')}>
            {t('action.test')}
          </Button>
        </Field>
        <Field name="confirm" label={t('action.confirm')} help={t('help.confirm')}>
          <Button variant="secondary" disabled={viewOnly || busy || fingerprint === ''} onClick={() => void run('ssh/confirm', 'toast.ssh_confirmed')}>
            {t('action.confirm')}
          </Button>
        </Field>
        <Field name="pull" label={t('action.pull')} help={t('help.pull')}>
          <Button variant="primary" disabled={viewOnly || busy || pulling || !saved?.confirmed} onClick={() => void run('ssh/pull', 'toast.pulled')}>
            {t('action.pull')}
          </Button>
        </Field>
        <Field name="delta" label={t('action.delta')} help={t('help.delta')}>
          <Button variant="secondary" disabled={viewOnly || busy || pulling || !saved?.pulled_at} onClick={() => void run('sync', 'toast.delta')}>
            {t('action.delta')}
          </Button>
        </Field>
      </div>
    </section>
  );
}
