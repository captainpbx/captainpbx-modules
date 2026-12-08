import { useEffect, useMemo, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, EmptyState, Page, Stepper, usePageLoading, useToast, useViewOnly } from '@captaincore/ui';
import { IdentityStep } from './steps/IdentityStep';
import './captainimport.css';

export const routePath = '/captain-import';

type StepRow = {
  key: string;
  status: string;
  needs: string[];
  history: boolean;
};

type Job = {
  id: string;
  status: string;
  current_step: string | null;
  steps?: StepRow[];
  target_kinds?: string[];
};

const STEP_ORDER = [
  'start',
  'source',
  'found',
  'stage',
  'teams',
  'people',
  'desks',
  'contacts',
  'favorites',
  'sounds',
  'trunks',
  'outbound',
  'handling',
  'inbound',
  'voicemail_messages',
  'history',
  'golive',
];

export function CaptainImportPage() {
  const t = useT('captainimport');
  const toast = useToast();
  const viewOnly = useViewOnly();
  const [loading, finishLoading] = usePageLoading();
  const [error, setError] = useState<string | null>(null);
  const [jobs, setJobs] = useState<Job[]>([]);
  const [job, setJob] = useState<Job | null>(null);

  async function reload(): Promise<void> {
    const list = await api<{ jobs: Job[] }>('/api/v1/captainimport/jobs');
    setJobs(list.jobs ?? []);
    const open = (list.jobs ?? []).find((row) => row.status === 'open' || row.status === 'running');
    if (open) {
      const full = await api<{ job: Job }>(`/api/v1/captainimport/jobs/${open.id}`);
      setJob(full.job);
    } else {
      setJob(null);
    }
  }

  useEffect(() => {
    void reload()
      .catch((e: Error) => setError(e.message))
      .finally(() => finishLoading());
  }, [finishLoading]);

  const stepper = useMemo(() => {
    const steps = job?.steps ?? [];
    return STEP_ORDER.map((key) => ({
      id: key,
      title: t(`step.${key}`),
      status: steps.find((s) => s.key === key)?.status ?? 'locked',
    }));
  }, [job, t]);

  const currentIndex = Math.max(
    0,
    STEP_ORDER.indexOf(job?.current_step ?? 'start'),
  );

  async function startJob(): Promise<void> {
    setError(null);
    try {
      const created = await api<{ job: Job }>('/api/v1/captainimport/jobs', { method: 'POST', json: {} });
      setJob(created.job);
      toast(t('toast.started'), 'ok');
      await reload();
    } catch (e) {
      setError(e instanceof Error ? e.message : t('error.start'));
    }
  }

  return (
    <Page title={t('page.title')}>
      <div className="captainimport-page">
        <p className="captainimport-lede">{t('page.lede')}</p>
        {error ? <Alert kind="danger">{error}</Alert> : null}
        {loading ? null : job ? (
          <>
            <Stepper steps={stepper} current={currentIndex} />
            <ul className="captainimport-steps">
              {stepper.map((step) => (
                <li key={step.id} className={step.id === job.current_step ? 'captainimport-step is-current' : 'captainimport-step'}>
                  <span>{step.title}</span>
                  <span className="captainimport-step-meta">{t(`status.${step.status}`, { status: step.status })}</span>
                </li>
              ))}
            </ul>
            {(['teams', 'people', 'desks', 'contacts', 'favorites'] as const).map((key) => {
              const st = job.steps?.find((s) => s.key === key)?.status ?? 'locked';
              const ready =
                st !== 'locked' ||
                (key === 'teams' && ['found', 'stage', 'teams'].includes(job.current_step ?? '')) ||
                (key === 'people' && ['teams', 'people'].includes(job.current_step ?? '')) ||
                (key === 'desks' && ['people', 'desks'].includes(job.current_step ?? '')) ||
                (key === 'contacts' && ['desks', 'contacts'].includes(job.current_step ?? '')) ||
                (key === 'favorites' && ['contacts', 'favorites'].includes(job.current_step ?? ''));
              if (!ready) {
                return null;
              }
              return <IdentityStep key={key} job={job} step={key} onMapped={reload} />;
            })}
          </>
        ) : (
          <EmptyState
            title={t('empty.title')}
            action={
              <Button variant="primary" disabled={viewOnly} onClick={() => void startJob()}>
                {t('action.start')}
              </Button>
            }
          >
            {t('empty.hint')}
          </EmptyState>
        )}
        {jobs.length > 1 ? (
          <p className="captainimport-lede">{t('list.count', { n: String(jobs.length) })}</p>
        ) : null}
      </div>
    </Page>
  );
}
