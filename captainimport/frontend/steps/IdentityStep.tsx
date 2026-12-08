import { useEffect, useMemo, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Field, useToast, useViewOnly } from '@captaincore/ui';
import { PreviewTable, type Item } from './PreviewTable';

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
}: {
  job: Job;
  step: 'teams' | 'people' | 'desks' | 'contacts' | 'favorites';
  onMapped: () => Promise<void>;
}) {
  const t = useT('captainimport');
  const toast = useToast();
  const viewOnly = useViewOnly();
  const [items, setItems] = useState<Item[]>([]);
  const [busy, setBusy] = useState(false);
  const [blockers, setBlockers] = useState(0);
  const [stepIssues, setStepIssues] = useState<{ code: string; message_params?: Record<string, string | number> }[]>([]);

  const row = (job.steps ?? []).find((s) => s.key === step);
  const running = row?.status === 'queued' || row?.status === 'running' || row?.status === 'undoing';
  const done = row?.status === 'done' || row?.status === 'done_with_errors';

  async function loadItems(): Promise<void> {
    const res = await api<{ items: Item[] }>(`/api/v1/captainimport/jobs/${job.id}/items?step=${step}&per_page=100`);
    setItems(res.items ?? []);
  }

  async function loadValidate(): Promise<void> {
    const res = await api<{
      blockers: number;
      step_issues?: { code: string; message_params?: Record<string, string | number> }[];
    }>(`/api/v1/captainimport/jobs/${job.id}/steps/${step}/validate`, {
      method: 'POST',
      json: {},
    });
    setBlockers(res.blockers ?? 0);
    setStepIssues(res.step_issues ?? []);
    await loadItems();
  }

  useEffect(() => {
    void loadItems();
    const stored = row?.counts?.step_issues ?? [];
    if (stored.length > 0) {
      setStepIssues(stored);
    }
  }, [job.id, step, job.current_step, row?.status]);

  useEffect(() => {
    if (!running) {
      return;
    }
    const id = window.setInterval(() => {
      void onMapped();
    }, 2000);
    return () => window.clearInterval(id);
  }, [running, onMapped]);

  const blockerList = useMemo(
    () =>
      items.flatMap((item) =>
        (item.issues ?? [])
          .filter((issue) => issue.severity === 'blocker')
          .map((issue) =>
            t(`issue.${issue.code}`, {
              code: issue.code,
              field: issue.field ?? '',
              ...((issue as { message_params?: Record<string, string | number> }).message_params ?? {}),
            }),
          ),
      ),
    [items, t],
  );

  async function map(): Promise<void> {
    setBusy(true);
    try {
      await api(`/api/v1/captainimport/jobs/${job.id}/steps/${step}/map`, { method: 'POST', json: {} });
      toast(t('toast.mapped'), 'ok');
      await onMapped();
      await loadValidate();
    } finally {
      setBusy(false);
    }
  }

  async function approve(): Promise<void> {
    setBusy(true);
    try {
      await loadValidate();
      await api(`/api/v1/captainimport/jobs/${job.id}/steps/${step}/approve`, { method: 'POST', json: {} });
      toast(t('toast.approved'), 'ok');
      await onMapped();
    } finally {
      setBusy(false);
    }
  }

  async function retry(): Promise<void> {
    setBusy(true);
    try {
      await api(`/api/v1/captainimport/jobs/${job.id}/steps/${step}/retry`, { method: 'POST', json: {} });
      toast(t('toast.retry'), 'ok');
      await onMapped();
    } finally {
      setBusy(false);
    }
  }

  async function undo(): Promise<void> {
    setBusy(true);
    try {
      await api(`/api/v1/captainimport/jobs/${job.id}/steps/${step}/undo`, { method: 'POST', json: {} });
      toast(t('toast.undo'), 'ok');
      await onMapped();
    } finally {
      setBusy(false);
    }
  }

  async function patch(sourceKey: string, body: Record<string, unknown>): Promise<void> {
    await api(`/api/v1/captainimport/jobs/${job.id}/decisions`, {
      method: 'POST',
      json: { source_key: sourceKey, ...body },
    });
    await loadItems();
  }

  const failed = items.filter((item) => item.status === 'failed');
  const progress =
    row && (row.progress_total ?? 0) > 0
      ? t('progress.line', { done: String(row.progress_done ?? 0), total: String(row.progress_total ?? 0) })
      : null;

  return (
    <section className="captainimport-identity">
      <h2>{t(`step.${step}`)}</h2>
      <p className="captainimport-lede">{t(`map.lede.${step}`)}</p>
      {step === 'contacts' && (row?.counts?.staff_rows ?? 0) > 0 ? (
        <p className="captainimport-lede">{t('map.staff_rows', { n: String(row?.counts?.staff_rows ?? 0) })}</p>
      ) : null}
      {progress ? <p className="captainimport-lede">{progress}</p> : null}
      {row?.error ? <Alert kind="danger">{row.error}</Alert> : null}
      {blockers > 0 || stepIssues.length > 0 ? (
        <Alert kind="danger">
          {t('approve.blocked', { n: String(blockers) })}
          <ul className="captainimport-blockers">
            {stepIssues.map((issue, i) => (
              <li key={`step-${i}`}>
                {t(`issue.${issue.code}`, { code: issue.code, ...(issue.message_params ?? {}) })}
              </li>
            ))}
            {blockerList.map((line, i) => (
              <li key={i}>{line}</li>
            ))}
          </ul>
        </Alert>
      ) : null}
      <PreviewTable
        items={items}
        kindLabel={(kind) => (kind === 'empty' ? t('preview.empty') : t(`kind.${kind}`, { kind }))}
        viewOnly={viewOnly || busy || running}
        onPatch={(sourceKey, next) => void patch(sourceKey, next)}
        onRetryItem={() => void retry()}
      />
      <div className="captainimport-actions">
        <Field name="map" label={t('action.map')} help={t('help.map')}>
          <Button variant="secondary" disabled={viewOnly || busy || running} onClick={() => void map()}>
            {t('action.map')}
          </Button>
        </Field>
        <Field name="approve" label={t('action.approve')} help={t('help.approve')}>
          <Button
            variant="primary"
            disabled={viewOnly || busy || running || blockers > 0 || items.length === 0}
            onClick={() => void approve()}
          >
            {t('action.approve')}
          </Button>
        </Field>
        {failed.length > 0 ? (
          <Field name="retry" label={t('action.retry')} help={t('help.retry')}>
            <Button variant="secondary" disabled={viewOnly || busy || running} onClick={() => void retry()}>
              {t('action.retry')}
            </Button>
          </Field>
        ) : null}
        {done ? (
          <Field name="undo" label={t('action.undo')} help={t('help.undo')}>
            <Button variant="secondary" disabled={viewOnly || busy || running} onClick={() => void undo()}>
              {t('action.undo')}
            </Button>
          </Field>
        ) : null}
      </div>
    </section>
  );
}
