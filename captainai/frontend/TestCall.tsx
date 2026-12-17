import { useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Modal } from '@captaincore/ui';
import { CallDetails } from './CallDetails';
import { CallFault, type Fault } from './CallFault';
import { useCode } from './CallStory';

export type StartedTest = { agent: string; name: string; number: string; since: number };

type State = { state: 'waiting' | 'talking' | 'ended'; id: string; outcome: string; reason: string; fault: Fault | null };

const EVERY_MS = 2000;
/** The phone rings 30 seconds. After this nobody took the call. */
const ANSWER_MS = 45000;

/** Follows a test call that was started, so a failure is explained right here. */
export function TestCall({ test, onAgain, onClose }: { test: StartedTest; onAgain: () => void; onClose: () => void }) {
  const t = useT('captainai');
  const code = useCode();
  const [now, setNow] = useState<State | null>(null);
  const [missed, setMissed] = useState(false);
  const [open, setOpen] = useState(false);

  useEffect(() => {
    let timer = 0;
    let stop = false;
    const began = Date.now();
    const look = async (): Promise<void> => {
      const res = await api('GET', `/api/v1/captainai/tenant/agents/${test.agent}/test?since=${test.since}&number=${encodeURIComponent(test.number)}`);
      if (stop) return;
      const s = res.ok ? (res.data as State) : null;
      if (s) setNow(s);
      if (s?.state === 'ended') return;
      if ((s?.state ?? 'waiting') === 'waiting' && Date.now() - began > ANSWER_MS) {
        setMissed(true);
        return;
      }
      timer = window.setTimeout(() => void look(), EVERY_MS);
    };
    void look();
    return () => {
      stop = true;
      window.clearTimeout(timer);
    };
  }, [test]);

  if (open && now) return <CallDetails id={now.id} onClose={onClose} />;

  const ended = now?.state === 'ended';
  const bad = ended && (now.outcome === 'else' || now.outcome === 'blocked');
  return (
    <Modal
      title={t('agent.test_title', { name: test.name })}
      size="sm"
      onClose={onClose}
      footer={
        ended || missed ? (
          <>
            {ended ? <Button onClick={() => setOpen(true)}>{t('calls.view_call')}</Button> : null}
            <Button variant="primary" onClick={onAgain}>
              {t('testcall.again')}
            </Button>
          </>
        ) : undefined
      }
    >
      <div role="status">
        {missed ? <Alert tone="warning">{t('testcall.missed', { number: test.number })}</Alert> : null}
        {!missed && !ended ? <p>{now?.state === 'talking' ? t('testcall.talking') : t('testcall.ringing', { number: test.number })}</p> : null}
        {ended && !bad ? <Alert tone="success">{t('testcall.good')}</Alert> : null}
        {ended && now.fault ? <CallFault fault={now.fault} saved={!bad} /> : null}
        {bad && !now.fault ? <Alert tone="danger">{t('testcall.bad', { why: code('reason', now.reason) })}</Alert> : null}
        {bad ? <p className="cai-hint">{t('testcall.fallback')}</p> : null}
      </div>
    </Modal>
  );
}
