import { useCallback, useEffect, useRef, useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Confirm, Field, Fields, Modal, Spinner } from '@captaincore/ui';
import { call, fmtLocal, resultLabel, type Options, type ReminderType } from './remindTypes';

type Status = {
  state: string;
  result: string;
  keys: string;
  answered: boolean;
  amd: string;
  dial_status: string;
  seconds: number;
  linkedid: string;
  cdr: { source: string; destination: string; direction: string; disposition: string; billsec: number; closed: boolean; recorded: boolean } | null;
};

type Readiness = {
  ready: boolean;
  live: boolean;
  checks: { key: string; status: 'ok' | 'warning' | 'error'; detail: string }[];
  last_test: { result: string; keys: string; answered: boolean; at: string; number: string } | null;
};

type Step = { key: string; state: 'todo' | 'now' | 'done' | 'fail'; text: string };

/**
 * Places a real call with example details and shows each stage as it happens: dialling, answered,
 * keys, result, and the call record in Call Analytics. Used in the wizard and in the test panel.
 */
export function TestCallRunner({ body, canCall, onFinished }: { body: Record<string, unknown>; canCall: boolean; onFinished?: () => void }) {
  const t = useT('captainremind');
  const [kind, setKind] = useState<'extension' | 'pstn'>('extension');
  const [number, setNumber] = useState('');
  const [status, setStatus] = useState<Status | null>(null);
  const [running, setRunning] = useState(false);
  const [error, setError] = useState('');
  const stop = useRef(false);

  useEffect(() => () => {
    stop.current = true;
  }, []);

  async function start(): Promise<void> {
    setRunning(true);
    setError('');
    setStatus(null);
    stop.current = false;
    try {
      const res = await call<{ attempt_id: string }>('POST', '/api/v1/captainremind/types/test-call', { ...body, number, dial_kind: kind });
      for (let i = 0; i < 80 && !stop.current; i++) {
        await new Promise((r) => window.setTimeout(r, 2000));
        const st = await call<Status>('GET', `/api/v1/captainremind/types/test-call/${res.attempt_id}`);
        setStatus(st);
        // Keep polling briefly after the call ends so the call record can arrive.
        if (st.state === 'done' && (st.cdr?.closed || i > 70 || st.linkedid === '')) {
          break;
        }
      }
      onFinished?.();
    } catch (e) {
      const fields = (e as Error & { fields?: Record<string, string[]> }).fields;
      setError(fields?.voice ? t('voice.not_ready') : fields?.number ? t('test.bad_number', { reason: fields.number.join(', ') }) : (e as Error).message);
    } finally {
      setRunning(false);
    }
  }

  const s = status;
  const done = s?.state === 'done';
  const steps: Step[] = [
    { key: 'dial', state: !s ? (running ? 'now' : 'todo') : 'done', text: t('test.step.dial') },
    {
      key: 'answer',
      state: !s ? 'todo' : s.answered ? 'done' : done ? 'fail' : 'now',
      text: s?.answered ? t(s.amd === 'machine' ? 'test.step.answered_machine' : 'test.step.answered') : done ? t('test.step.not_answered', { status: resultLabel(t, s?.result ?? '') }) : t('test.step.answer'),
    },
    {
      key: 'keys',
      state: !s?.answered ? 'todo' : s.keys ? 'done' : done ? 'fail' : 'now',
      text: s?.keys ? t('test.step.keys_pressed', { keys: s.keys }) : t('test.step.keys'),
    },
    {
      key: 'result',
      state: !done ? 'todo' : s?.answered && s.result !== 'machine' ? 'done' : 'fail',
      text: done ? t('test.step.result_is', { result: resultLabel(t, s?.result ?? '') }) : t('test.step.result'),
    },
    {
      key: 'cdr',
      state: !done ? 'todo' : s?.cdr?.closed ? 'done' : s?.linkedid ? 'now' : 'fail',
      text: s?.cdr
        ? t('test.step.cdr_row', { source: s.cdr.source, destination: s.cdr.destination, disposition: s.cdr.disposition, seconds: s.cdr.billsec })
        + (s.cdr.recorded ? ` ${t('test.step.recorded')}` : '')
        : t('test.step.cdr'),
    },
  ];

  return (
    <div>
      <Fields compact>
        <Field name="test_kind" label={t('field.test_kind')} help={t('help.test_kind')}>
          <select value={kind} onChange={(e) => setKind(e.target.value as 'extension' | 'pstn')}>
            <option value="extension">{t('test.kind.extension')}</option>
            <option value="pstn">{t('test.kind.pstn')}</option>
          </select>
        </Field>
        <Field name="test_number" label={t('field.test_number')} help={t('help.test_number')}>
          <input value={number} inputMode="tel" placeholder={kind === 'extension' ? '1001' : '07700 900123'} onChange={(e) => setNumber(e.target.value)} />
        </Field>
      </Fields>
      <div className="rm-inline">
        <Button variant="primary" type="button" busy={running} disabled={number.trim() === '' || !canCall} onClick={() => void start()}>
          {status ? t('action.call_again') : t('action.call_me')}
        </Button>
        <span className="rm-muted">{t('test.hint')}</span>
      </div>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {running || status ? (
        <ol className="rm-steps" aria-live="polite">
          {steps.map((st) => (
            <li key={st.key} className={`rm-steps__item is-${st.state}`}>
              <span className="rm-steps__mark" aria-hidden="true">
                {st.state === 'done' ? '✓' : st.state === 'fail' ? '!' : st.state === 'now' ? '…' : ''}
              </span>
              <span>{st.text}</span>
            </li>
          ))}
        </ol>
      ) : null}
    </div>
  );
}

type Props = {
  options: Options;
  type: ReminderType;
  onClose: () => void;
  onChanged: (type: ReminderType) => void;
};

/** Before going live: readiness checklist, a real test call, then the switch to live. */
export function TestPanel({ options, type, onClose, onChanged }: Props) {
  const t = useT('captainremind');
  const [ready, setReady] = useState<Readiness | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [confirm, setConfirm] = useState(false);

  const load = useCallback(async () => {
    try {
      setReady(await call<Readiness>('GET', `/api/v1/captainremind/types/${type.id}/readiness`));
    } catch (e) {
      setError((e as Error).message);
    }
  }, [type.id]);

  useEffect(() => {
    void load();
  }, [load]);

  async function setLive(live: boolean): Promise<void> {
    setBusy(true);
    setConfirm(false);
    try {
      const res = await call<{ type: ReminderType }>('POST', `/api/v1/captainremind/types/${type.id}/live`, { live });
      onChanged(res.type);
      await load();
    } catch (e) {
      setError((e as Error).message);
    } finally {
      setBusy(false);
    }
  }

  const tested = ready?.checks.find((c) => c.key === 'test_call')?.status === 'ok';
  const live = ready?.live ?? !type.paused;

  const footer = (
    <>
      <Button type="button" variant="secondary" onClick={onClose}>
        {t('action.close')}
      </Button>
      {live ? (
        <Button type="button" variant="secondary" busy={busy} disabled={!options.can.admin} onClick={() => void setLive(false)}>
          {t('action.back_to_testing')}
        </Button>
      ) : (
        <Button variant="primary" type="button" busy={busy} disabled={!options.can.admin || !ready?.ready} onClick={() => (tested ? void setLive(true) : setConfirm(true))}>
          {t('action.go_live')}
        </Button>
      )}
    </>
  );

  return (
    <Modal title={t('testpanel.title', { name: type.name })} eyebrow={live ? t('state.live') : t('state.testing')} hint={t('testpanel.hint')} size="lg" onClose={onClose} footer={footer}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {live ? <Alert tone="success">{t('testpanel.is_live')}</Alert> : <Alert tone="info">{t('testpanel.is_testing')}</Alert>}

      <h4 className="rm-section-title">{t('testpanel.checks')}</h4>
      {!ready ? (
        <Spinner block />
      ) : (
        <ul className="rm-checks">
          {ready.checks.map((c) => (
            <li key={c.key} className={`rm-checks__item is-${c.status}`}>
              <span className="rm-steps__mark" aria-hidden="true">
                {c.status === 'ok' ? '✓' : c.status === 'error' ? '✗' : '!'}
              </span>
              <span>
                <strong>{t(`check.${c.key}`)}</strong> {t(`check.${c.key}.${c.status}`, { detail: c.detail })}
              </span>
            </li>
          ))}
        </ul>
      )}
      {ready?.last_test ? (
        <p className="rm-muted">
          {t('testpanel.last_test', {
            when: fmtLocal(ready.last_test.at, options.settings.timezone),
            number: ready.last_test.number,
            result: resultLabel(t, ready.last_test.result),
            keys: ready.last_test.keys || '—',
          })}
        </p>
      ) : null}

      <h4 className="rm-section-title">{t('testpanel.call')}</h4>
      <p className="rm-muted">{t('testpanel.call_lede')}</p>
      <ul className="rm-muted">
        {type.keys.map((k) => (
          <li key={k.key}>{t('testpanel.try_key', { key: k.key, label: k.label })}</li>
        ))}
      </ul>
      <TestCallRunner body={{ type_id: type.id }} canCall={options.can.admin} onFinished={() => void load()} />

      {confirm ? (
        <Confirm
          title={t('confirm.go_live_untested.title')}
          body={t('confirm.go_live_untested.body')}
          confirmLabel={t('action.go_live')}
          onCancel={() => setConfirm(false)}
          onConfirm={() => void setLive(true)}
        />
      ) : null}
    </Modal>
  );
}
