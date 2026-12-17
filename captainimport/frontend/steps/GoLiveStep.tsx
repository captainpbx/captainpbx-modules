import { useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { askFirst, Alert, Badge, Button, useToast, useViewOnly } from '@captaincore/ui';

const WRITE_ORDER = [
  'teams',
  'people',
  'desks',
  'contacts',
  'sounds',
  'trunks',
  'outbound',
  'handling',
  'inbound',
  'voicemail_messages',
  'history',
] as const;

type StepRow = {
  key: string;
  status: string;
  progress_done?: number;
  progress_total?: number;
  counts?: {
    items?: number;
    calls?: { copying?: number; done?: boolean; kept?: number; written?: number } | null;
  } | null;
};

type StepResult = { key: string; created: number; updated: number; skipped: number; failed: number };

type Summary = {
  steps: StepResult[];
  failed: number;
  trunks_off: { id: string; name: string }[];
};

type Job = {
  id: string;
  status: string;
  steps?: StepRow[];
  settings?: { apply_pending?: boolean; commit?: boolean; retention_until?: string } | null;
};

type Phase = 'waiting' | 'writing' | 'done' | 'errors' | 'blocked';

function phaseOf(status: string): Phase {
  if (status === 'queued' || status === 'running') {
    return 'writing';
  }
  if (status === 'done') {
    return 'done';
  }
  if (status === 'done_with_errors' || status === 'failed') {
    return 'errors';
  }
  if (status === 'review') {
    return 'blocked';
  }
  return 'waiting';
}

const TONE: Record<Phase, 'muted' | 'ok' | 'warn' | 'bad'> = {
  waiting: 'muted',
  writing: 'muted',
  done: 'ok',
  errors: 'warn',
  blocked: 'bad',
};

/** One page: start Go live, then watch every saved step being written, then see what came in. */
export function GoLiveStep({ job, onChanged }: { job: Job; onChanged: () => Promise<void> }) {
  const t = useT('captainimport');
  const toast = useToast();
  const viewOnly = useViewOnly();
  const [busy, setBusy] = useState(false);
  const [summary, setSummary] = useState<Summary | null>(null);

  const finished = job.status === 'finished';
  const started = finished || job.settings?.commit === true;
  const rows = WRITE_ORDER.map((key) => job.steps?.find((step) => step.key === key)).filter(
    (row): row is StepRow => row !== undefined,
  );
  const phases = rows.map((row) => phaseOf(row.status));
  const doneCount = phases.filter((phase) => phase === 'done' || phase === 'errors').length;
  const signature = rows.map((row) => `${row.key}:${row.status}`).join(',');

  useEffect(() => {
    if (!started) {
      return;
    }
    let stop = false;
    void api('GET', `/api/v1/captainimport/jobs/${job.id}/golive`).then((res) => {
      if (!stop && res.ok) {
        const data = res.data as Partial<Summary>;
        setSummary({
          steps: Array.isArray(data.steps) ? data.steps : [],
          failed: Number(data.failed ?? 0),
          trunks_off: Array.isArray(data.trunks_off) ? data.trunks_off : [],
        });
      }
    });
    return () => {
      stop = true;
    };
  }, [job.id, started, signature]);

  async function post(path: string, ok: string): Promise<void> {
    setBusy(true);
    try {
      const res = await api('POST', `/api/v1/captainimport/jobs/${job.id}/${path}`, {});
      if (!res.ok) {
        toast.error(formatApiError(res.data));
        return;
      }
      toast.success(t(ok));
      await onChanged();
    } finally {
      setBusy(false);
    }
  }

  function result(row: StepRow, phase: Phase): string {
    const calls = row.counts?.calls ?? null;
    if (row.key === 'history' && calls) {
      if (calls.done) {
        return t('golive.calls_done', { n: String(calls.written ?? calls.kept ?? 0) });
      }
      if (calls.copying !== undefined) {
        return t('golive.calls_copying', { n: String(calls.copying) });
      }
    }
    if (phase === 'waiting') {
      return started ? t('golive.waiting') : t('golive.to_write', { n: String(row.counts?.items ?? 0) });
    }
    if (phase === 'writing') {
      const total = Number(row.progress_total ?? 0);
      return total > 0
        ? t('golive.writing_n', { done: String(row.progress_done ?? 0), total: String(total) })
        : t('golive.writing');
    }
    if (phase === 'blocked') {
      return t('golive.blocked');
    }
    const counts = summary?.steps.find((step) => step.key === row.key);
    if (!counts) {
      return t('golive.state.done');
    }
    const parts = [t('golive.written', { n: String(counts.created + counts.updated) })];
    if (counts.skipped > 0) {
      parts.push(t('golive.not_imported', { n: String(counts.skipped) }));
    }
    if (counts.failed > 0) {
      parts.push(t('golive.failed', { n: String(counts.failed) }));
    }
    return parts.join(' · ');
  }

  return (
    <section className="captainimport-golive">
      <h2>{t('step.golive')}</h2>
      <p className="captainimport-lede">
        {finished ? t('golive.lede_finished') : started ? t('golive.lede_running') : t('golive.lede')}
      </p>
      {started ? (
        <div className="captainimport-golive-overall">
          <div
            className="captainimport-bar is-large"
            role="progressbar"
            aria-valuemin={0}
            aria-valuemax={rows.length}
            aria-valuenow={doneCount}
          >
            <span style={{ width: `${rows.length > 0 ? Math.round((doneCount / rows.length) * 100) : 0}%` }} />
          </div>
          <span>{t('golive.overall', { done: String(doneCount), total: String(rows.length) })}</span>
        </div>
      ) : null}
      <table className="ax-table captainimport-golive-table">
        <thead>
          <tr>
            <th>{t('golive.col.step')}</th>
            <th>{t('golive.col.state')}</th>
            <th>{t('golive.col.result')}</th>
          </tr>
        </thead>
        <tbody>
          {rows.map((row, i) => {
            const phase: Phase = phases[i] ?? 'waiting';
            const total = Number(row.progress_total ?? 0);
            return (
              <tr key={row.key}>
                <td>{t(`step.${row.key}`)}</td>
                <td>
                  <Badge tone={TONE[phase]}>{t(`golive.state.${started || phase !== 'waiting' ? phase : 'ready'}`)}</Badge>
                </td>
                <td>
                  {result(row, phase)}
                  {phase === 'writing' && total > 0 ? (
                    <div className="captainimport-bar is-small" role="progressbar" aria-valuenow={row.progress_done ?? 0} aria-valuemax={total}>
                      <span style={{ width: `${Math.round(((row.progress_done ?? 0) / total) * 100)}%` }} />
                    </div>
                  ) : null}
                </td>
              </tr>
            );
          })}
        </tbody>
      </table>
      {finished && summary && summary.failed > 0 ? <Alert tone="warning">{t('golive.some_failed', { n: String(summary.failed) })}</Alert> : null}
      {finished && summary && summary.trunks_off.length > 0 ? <p className="captainimport-lede">{t('golive.trunks_note')}</p> : null}
      {job.settings?.apply_pending ? <Alert tone="warning">{t('golive.apply_pending')}</Alert> : null}
      <div className="captainimport-actions">
        {!started ? (
          <Button variant="primary" disabled={viewOnly || busy} onClick={() => void post('finish', 'toast.started')}>
            {t('action.golive')}
          </Button>
        ) : null}
        {finished ? (
          <Button
            variant="secondary"
            disabled={viewOnly || busy}
            onClick={() =>
              void askFirst(t('confirm.undo_all'), { label: t('action.undo_all') }).then((yes) => {
                if (yes) {
                  void post('undo', 'toast.undo_all');
                }
              })
            }
          >
            {t('action.undo_all')}
          </Button>
        ) : null}
      </div>
      {finished && job.settings?.retention_until ? (
        <p className="captainimport-lede">{t('golive.retention', { until: job.settings.retention_until })}</p>
      ) : null}
    </section>
  );
}
