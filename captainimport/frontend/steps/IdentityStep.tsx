import { useEffect, useRef, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, useToast, useViewOnly } from '@captaincore/ui';
import { DesksList } from './DesksList';
import { HistoryRange } from './HistoryRange';
import { PeopleList } from './PeopleList';
import { ReviewGrid } from './ReviewGrid';
import { TeamsList } from './TeamsList';
import { type Issue } from './rows';

function stepErrorText(t: (key: string, vars?: Record<string, string>) => string, error: string): string {
  const key = `error.step.${error}`;
  const text = t(key);
  return text === key ? error : text;
}

type StepRow = {
  key: string;
  status: string;
  progress_done?: number;
  progress_total?: number;
  error?: string | null;
  counts?: {
    step_issues?: { code: string; message_params?: Record<string, string | number> }[];
    items?: number;
    staff_rows?: number;
  };
};

type Job = {
  id: string;
  current_step: string | null;
  steps?: StepRow[];
};

export function IdentityStep({
  job,
  step,
  onMapped,
  position,
}: {
  job: Job;
  position?: { n: number; total: number };
  step:
    | 'teams'
    | 'people'
    | 'desks'
    | 'contacts'
    | 'sounds'
    | 'trunks'
    | 'outbound'
    | 'handling'
    | 'inbound'
    | 'voicemail_messages'
    | 'history';
  onMapped: () => Promise<void>;
}) {
  const t = useT('captainimport');
  const toast = useToast();
  const viewOnly = useViewOnly();
  const [version, setVersion] = useState(0);
  const [focus, setFocus] = useState(0);
  const [failedCount, setFailedCount] = useState(0);
  const [busy, setBusy] = useState(false);
  const [blockers, setBlockers] = useState(0);
  const [warnings, setWarnings] = useState(0);
  const [total, setTotal] = useState(0);
  const [listed, setListed] = useState(false);
  const [mapFailed, setMapFailed] = useState(false);
  const [settled, setSettled] = useState(false);
  const autoTried = useRef(false);

  const row = (job.steps ?? []).find((s) => s.key === step);
  const running = row?.status === 'queued' || row?.status === 'running' || row?.status === 'undoing';
  const done = row?.status === 'done' || row?.status === 'done_with_errors';

  async function loadItems(): Promise<void> {
    // Counts only; the tables page through rows themselves.
    const res = await api('GET', `/api/v1/captainimport/jobs/${job.id}/items?step=${step}&per_page=1&page=1`);
    if (!res.ok) {
      return;
    }
    setTotal(Number((res.data.facets as { all?: number } | undefined)?.all ?? res.data.total ?? 0));
    const failed = await api('GET', `/api/v1/captainimport/jobs/${job.id}/items?step=${step}&per_page=1&page=1&status=failed`);
    setFailedCount(failed.ok ? Number(failed.data.total ?? 0) : 0);
    setListed(true);
    setVersion((v) => v + 1);
  }

  async function loadValidate(): Promise<number> {
    const res = await api('POST', `/api/v1/captainimport/jobs/${job.id}/steps/${step}/validate`, {});
    if (!res.ok) {
      toast.error(formatApiError(res.data));
      setListed(true);
      return blockers;
    }
    const count = Number(res.data.blockers ?? 0);
    const reported = Array.isArray(res.data.items) ? (res.data.items as { issues?: Issue[] }[]) : [];
    const stepList = Array.isArray(res.data.step_issues) ? (res.data.step_issues as Issue[]) : [];
    let warningCount = stepList.filter((issue) => issue.severity === 'warning').length;
    for (const item of reported) {
      warningCount += (Array.isArray(item.issues) ? item.issues : []).filter((issue) => issue.severity === 'warning').length;
    }
    setBlockers(count);
    setWarnings(warningCount);
    await loadItems();
    return count;
  }

  useEffect(() => {
    autoTried.current = false;
    setListed(false);
    setMapFailed(false);
    setSettled(false);
    setTotal(0);
  }, [job.id, step]);

  useEffect(() => {
    if (!row || row.status === 'locked') {
      setListed(true);
      return;
    }
    void loadValidate();
  }, [job.id, step, row?.status]);

  useEffect(() => {
    if (!running) {
      return;
    }
    const id = window.setInterval(() => {
      void onMapped();
    }, 2000);
    return () => window.clearInterval(id);
  }, [running, onMapped]);


  async function map(quiet = false): Promise<void> {
    setBusy(true);
    setMapFailed(false);
    try {
      const res = await api('POST', `/api/v1/captainimport/jobs/${job.id}/steps/${step}/map`, {});
      if (!res.ok) {
        setMapFailed(true);
        toast.error(formatApiError(res.data));
        return;
      }
      if (!quiet) {
        toast.success(t('toast.mapped'));
      }
      await onMapped();
      await loadValidate();
      setSettled(true);
    } finally {
      setBusy(false);
    }
  }

  useEffect(() => {
    if (!listed || autoTried.current || viewOnly || busy || running || done || total > 0 || mapFailed) {
      return;
    }
    if (!row || row.status === 'queued' || row.status === 'running' || row.status === 'undoing') {
      return;
    }
    autoTried.current = true;
    void map(true);
  }, [listed, total, row?.status, step, viewOnly, busy, running, done, mapFailed]);

  async function approve(): Promise<void> {
    setBusy(true);
    try {
      const res = await api('POST', `/api/v1/captainimport/jobs/${job.id}/steps/${step}/accept`, {});
      if (!res.ok) {
        toast.error(formatApiError(res.data));
        await loadValidate();
        return;
      }
      toast.success(t('toast.approved'));
      await onMapped();
    } finally {
      setBusy(false);
    }
  }

  async function retry(): Promise<void> {
    setBusy(true);
    try {
      const res = await api('POST', `/api/v1/captainimport/jobs/${job.id}/steps/${step}/retry`, {});
      if (!res.ok) {
        toast.error(formatApiError(res.data));
        return;
      }
      toast.success(t('toast.retry'));
      await onMapped();
    } finally {
      setBusy(false);
    }
  }

  async function undo(): Promise<void> {
    setBusy(true);
    try {
      const res = await api('POST', `/api/v1/captainimport/jobs/${job.id}/steps/${step}/undo`, {});
      if (!res.ok) {
        toast.error(formatApiError(res.data));
        return;
      }
      toast.success(t('toast.undo'));
      await onMapped();
    } finally {
      setBusy(false);
    }
  }


  async function skip(body: { source_keys?: string[]; all_blocked?: boolean; skip: boolean }): Promise<void> {
    const res = await api('POST', `/api/v1/captainimport/jobs/${job.id}/steps/${step}/skip`, body);
    if (!res.ok) {
      toast.error(formatApiError(res.data));
      return;
    }
    toast.success(t(body.skip ? 'skip.toast_out' : 'skip.toast_in'));
    await loadValidate();
  }

  const progress =
    row && (row.progress_total ?? 0) > 0 && running
      ? Math.round(((row.progress_done ?? 0) / Math.max(1, row.progress_total ?? 1)) * 100)
      : null;
  const custom = step === 'people' || step === 'desks' || step === 'teams';
  const canSkipAll = step !== 'teams' && !custom;
  const stateKey = running ? 'working' : done ? (row?.status === 'done_with_errors' ? 'errors' : 'saved') : blockers > 0 ? 'blocked' : total > 0 ? 'review' : 'preparing';

  return (
    <section className="ci-step">
      <header className="ci-step-head">
        <div className="ci-step-titles">
          {position ? <p className="ci-eyebrow">{t('wizard.here', { n: String(position.n), total: String(position.total) })}</p> : null}
          <h2>{t(`step.${step}`)}</h2>
          <p className="ci-lede">{t(`map.lede.${step}`)}</p>
          {step === 'contacts' && (row?.counts?.staff_rows ?? 0) > 0 ? (
            <p className="ci-lede">{t('map.staff_rows', { n: String(row?.counts?.staff_rows ?? 0) })}</p>
          ) : null}
        </div>
        <span className={`ci-step-state is-${stateKey}`}>{t(`stepstate.${stateKey}`)}</span>
      </header>

      {row?.error ? <Alert tone="danger">{stepErrorText(t, row.error)}</Alert> : null}
      {progress !== null ? (
        <div className="ci-progress">
          <div className="captainimport-bar is-large" role="progressbar" aria-valuenow={progress} aria-valuemin={0} aria-valuemax={100}>
            <span style={{ width: `${progress}%` }} />
          </div>
          <span>{t('progress.line', { done: String(row?.progress_done ?? 0), total: String(row?.progress_total ?? 0) })}</span>
        </div>
      ) : null}

      {total === 0 && !mapFailed && !settled ? (
        <div className="ci-preparing">
          <div className="captainimport-bar is-large is-busy" role="progressbar">
            <span />
          </div>
          <p className="ci-lede">{t('step.preparing')}</p>
        </div>
      ) : total === 0 ? (
        <div className="ci-empty">{t('step.ready')}</div>
      ) : null}

      {step === 'history' ? (
        <HistoryRange jobId={job.id} locked={viewOnly || busy || running || done} refresh={row?.progress_done ?? 0} />
      ) : null}

      {blockers > 0 && !done ? (
        <div className="ci-banner is-bad" role="status">
          <div className="ci-banner-text">
            <strong>{t('banner.blocked_title', { n: blockers.toLocaleString() })}</strong>
            <span>{t('banner.blocked_body')}</span>
          </div>
          <div className="ci-banner-actions">
            {!custom ? (
              <Button variant="secondary" onClick={() => setFocus((n) => n + 1)}>
                {t('banner.show')}
              </Button>
            ) : null}
            {canSkipAll ? (
              <Button
                variant="secondary"
                disabled={viewOnly || busy || running}
                title={t('help.skip_all_blocked')}
                onClick={() => void skip({ all_blocked: true, skip: true })}
              >
                {t('skip.all_blocked_rows')}
              </Button>
            ) : null}
          </div>
        </div>
      ) : null}

      {total > 0 && step === 'people' ? (
        <PeopleList jobId={job.id} viewOnly={viewOnly || busy || running} onChanged={async () => { await loadValidate(); }} />
      ) : null}
      {total > 0 && step === 'teams' ? (
        <TeamsList jobId={job.id} viewOnly={viewOnly || busy || running} onChanged={async () => { await loadValidate(); }} />
      ) : null}
      {total > 0 && step === 'desks' ? (
        <DesksList jobId={job.id} viewOnly={viewOnly || busy || running} onChanged={async () => { await loadValidate(); }} />
      ) : null}
      {total > 0 && !custom ? (
        <ReviewGrid
          jobId={job.id}
          step={step}
          viewOnly={viewOnly || busy || running}
          version={version}
          focusAttention={focus}
          onChanged={async () => {
            await loadValidate();
          }}
        />
      ) : null}

      <footer className="ci-actionbar">
        <div className="ci-actionbar-status" data-total={total} data-blockers={blockers} data-warnings={warnings}>
          {done ? (
            <span>{t('bar.saved')}</span>
          ) : blockers > 0 ? (
            <span className="is-bad">{t('bar.blocked', { n: blockers.toLocaleString() })}</span>
          ) : total > 0 ? (
            <span className="is-ok">
              {t('bar.ready', { n: total.toLocaleString() })}
              {warnings > 0 ? ` · ${t('bar.warnings', { n: warnings.toLocaleString() })}` : ''}
            </span>
          ) : null}
        </div>
        <div className="ci-actionbar-buttons">
          {done ? (
            <Button variant="secondary" disabled={viewOnly || busy || running} onClick={() => void undo()}>
              {t('action.undo')}
            </Button>
          ) : null}
          {row?.status === 'done_with_errors' || failedCount > 0 ? (
            <Button variant="secondary" disabled={viewOnly || busy || running} onClick={() => void retry()}>
              {t('action.retry')}
            </Button>
          ) : null}
          {mapFailed ? (
            <Button variant="primary" disabled={viewOnly || busy || running} onClick={() => void map(true)}>
              {t('action.map')}
            </Button>
          ) : !done && (total > 0 || settled) ? (
            <Button
              variant="primary"
              disabled={viewOnly || busy || running || blockers > 0}
              title={blockers > 0 ? t('bar.blocked', { n: String(blockers) }) : undefined}
              onClick={() => void approve()}
            >
              {t('action.continue')} →
            </Button>
          ) : null}
        </div>
      </footer>
    </section>
  );
}
