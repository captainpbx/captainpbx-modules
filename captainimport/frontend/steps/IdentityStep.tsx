import { useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Field, useToast, useViewOnly } from '@captaincore/ui';
import { PreviewTable, type Item } from './PreviewTable';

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
}: {
  job: Job;
  step:
    | 'teams'
    | 'people'
    | 'desks'
    | 'contacts'
    | 'favorites'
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
  const [items, setItems] = useState<Item[]>([]);
  const [busy, setBusy] = useState(false);
  const [blockers, setBlockers] = useState(0);
  const [warnings, setWarnings] = useState(0);
  const [total, setTotal] = useState(0);
  const [page, setPage] = useState(1);
  const [checked, setChecked] = useState<Record<string, Item['issues']>>({});
  const [stepIssues, setStepIssues] = useState<{ code: string; severity?: string; message_params?: Record<string, string | number> }[]>([]);

  const row = (job.steps ?? []).find((s) => s.key === step);
  const running = row?.status === 'queued' || row?.status === 'running' || row?.status === 'undoing';
  const done = row?.status === 'done' || row?.status === 'done_with_errors';

  async function loadItems(nextPage = page): Promise<void> {
    const res = await api('GET', `/api/v1/captainimport/jobs/${job.id}/items?step=${step}&per_page=100&page=${nextPage}`);
    if (!res.ok) {
      return;
    }
    const rows = res.data.items;
    setItems(Array.isArray(rows) ? (rows as Item[]) : []);
    setTotal(Number(res.data.total ?? 0));
    setPage(Number(res.data.page ?? nextPage));
  }

  async function loadValidate(): Promise<number> {
    const res = await api('POST', `/api/v1/captainimport/jobs/${job.id}/steps/${step}/validate`, {});
    if (!res.ok) {
      toast.error(formatApiError(res.data));
      return blockers;
    }
    const count = Number(res.data.blockers ?? 0);
    const issues = res.data.step_issues;
    const reported = Array.isArray(res.data.items) ? (res.data.items as { id?: string; issues?: Item['issues'] }[]) : [];
    const byId: Record<string, Item['issues']> = {};
    let warningCount = 0;
    for (const item of reported) {
      const id = String(item.id ?? '');
      const list = Array.isArray(item.issues) ? item.issues : [];
      if (id !== '') {
        byId[id] = list;
      }
      warningCount += list.filter((issue) => issue.severity === 'warning').length;
    }
    const stepList = Array.isArray(issues) ? (issues as { code: string; severity?: string; message_params?: Record<string, string | number> }[]) : [];
    warningCount += stepList.filter((issue) => issue.severity === 'warning').length;
    setBlockers(count);
    setWarnings(warningCount);
    setChecked(byId);
    setStepIssues(stepList);
    await loadItems(page);
    return count;
  }

  useEffect(() => {
    if (!row || row.status === 'locked') {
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

  const pageCount = Math.max(1, Math.ceil(total / 100));
  const shownItems = items.map((item) => ({ ...item, issues: checked[item.id] ?? [] }));

  async function map(): Promise<void> {
    setBusy(true);
    try {
      const res = await api('POST', `/api/v1/captainimport/jobs/${job.id}/steps/${step}/map`, {});
      if (!res.ok) {
        toast.error(formatApiError(res.data));
        return;
      }
      toast.success(t('toast.mapped'));
      await onMapped();
      await loadValidate();
    } finally {
      setBusy(false);
    }
  }

  async function approve(): Promise<void> {
    setBusy(true);
    try {
      const res = await api('POST', `/api/v1/captainimport/jobs/${job.id}/steps/${step}/approve`, {});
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

  async function patch(sourceKey: string, body: Record<string, unknown>): Promise<void> {
    const res = await api('POST', `/api/v1/captainimport/jobs/${job.id}/decisions`, { source_key: sourceKey, ...body });
    if (!res.ok) {
      toast.error(formatApiError(res.data));
      return;
    }
    await loadValidate();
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
      {row?.error ? <Alert tone="danger">{stepErrorText(t, row.error)}</Alert> : null}
      {total > 0 ? (
        <p className="captainimport-lede" data-total={total} data-blockers={blockers} data-warnings={warnings}>
          {t('preview.total', { shown: String(items.length), total: String(total) })}
        </p>
      ) : null}
      {warnings > 0 ? <p className="captainimport-lede">{t('approve.warnings', { n: String(warnings) })}</p> : null}
      {blockers > 0 ? <Alert tone="danger">{t('approve.blocked', { n: String(blockers) })}</Alert> : null}
      <PreviewTable
        items={shownItems}
        kindLabel={(kind) => (kind === 'empty' ? t('preview.empty') : t(`kind.${kind}`, { kind }))}
        viewOnly={viewOnly || busy || running}
        onPatch={(sourceKey, next) => void patch(sourceKey, next)}
        onRetryItem={() => void retry()}
      />
      {pageCount > 1 ? (
        <div className="captainimport-actions">
          <Button variant="secondary" disabled={page <= 1 || busy} onClick={() => void loadItems(page - 1)}>
            {t('preview.prev')}
          </Button>
          <span className="captainimport-lede">{t('preview.page', { page: String(page), pages: String(pageCount) })}</span>
          <Button variant="secondary" disabled={page >= pageCount || busy} onClick={() => void loadItems(page + 1)}>
            {t('preview.next')}
          </Button>
        </div>
      ) : null}
      <div className="captainimport-actions">
        <Field name="map" label={t('action.map')} help={t('help.map')}>
          <Button variant="secondary" disabled={viewOnly || busy || running} onClick={() => void map()}>
            {t('action.map')}
          </Button>
        </Field>
        <Field name="approve" label={t('action.approve')} help={t('help.approve')}>
          <Button
            variant="primary"
            disabled={viewOnly || busy || running || blockers > 0 || total === 0}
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
