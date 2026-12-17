import { useEffect, useMemo, useRef, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { askFirst, Alert, Button, Page, usePageLoading, useToast, useViewOnly } from '@captaincore/ui';
import { PlanStep } from './steps/PlanStep';
import { GoLiveStep } from './steps/GoLiveStep';
import { IdentityStep } from './steps/IdentityStep';
import { SourceStep } from './steps/SourceStep';
import { StepRail } from './steps/StepRail';
import './captainimport.css';

export const routePath = '/captain-import';

type StepRow = {
  key: string;
  status: string;
  error?: string | null;
  counts?: { items?: number } | null;
};

type Job = {
  id: string;
  status: string;
  source_kind?: string | null;
  current_step: string | null;
  created_at?: string | null;
  steps?: StepRow[];
  target_kinds?: string[];
  settings?: {
    ssh?: { host?: string; pulled_at?: string; confirmed?: boolean };
    apply_pending?: boolean;
    commit?: boolean;
    retention_until?: string;
  } | null;
};

const REVIEW = [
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

export function CaptainImportPage() {
  const t = useT('captainimport');
  const toast = useToast();
  const viewOnly = useViewOnly();
  const [loading, finishLoading] = usePageLoading();
  const [error, setError] = useState<string | null>(null);
  const [job, setJob] = useState<Job | null>(null);
  // The import on screen, so its Go live result stays visible after it finishes.
  const shown = useRef<string | null>(null);
  // A saved step the reviewer opened from the step list; null follows the import's current step.
  const [viewKey, setViewKey] = useState<string | null>(null);

  async function reload(): Promise<void> {
    const list = await api('GET', '/api/v1/captainimport/jobs');
    if (!list.ok) {
      throw new Error(t('error.start'));
    }
    const jobs = (list.data.jobs ?? []) as Job[];
    const open = jobs.find((row) => row.status === 'open' || row.status === 'running');
    if (open) {
      const full = await api('GET', `/api/v1/captainimport/jobs/${open.id}`);
      if (!full.ok) {
        throw new Error(t('error.start'));
      }
      shown.current = open.id;
      setJob(full.data.job as Job);
      return;
    }
    const last = shown.current !== null ? jobs.find((row) => row.id === shown.current && row.status === 'finished') : undefined;
    if (last) {
      const full = await api('GET', `/api/v1/captainimport/jobs/${last.id}`);
      if (full.ok) {
        setJob(full.data.job as Job);
        return;
      }
    }
    shown.current = null;
    setJob(null);
  }

  async function resetImport(): Promise<void> {
    if (!job || viewOnly) {
      return;
    }
    if (!(await askFirst(t('confirm.reset'), { label: t('action.reset') }))) {
      return;
    }
    const id = job.id;
    setJob(null);
    setError(null);
    const res = await api('POST', `/api/v1/captainimport/jobs/${id}/reset`, {});
    if (!res.ok) {
      toast.error(formatApiError(res.data));
      await reload().catch(() => undefined);
    }
  }

  useEffect(() => {
    void reload()
      .catch((e: Error) => setError(e.message))
      .finally(() => finishLoading());
  }, [finishLoading]);

  const reviewSteps = ['plan', ...REVIEW, 'golive'];
  const planKey = job ? `captainimport.plan.${job.id}` : '';
  const [planSeenTick, setPlanSeenTick] = useState(0);
  const planSeen = useMemo(() => planKey !== '' && window.localStorage.getItem(planKey) === '1', [planKey, planSeenTick]);
  const stageStatus = job?.steps?.find((step) => step.key === 'stage')?.status ?? 'locked';
  const foundStatus = job?.steps?.find((step) => step.key === 'found')?.status ?? 'locked';
  const reading = ['queued', 'running'].includes(foundStatus) || ['queued', 'running'].includes(stageStatus);
  const failed = job?.steps?.find((step) => (step.key === 'found' || step.key === 'stage') && step.status === 'failed');
  const committing = job?.settings?.commit === true && job.status !== 'finished';
  const finished = job?.status === 'finished';
  const ready = stageStatus === 'done' || stageStatus === 'review';
  const currentKey = committing || finished
    ? 'golive'
    : ready
      ? reviewSteps.includes(job?.current_step ?? '') && job?.current_step !== 'teams'
        ? (job?.current_step as string)
        : planSeen
          ? 'teams'
          : 'plan'
      : '';
  const currentIndex = Math.max(0, reviewSteps.indexOf(currentKey));
  const openKey = viewKey !== null && !committing && !finished && reviewSteps.indexOf(viewKey) < currentIndex ? viewKey : currentKey;
  const openIndex = Math.max(0, reviewSteps.indexOf(openKey));

  useEffect(() => {
    setViewKey(null);
  }, [job?.current_step, job?.id]);

  useEffect(() => {
    if (!reading && !committing) {
      return;
    }
    const timer = window.setInterval(() => {
      void reload().catch(() => undefined);
    }, 3000);
    return () => window.clearInterval(timer);
  }, [reading, committing]);

  const stepPanel =
    openKey === 'plan' && job ? (
      <PlanStep
        jobId={job.id}
        position={{ n: 1, total: reviewSteps.length }}
        seen={planSeen}
        onContinue={() => {
          window.localStorage.setItem(planKey, '1');
          setPlanSeenTick((n) => n + 1);
          setViewKey(null);
        }}
      />
    ) : openKey === 'golive' ? (
      <GoLiveStep job={job as Job} onChanged={reload} />
    ) : openKey !== '' && job ? (
      <IdentityStep
        key={openKey}
        job={job}
        step={openKey as (typeof REVIEW)[number]}
        onMapped={reload}
        position={{ n: openIndex + 1, total: reviewSteps.length }}
      />
    ) : null;

  const rail = job ? (
    <StepRail
      steps={reviewSteps.map((key, i) => {
        const row = job.steps?.find((s) => s.key === key);
        const status = row?.status ?? 'locked';
        const state =
          key === 'plan'
            ? planSeen || currentIndex > 0
              ? 'done'
              : 'current'
            : key === 'golive'
            ? finished
              ? 'done'
              : committing
                ? 'working'
                : i === currentIndex
                  ? 'current'
                  : 'upcoming'
            : status === 'done' || status === 'done_with_errors' || status === 'skipped'
              ? status === 'done_with_errors'
                ? 'errors'
                : 'done'
              : ['queued', 'running', 'undoing'].includes(status)
                ? 'working'
                : i === currentIndex
                  ? 'current'
                  : i < currentIndex
                    ? 'done'
                    : 'upcoming';
        return {
          key,
          title: t(`step.${key}`),
          state,
          count: typeof row?.counts?.items === 'number' ? row.counts.items : null,
          canOpen: !committing && !finished && i <= currentIndex,
        };
      })}
      open={openKey}
      onOpen={(key) => setViewKey(key === currentKey ? null : key)}
    />
  ) : null;

  return (
    <Page
      title={t('page.title')}
      actions={
        job && !loading ? (
          job.status === 'finished' ? (
            <Button
              variant="secondary"
              onClick={() => {
                shown.current = null;
                setJob(null);
              }}
            >
              {t('action.new_import')}
            </Button>
          ) : (
            <Button variant="secondary" disabled={viewOnly} onClick={() => void resetImport()}>
              {t('action.reset')}
            </Button>
          )
        ) : undefined
      }
    >
      <div className="captainimport-page">
        {error ? <Alert tone="danger">{error}</Alert> : null}
        {loading ? null : (committing || finished) && job ? (
          <div className="ci-shell">
            {rail}
            <div className="ci-shell-main">{stepPanel}</div>
          </div>
        ) : reading || failed ? (
          <section className="ci-start-card ci-start-upload">
            <h3>{t('land.reading_title')}</h3>
            <p className="ci-lede">{failed ? t('land.failed') : t('land.reading_body')}</p>
            {failed ? null : (
              <div className="captainimport-bar is-large is-busy" role="progressbar">
                <span />
              </div>
            )}
            {failed?.error ? <Alert tone="danger">{failed.error}</Alert> : null}
          </section>
        ) : ready && job ? (
          <div className="ci-shell">
            {rail}
            <div className="ci-shell-main">
              {viewKey !== null && openKey !== currentKey ? (
                <div className="ci-banner is-info">
                  <div className="ci-banner-text">
                    <strong>{t('rail.viewing_saved')}</strong>
                  </div>
                  <div className="ci-banner-actions">
                    <Button variant="secondary" onClick={() => setViewKey(null)}>
                      {t('rail.back_to_current', { step: t(`step.${currentKey}`) })}
                    </Button>
                  </div>
                </div>
              ) : null}
              {stepPanel}
            </div>
          </div>
        ) : (
          <SourceStep job={job} onStarted={(next) => setJob(next)} />
        )}
      </div>
    </Page>
  );
}
