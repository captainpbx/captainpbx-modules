import { useEffect, useState, type FormEvent } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, CellSub, CellTitle, DataTable, Field, Fields, Page, Panel, Toggle, usePageLoading, useToast } from '@captaincore/ui';

export const routePath = '/settings/maintenance';

type Retention = {
  enabled: boolean;
  cdr_events_days: number;
  cdr_records_days: number;
  cdr_report_daily_days: number;
  audit_events_days: number;
  auth_login_events_days: number;
  cel_source_days: number;
  purge_batch_size: number;
};

const defaults: Retention = {
  enabled: false,
  cdr_events_days: 30,
  cdr_records_days: 365,
  cdr_report_daily_days: 1095,
  audit_events_days: 730,
  auth_login_events_days: 90,
  cel_source_days: 14,
  purge_batch_size: 200,
};

type JobSnapshot = {
  types?: { id: string; description: string; timeout_seconds: number }[];
  schedules?: {
    id: string;
    type_id: string;
    schedule: string;
    enabled: boolean;
    next_run_at?: string | null;
    last_run?: { status?: string; message?: string | null; finished_at?: string | null } | null;
  }[];
  runs?: { id: string; type_id: string; status: string; message?: string | null; created_at?: string | null }[];
};

export function MaintenancePage() {
  const t = useT('settings');
  const toast = useToast();
  const [retention, setRetention] = useState<Retention>(defaults);
  const [status, setStatus] = useState<string | null>(null);
  const [jobs, setJobs] = useState<JobSnapshot | null>(null);
  const [loading, finishLoading] = usePageLoading();

  useEffect(() => {
    void (async () => {
      try {
        const res = await api('GET', '/api/v1/settings');
        const s = res.data.settings as { retention?: Retention } | undefined;
        if (s?.retention) {
          setRetention({ ...defaults, ...s.retention, enabled: Boolean(s.retention.enabled) });
        }
        const jobsRes = await api('GET', '/api/v1/jobs');
        if (jobsRes.ok) {
          setJobs(jobsRes.data as JobSnapshot);
        }
      } finally {
        finishLoading();
      }
    })();
  }, [finishLoading]);

  function setField<K extends keyof Retention>(key: K, value: Retention[K]): void {
    setRetention((prev) => ({ ...prev, [key]: value }));
  }

  async function onSubmit(event: FormEvent): Promise<void> {
    event.preventDefault();
    const res = await api('PUT', '/api/v1/settings', { retention });
    const ok = res.ok;
    setStatus(ok ? 'Saved. Deletion stays off unless Automatic cleanup is enabled.' : 'Save failed');
    if (ok) {
      toast.success(t('toast.maintenance_settings_saved'));
    } else {
      toast.error(t('toast.save_failed'));
    }
  }

  async function scanNow(): Promise<void> {
    const res = await api('POST', '/api/v1/jobs/scan', {});
    if (res.ok) {
      toast.success(t('toast.due_jobs_scanned'));
      const again = await api('GET', '/api/v1/jobs');
      if (again.ok) {
        setJobs(again.data as JobSnapshot);
      }
    } else {
      toast.error(t('toast.scan_failed'));
    }
  }

  async function reclaim(): Promise<void> {
    const res = await api('POST', '/api/v1/settings/maintenance/reclaim', {});
    const note = (res.data.reclaim as { note?: string } | undefined)?.note;
    const ok = res.ok;
    setStatus(ok ? (note ?? 'Reclaim finished') : 'Reclaim failed');
    if (ok) {
      toast.success(note ?? t('msg.reclaim_finished'));
    } else {
      toast.error(t('toast.reclaim_failed'));
    }
  }

  return (
    <Page
      title={t('nav.settings-maintenance')}
      lede={t('maintenance.lede')}
      loading={loading}
      actions={
        <Button onClick={() => void reclaim()} title={t('maintenance.reclaim_help')}>
          {t('text.reclaim_disk_space')}
        </Button>
      }
    >
      {status ? <Alert tone={status.includes('fail') ? 'danger' : 'info'}>{status}</Alert> : null}
      <Panel title={t('page.retention')}>
        <form onSubmit={(e) => void onSubmit(e)}>
          <Fields compact>
            <Field name="enabled" label={t('label.automatic_cleanup')} help={t('help.disable_keeps_records_forever_enable_deletes_old')}>
              <Toggle checked={retention.enabled} onChange={(next) => setField('enabled', next)} />
            </Field>
            <Field name="cdr_events_days" label={t('label.call_events_days')} help={t('help.raw_call_events_kept_this_many_days')}>
              <input
                type="number"
                min={1}
                value={retention.cdr_events_days}
                onChange={(e) => setField('cdr_events_days', Number(e.target.value))}
              />
            </Field>
            <Field name="cdr_records_days" label={t('label.call_records_days')} help={t('help.cdr_rows_kept_this_many_days')}>
              <input
                type="number"
                min={1}
                value={retention.cdr_records_days}
                onChange={(e) => setField('cdr_records_days', Number(e.target.value))}
              />
            </Field>
            <Field name="cdr_report_daily_days" label={t('label.daily_report_rollups_days')} help={t('help.aggregated_report_rows')}>
              <input
                type="number"
                min={1}
                value={retention.cdr_report_daily_days}
                onChange={(e) => setField('cdr_report_daily_days', Number(e.target.value))}
              />
            </Field>
            <Field name="audit_events_days" label={t('label.audit_days')} help={t('help.crud_and_auth_audit_events')}>
              <input
                type="number"
                min={1}
                value={retention.audit_events_days}
                onChange={(e) => setField('audit_events_days', Number(e.target.value))}
              />
            </Field>
            <Field name="auth_login_events_days" label={t('label.login_history_days')} help={t('help.login_logout_events')}>
              <input
                type="number"
                min={1}
                value={retention.auth_login_events_days}
                onChange={(e) => setField('auth_login_events_days', Number(e.target.value))}
              />
            </Field>
            <Field name="cel_source_days" label={t('label.ingested_asterisk_cel_days')} help={t('help.source_cel_kept_before_purge')}>
              <input
                type="number"
                min={1}
                value={retention.cel_source_days}
                onChange={(e) => setField('cel_source_days', Number(e.target.value))}
              />
            </Field>
          </Fields>
          <div className="ax-actions">
            <Button type="submit" variant="primary">{t('action.save')}</Button>
          </div>
        </form>
      </Panel>
      <DataTable
        title={t('page.title_3')}
        label={t('page.title_3')}
        tools={
          <Button onClick={() => void scanNow()} title={t('jobs.help')}>
            {t('text.scan_due_jobs_now')}
          </Button>
        }
        rows={jobs?.schedules ?? []}
        rowKey={(row) => row.id}
        empty={<p>{t('jobs.empty')}</p>}
        columns={[
          { key: 'job', label: t('jobs.job'), render: (row) => <CellTitle>{row.type_id}</CellTitle> },
          { key: 'schedule', label: t('jobs.schedule'), help: t('jobs.schedule_help'), render: (row) => row.schedule },
          { key: 'next', label: t('jobs.next'), render: (row) => when(row.next_run_at) },
          {
            key: 'last',
            label: t('jobs.last'),
            render: (row) => {
              const state = row.last_run?.status;
              return (
                <>
                  <Badge tone={!state ? 'muted' : /fail|error/.test(state) ? 'bad' : 'ok'}>{state ?? t('jobs.never')}</Badge>
                  {row.last_run?.message ? <CellSub>{row.last_run.message}</CellSub> : null}
                </>
              );
            },
          },
        ]}
      />
    </Page>
  );
}

function when(raw?: string | null): string {
  const d = raw ? new Date(raw.includes('T') ? raw : raw.replace(' ', 'T') + 'Z') : null;
  return d && !Number.isNaN(d.getTime()) ? d.toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : (raw ?? '—');
}
