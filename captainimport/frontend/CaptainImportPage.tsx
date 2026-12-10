import { useEffect, useMemo, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, EmptyState, Page, Stepper, usePageLoading, useToast, useViewOnly } from '@captaincore/ui';
import { GoLiveStep } from './steps/GoLiveStep';
import { IdentityStep } from './steps/IdentityStep';
import { SourceStep } from './steps/SourceStep';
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
  source_kind?: string | null;
  current_step: string | null;
  steps?: StepRow[];
  target_kinds?: string[];
  settings?: {
    ssh?: { host?: string; pulled_at?: string; confirmed?: boolean };
    checklist?: Record<string, boolean>;
    apply_pending?: boolean;
    retention_until?: string;
  } | null;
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
    const list = await api('GET', '/api/v1/captainimport/jobs');
    if (!list.ok) {
      throw new Error(t('error.start'));
    }
    const jobs = (list.data.jobs ?? []) as Job[];
    setJobs(jobs);
    const open = jobs.find((row) => row.status === 'open' || row.status === 'running');
    if (open) {
      const full = await api('GET', `/api/v1/captainimport/jobs/${open.id}`);
      if (!full.ok) {
        throw new Error(t('error.start'));
      }
      setJob(full.data.job as Job);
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
      const created = await api('POST', '/api/v1/captainimport/jobs', {});
      if (!created.ok) {
        throw new Error(t('error.start'));
      }
      setJob(created.data.job as Job);
      toast.success(t('toast.started'));
      await reload();
    } catch (e) {
      setError(e instanceof Error ? e.message : t('error.start'));
    }
  }

  return (
    <Page title={t('page.title')}>
      <div className="captainimport-page">
        <p className="captainimport-lede">{t('page.lede')}</p>
        {error ? <Alert tone="danger">{error}</Alert> : null}
        {loading ? null : job ? (
          <>
            <Stepper steps={stepper} current={currentIndex} />
            <SourceStep job={job} onSaved={reload} />
            <ul className="captainimport-steps">
              {stepper.map((step) => (
                <li key={step.id} className={step.id === job.current_step ? 'captainimport-step is-current' : 'captainimport-step'}>
                  <span>{step.title}</span>
                  <span className="captainimport-step-meta">{t(`status.${step.status}`, { status: step.status })}</span>
                </li>
              ))}
            </ul>
            {(['teams', 'people', 'desks', 'contacts', 'favorites', 'sounds', 'trunks', 'outbound', 'handling', 'inbound', 'voicemail_messages', 'history'] as const).map((key) => {
              const st = job.steps?.find((s) => s.key === key)?.status ?? 'locked';
              const stageStatus = job.steps?.find((s) => s.key === 'stage')?.status ?? 'locked';
              const stageDone = stageStatus === 'done' || stageStatus === 'review';
              const ready =
                stageDone && (st !== 'locked' ||
                (key === 'teams' && ['found', 'stage', 'teams'].includes(job.current_step ?? '')) ||
                (key === 'people' && ['teams', 'people'].includes(job.current_step ?? '')) ||
                (key === 'desks' && ['people', 'desks'].includes(job.current_step ?? '')) ||
                (key === 'contacts' && ['desks', 'contacts'].includes(job.current_step ?? '')) ||
                (key === 'favorites' && ['contacts', 'favorites'].includes(job.current_step ?? '')) ||
                (key === 'sounds' && ['favorites', 'sounds'].includes(job.current_step ?? '')) ||
                (key === 'trunks' && ['sounds', 'trunks'].includes(job.current_step ?? '')) ||
                (key === 'outbound' && ['trunks', 'outbound'].includes(job.current_step ?? '')) ||
                (key === 'handling' && ['outbound', 'handling'].includes(job.current_step ?? '')) ||
                (key === 'inbound' && ['handling', 'inbound'].includes(job.current_step ?? '')) ||
                (key === 'voicemail_messages' && ['inbound', 'voicemail_messages'].includes(job.current_step ?? '')) ||
                (key === 'history' && ['voicemail_messages', 'history', 'golive'].includes(job.current_step ?? '')));
              if (!ready) {
                return null;
              }
              return <IdentityStep key={key} job={job} step={key} onMapped={reload} />;
            })}
            <GoLiveStep job={job} onChanged={reload} />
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
