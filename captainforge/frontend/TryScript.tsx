import { useState, type FormEvent } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, EmptyState, Field, Fields } from '@captaincore/ui';
import { withAnswer, type Form, type LogRow, type RunResult } from './items';

function Steps({ log }: { log: LogRow[] }) {
  const t = useT('captainforge');
  return (
    <ol className="fg-log">
      {log.map((row, i) => (
        <li key={i} className={`is-${row.kind}`}>
          <span>{t('try.ms', { ms: row.ms })}</span>
          <span>
            <b>{t(`log.${row.kind}`)}</b> {row.text}
          </span>
        </li>
      ))}
    </ol>
  );
}

function Outcome({ run }: { run: RunResult }) {
  const t = useT('captainforge');
  if (run.state === 'ok') {
    return run.result === '' ? <Badge tone="warn">{t('try.empty')}</Badge> : <Badge tone="ok">{t('try.answer', { answer: run.result })}</Badge>;
  }
  return <Badge tone={run.state === 'hangup' ? 'muted' : 'bad'}>{t(run.state === 'hangup' ? 'try.hangup' : 'step.failed')}</Badge>;
}

type Props = { id: string | null; form: Form; onAnswer: (results: string[]) => void };

/** Runs what is on the screen, without a call and without saving. */
export function TryScript({ id, form, onAnswer }: Props) {
  const t = useT('captainforge');
  const [caller, setCaller] = useState('2125550147');
  const [digits, setDigits] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [run, setRun] = useState<RunResult | null>(null);
  const added = run?.state === 'ok' ? withAnswer(form.results, run.result) : null;
  const values = Object.entries(run?.values ?? {});

  async function start(event: FormEvent): Promise<void> {
    event.preventDefault();
    setBusy(true);
    setError(null);
    const { results: _results, ...rest } = form;
    const res = await api('POST', '/api/v1/captainforge/agi/try', { ...rest, id: id ?? '', caller, digits });
    setBusy(false);
    setRun(res.ok ? (res.data as unknown as RunResult) : null);
    setError(res.ok ? null : formatApiError(res.data, t('error.try')));
  }

  return (
    <section className="ax-panel">
      <h2>{t('try.title')}</h2>
      <p className="fg-note">{t('try.note')}</p>
      <form onSubmit={(e) => void start(e)}>
        <Fields compact>
          <Field name="caller" label={t('try.caller')} help={t('try.caller_help')}>
            <input inputMode="tel" maxLength={40} value={caller} onChange={(e) => setCaller(e.target.value)} />
          </Field>
          {form.way === 'web' ? null : (
            <Field name="digits" label={t('try.digits')} help={t('try.digits_help')}>
              <input maxLength={80} pattern="[0-9*#]*" value={digits} onChange={(e) => setDigits(e.target.value)} />
            </Field>
          )}
        </Fields>
        <div className="fg-actions">
          <Button type="submit" variant="primary" busy={busy}>{t(busy ? 'try.running' : 'try.run')}</Button>
        </div>
      </form>
      <div aria-live="polite">
        {error ? <Alert tone="danger">{error}</Alert> : null}
        {run ? (
          <div className="fg-outcome">
            <p>
              <Outcome run={run} /> <span className="fg-note">{t('try.ms', { ms: run.ms })}</span>
            </p>
            {run.reason ? <p>{run.reason}</p> : null}
            {run.state === 'ok' && run.result === '' ? <p className="fg-note">{t('try.empty_note')}</p> : null}
            {run.refused > 0 ? <p>{t('try.refused')}</p> : null}
            {added ? <Button onClick={() => onAnswer(added)}>{t('try.add', { answer: run.result })}</Button> : null}
            {values.length > 0 ? (
              <>
                <p className="fg-label">{t('try.values')}</p>
                <ul className="fg-plain">
                  {values.map(([name, value]) => (
                    <li key={name}><code>{`{${name}}`}</code> {value}</li>
                  ))}
                </ul>
              </>
            ) : null}
            {run.log.length > 0 ? (
              <details className="fg-more" open={run.state !== 'ok' || undefined}>
                <summary>{t('try.log')}</summary>
                <Steps log={run.log} />
              </details>
            ) : null}
          </div>
        ) : null}
      </div>
    </section>
  );
}

/** What the script answered in real calls. */
export function LastCalls({ id }: { id: string }) {
  const t = useT('captainforge');
  const [runs, setRuns] = useState<RunResult[] | null>(null);
  const [busy, setBusy] = useState(false);

  async function load(): Promise<void> {
    setBusy(true);
    const res = await api('GET', `/api/v1/captainforge/agi/${id}/runs`);
    setBusy(false);
    setRuns(res.ok ? ((res.data.runs ?? []) as RunResult[]) : []);
  }

  return (
    <section className="ax-panel">
      <header className="fg-head">
        <h2>{t('calls.title')}</h2>
        <Button viewOk busy={busy} onClick={() => void load()}>{t(runs ? 'calls.again' : 'action.show')}</Button>
      </header>
      <p className="fg-note">{t('calls.note')}</p>
      {runs?.length === 0 ? <EmptyState title={t('calls.empty')}>{t('calls.empty_hint')}</EmptyState> : null}
      {runs?.length ? (
        <ul className="fg-plain fg-runs">
          {runs.map((run, i) => (
            <li key={`${run.at}-${i}`}>
              <details className="fg-more">
                <summary>
                  <span>{run.at ? new Date(run.at * 1000).toLocaleTimeString() : ''}</span>
                  <span>{run.caller}</span>
                  <Outcome run={run} />
                  <span className="fg-note">{t('try.ms', { ms: run.ms })}</span>
                </summary>
                {run.reason ? <p>{run.reason}</p> : null}
                <Steps log={run.log} />
              </details>
            </li>
          ))}
        </ul>
      ) : null}
    </section>
  );
}
