import { useEffect, useRef, useState, type ReactNode } from 'react';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Modal } from '@captaincore/ui';
import { EMPTY_CHECK, nextCheck, readAudio, verdict, type AudioCheck, type RowState } from './audioCheck';
import { usePortalPhone } from './PortalPhone';

type Stage = 'starting' | 'calling' | 'talking' | 'ended' | 'failed';

/** Calls the echo test and shows whether sound works from and to the phone system. */
export function PortalAudioTest({ code, onClose }: { code: string; onClose: () => void }) {
  const t = useT('portal');
  const phone = usePortalPhone();
  const phoneRef = useRef(phone);
  phoneRef.current = phone;
  const [stage, setStage] = useState<Stage>('starting');
  const [legId, setLegId] = useState('');
  const [check, setCheck] = useState<AudioCheck>(EMPTY_CHECK);
  const [skipped, setSkipped] = useState(false);
  const legRef = useRef('');
  const askedRef = useRef(false);
  const dialedRef = useRef(false);
  const closedRef = useRef(false);

  useEffect(() => {
    closedRef.current = false;
    return () => {
      closedRef.current = true;
      if (legRef.current) {
        void phoneRef.current.hangupCall(legRef.current);
      }
    };
  }, []);

  // Start the phone when needed, then call once.
  useEffect(() => {
    if (stage !== 'starting') {
      return;
    }
    if (phone.status === 'offline') {
      if (!askedRef.current) {
        askedRef.current = true;
        void phone.enable();
      }
      return;
    }
    if (phone.status !== 'registered' || dialedRef.current) {
      return;
    }
    dialedRef.current = true;
    setStage('calling');
    void phone.dial(code, { test: true }).then((id) => {
      if (!id) {
        setStage('failed');
        return;
      }
      if (closedRef.current) {
        void phoneRef.current.hangupCall(id);
        return;
      }
      legRef.current = id;
      setLegId(id);
    });
  }, [phone, stage, code]);

  const line = phone.calls.find((c) => c.id === legId);
  const connected = line !== undefined && !line.dialing;
  useEffect(() => {
    if (legId === '') {
      return;
    }
    if (line === undefined) {
      legRef.current = '';
      setStage((s) => (s === 'talking' ? 'ended' : s === 'calling' ? 'failed' : s));
    } else if (connected) {
      setStage('talking');
    }
  }, [legId, line === undefined, connected]);

  useEffect(() => {
    if (stage !== 'talking') {
      return;
    }
    const since = Date.now();
    let stop = false;
    const id = window.setInterval(() => {
      void phoneRef.current.audioStats(legId).then((rows) => {
        if (!stop && rows) {
          setCheck((prev) => nextCheck(prev, readAudio(rows), Date.now() - since));
        }
      });
    }, 400);
    return () => {
      stop = true;
      window.clearInterval(id);
    };
  }, [stage, legId]);

  function again(): void {
    askedRef.current = false;
    dialedRef.current = false;
    legRef.current = '';
    setLegId('');
    setCheck(EMPTY_CHECK);
    setSkipped(false);
    setStage('starting');
  }

  const blocked = stage === 'starting' && phone.status === 'offline' && phone.error !== '';
  const over = stage === 'ended' || stage === 'failed' || blocked;
  const result = verdict(check);
  const started = stage === 'talking' || stage === 'ended';

  return (
    <Modal
      title={t('audio.title')}
      size="sm"
      onClose={onClose}
      footer={
        <>
          {over ? (
            <Button variant="primary" onClick={again}>{t('audio.again')}</Button>
          ) : stage === 'talking' && !skipped ? (
            <Button
              onClick={() => {
                setSkipped(true);
                void phone.sendDtmf('1');
              }}
            >
              {t('audio.skip')}
            </Button>
          ) : null}
          <Button viewOk onClick={onClose}>{over ? t('audio.close') : t('audio.stop')}</Button>
        </>
      }
    >
      <div className="portal-audio-test">
        <p className="portal-audio-lede">{t(stage === 'talking' ? 'audio.speak' : 'audio.lede')}</p>
        {blocked ? (
          <Alert tone="danger">
            {t(['mic_denied', 'mic_missing', 'other_tab', 'needs_apply'].includes(phone.error) ? `phone.${phone.error}` : 'phone.session_failed')}
          </Alert>
        ) : null}
        {stage === 'failed' ? <Alert tone="danger">{t('audio.failed', { code })}</Alert> : null}
        {!started && !over ? <p role="status">{t(stage === 'starting' ? 'audio.starting' : 'audio.calling')}</p> : null}
        {started ? (
          <>
            <ul className="portal-audio-rows">
              {check.mic !== 'unknown' ? (
                <Row label={t('audio.mic')} state={check.mic} text={t(check.mic === 'ok' ? 'audio.mic_ok' : 'audio.mic_wait')}>
                  <span className="portal-audio-meter" aria-hidden="true">
                    <span style={{ width: `${stage === 'talking' ? Math.min(100, Math.round(Math.sqrt(check.micLevel) * 130)) : 0}%` }} />
                  </span>
                </Row>
              ) : null}
              <Row label={t('audio.up')} state={check.up} text={t(`audio.state_${check.up}`)} />
              <Row label={t('audio.down')} state={check.down} text={t(`audio.state_${check.down}`)} />
            </ul>
            {check.delayMs !== null ? <p className="portal-audio-delay">{t('audio.delay', { ms: String(check.delayMs) })}</p> : null}
            {result !== 'checking' ? (
              <Alert tone={result === 'good' ? 'success' : result === 'mic' ? 'warning' : 'danger'}>{t(`audio.result_${result}`)}</Alert>
            ) : stage === 'ended' ? (
              <Alert tone="warning">{t('audio.result_short')}</Alert>
            ) : null}
          </>
        ) : null}
      </div>
    </Modal>
  );
}

function Row({ label, state, text, children }: { label: string; state: RowState; text: string; children?: ReactNode }) {
  return (
    <li className={`portal-audio-row is-${state}`}>
      <span className="portal-audio-label">{label}</span>
      {children}
      <span className="portal-audio-state">{text}</span>
    </li>
  );
}
