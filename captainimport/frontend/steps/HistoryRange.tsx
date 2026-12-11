import { useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, useToast } from '@captaincore/ui';

type Plan = {
  range: string;
  backup_date: string;
  choices: { key: string; months: number; from: string }[];
  recordings: { count: number; bytes: number };
  calls: { done?: boolean; copying?: number; kept?: number; with_recording?: number; here?: number } | null;
};

function size(bytes: number): string {
  if (bytes >= 1073741824) {
    return `${(bytes / 1073741824).toFixed(1)} GB`;
  }
  if (bytes >= 1048576) {
    return `${Math.round(bytes / 1048576)} MB`;
  }
  return `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

function day(value: string): string {
  if (value === '') {
    return '';
  }
  const at = new Date(`${value}T00:00:00Z`);
  return Number.isNaN(at.getTime()) ? value : at.toLocaleDateString(undefined, { dateStyle: 'medium', timeZone: 'UTC' });
}

/** How much call history to copy. Calls are read once, at Go live; recordings always come in full. */
export function HistoryRange({ jobId, locked, refresh }: { jobId: string; locked: boolean; refresh: number }) {
  const t = useT('captainimport');
  const toast = useToast();
  const [plan, setPlan] = useState<Plan | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    let stop = false;
    void api('GET', `/api/v1/captainimport/jobs/${jobId}/history`).then((res) => {
      if (!stop && res.ok) {
        setPlan(res.data as Plan);
      }
    });
    return () => {
      stop = true;
    };
  }, [jobId, refresh]);

  async function choose(range: string): Promise<void> {
    setBusy(true);
    try {
      const res = await api('POST', `/api/v1/captainimport/jobs/${jobId}/history`, { range });
      if (!res.ok) {
        toast.error(formatApiError(res.data));
        return;
      }
      setPlan(res.data as Plan);
    } finally {
      setBusy(false);
    }
  }

  if (plan === null) {
    return null;
  }
  const calls = plan.calls;
  return (
    <section className="captainimport-explain" aria-label={t('history.title')}>
      <h3>{t('history.title')}</h3>
      <p className="captainimport-lede">{t('history.lede', { date: day(plan.backup_date) })}</p>
      <div className="captainimport-range" role="radiogroup" aria-label={t('history.title')}>
        {plan.choices.map((choice) => (
          <label key={choice.key} className={`captainimport-range-card${plan.range === choice.key ? ' is-on' : ''}`}>
            <input
              type="radio"
              name="history-range"
              value={choice.key}
              checked={plan.range === choice.key}
              disabled={locked || busy}
              onChange={() => void choose(choice.key)}
            />
            <strong>{t(`history.range.${choice.key}`)}</strong>
            <span>{choice.from === '' ? t('history.from_start') : t('history.from', { date: day(choice.from) })}</span>
          </label>
        ))}
      </div>
      <ul className="captainimport-explain-list">
        <li>
          {plan.recordings.count > 0
            ? t('history.recordings', { n: String(plan.recordings.count), size: size(plan.recordings.bytes) })
            : t('history.no_recordings')}
        </li>
        <li>{t('history.recorded_calls')}</li>
        <li>{t('history.when')}</li>
      </ul>
      {calls?.done ? (
        <Alert tone="success">
          {t('history.copied', { n: String(calls.here ?? calls.kept ?? 0), rec: String(calls.with_recording ?? 0) })}
        </Alert>
      ) : calls?.copying !== undefined ? (
        <Alert tone="info">{t('history.copying', { n: String(calls.copying) })}</Alert>
      ) : null}
    </section>
  );
}
