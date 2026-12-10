import { useEffect, useState } from 'react';
import { api, axFetch, formatApiError, surfaceHeaders } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Field, Fields, useToast, useViewOnly } from '@captaincore/ui';

const CHECKS = ['phones', 'dids', 'inbound', 'outbound', 'portal', 'old_box', 'sync_apply'] as const;

type Summary = {
  created: number;
  updated: number;
  skipped: number;
  warnings: number;
};

type Job = {
  id: string;
  status: string;
  source_kind?: string | null;
  settings?: {
    ssh?: { confirmed?: boolean };
    checklist?: Record<string, boolean>;
    apply_pending?: boolean;
    retention_until?: string;
  } | null;
};

export function GoLiveStep({ job, onChanged }: { job: Job; onChanged: () => Promise<void> }) {
  const t = useT('captainimport');
  const toast = useToast();
  const viewOnly = useViewOnly();
  const [busy, setBusy] = useState(false);
  const [summary, setSummary] = useState<Summary | null>(null);
  const checks = job.settings?.checklist ?? {};
  const sshReady = job.source_kind === 'ssh' && job.settings?.ssh?.confirmed === true;

  useEffect(() => {
    let stop = false;
    void api('GET', `/api/v1/captainimport/jobs/${job.id}/golive`).then((res) => {
      if (!stop && res.ok) {
        const data = res.data as Summary;
        setSummary({
          created: Number(data.created ?? 0),
          updated: Number(data.updated ?? 0),
          skipped: Number(data.skipped ?? 0),
          warnings: Number(data.warnings ?? 0),
        });
      }
    });
    return () => {
      stop = true;
    };
  }, [job.id, job.status]);

  async function save(key: string, checked: boolean): Promise<void> {
    setBusy(true);
    try {
      const res = await api('POST', `/api/v1/captainimport/jobs/${job.id}/checklist`, { key, checked });
      if (!res.ok) {
        toast.error(formatApiError(res.data));
        return;
      }
      toast.success(t('toast.checklist'));
      await onChanged();
    } finally {
      setBusy(false);
    }
  }

  async function finalSync(): Promise<void> {
    setBusy(true);
    try {
      const res = await api('POST', `/api/v1/captainimport/jobs/${job.id}/sync`, {});
      if (!res.ok) {
        toast.error(formatApiError(res.data));
        return;
      }
      toast.success(t('toast.synced'));
      await onChanged();
    } finally {
      setBusy(false);
    }
  }

  async function download(format: 'pdf' | 'csv'): Promise<void> {
    setBusy(true);
    try {
      const res = await axFetch(`/api/v1/captainimport/jobs/${job.id}/report?format=${format}`, {
        headers: surfaceHeaders(),
      });
      if (!res.ok) {
        toast.error(t('error.report'));
        return;
      }
      const blob = await res.blob();
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = format === 'csv' ? 'import-report.csv' : 'import-report.pdf';
      link.click();
      URL.revokeObjectURL(url);
      toast.success(t(format === 'csv' ? 'toast.csv' : 'toast.report'));
    } finally {
      setBusy(false);
    }
  }

  async function finish(): Promise<void> {
    setBusy(true);
    try {
      const res = await api('POST', `/api/v1/captainimport/jobs/${job.id}/finish`, {});
      if (!res.ok) {
        toast.error(formatApiError(res.data));
        return;
      }
      toast.success(t('toast.finished'));
      await onChanged();
    } finally {
      setBusy(false);
    }
  }

  async function undoAll(): Promise<void> {
    setBusy(true);
    try {
      const res = await api('POST', `/api/v1/captainimport/jobs/${job.id}/undo`, {});
      if (!res.ok) {
        toast.error(formatApiError(res.data));
        return;
      }
      toast.success(t('toast.undo_all'));
      await onChanged();
    } finally {
      setBusy(false);
    }
  }

  return (
    <section className="captainimport-golive">
      <h2>{t('step.golive')}</h2>
      <p className="captainimport-lede">{t('golive.lede')}</p>
      {job.settings?.apply_pending ? <Alert tone="warning">{t('golive.apply_pending')}</Alert> : null}
      {summary ? (
        <p className="captainimport-lede">
          {t('golive.created', { n: String(summary.created) })}
          {' · '}
          {t('golive.updated', { n: String(summary.updated) })}
          {' · '}
          {t('golive.skipped', { n: String(summary.skipped) })}
          {' · '}
          {t('golive.warnings', { n: String(summary.warnings) })}
        </p>
      ) : null}
      <Fields>
        {CHECKS.map((key) => (
          <Field key={key} name={key} label={t(`field.${key}`)} help={t(`help.${key}`)}>
            <input
              type="checkbox"
              checked={checks[key] === true}
              disabled={viewOnly || busy}
              onChange={(event) => void save(key, event.target.checked)}
            />
          </Field>
        ))}
      </Fields>
      <div className="captainimport-actions">
        <Field name="final_sync" label={t('action.final_sync')} help={t('help.final_sync')}>
          <Button variant="secondary" disabled={viewOnly || busy || !sshReady} onClick={() => void finalSync()}>
            {t('action.final_sync')}
          </Button>
        </Field>
        <Field name="report" label={t('action.report')} help={t('help.report')}>
          <Button variant="secondary" disabled={busy} onClick={() => void download('pdf')}>
            {t('action.report')}
          </Button>
        </Field>
        <Field name="csv" label={t('action.csv')} help={t('help.csv')}>
          <Button variant="secondary" disabled={busy} onClick={() => void download('csv')}>
            {t('action.csv')}
          </Button>
        </Field>
        <Field name="finish" label={t('action.finish')} help={t('help.finish')}>
          <Button variant="primary" disabled={viewOnly || busy || job.status === 'finished'} onClick={() => void finish()}>
            {t('action.finish')}
          </Button>
        </Field>
        <Field name="undo_all" label={t('action.undo_all')} help={t('help.undo_all')}>
          <Button variant="secondary" disabled={viewOnly || busy} onClick={() => void undoAll()}>
            {t('action.undo_all')}
          </Button>
        </Field>
      </div>
      {job.settings?.retention_until ? (
        <p className="captainimport-lede">{t('golive.retention', { until: job.settings.retention_until })}</p>
      ) : null}
    </section>
  );
}
