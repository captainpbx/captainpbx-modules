import { useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Modal, Spinner } from '@captaincore/ui';
import { QualityDetails, type ShortQuality } from './AgentQuality';

type Detail = { agent: string; caller: string; called: string; caller_name: string; topic: string; summary: string; transcript: string; history: number; quality: ShortQuality; measured: Record<string, unknown> | null };

/** One agent call with everything that was said. */
export function CallDetails({ id, onClose }: { id: string; onClose: () => void }) {
  const t = useT('captainai');
  const [call, setCall] = useState<Detail | null>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    void api('GET', `/api/v1/captainai/tenant/agents/calls/${id}`).then((res) => {
      if (res.ok) setCall((res.data as { call: Detail }).call);
      else setFailed(true);
    });
  }, [id]);

  return (
    <Modal title={call?.topic || t('calls.details')} size="lg" onClose={onClose}>
      {failed ? <Alert tone="danger">{t('calls.load_failed')}</Alert> : null}
      {!call && !failed ? <Spinner block /> : null}
      {call ? (
        <>
          <p className="cai-hint">
            {[call.agent, [call.caller_name, call.caller].filter(Boolean).join(' · ') || t('calls.hidden'), call.called ? t('calls.called_n', { n: call.called }) : '', call.history > 0 ? t('calls.history_n', { n: call.history }) : ''].filter(Boolean).join(' — ')}
          </p>
          <h3>{t('label.summary')}</h3>
          <p className="cai-call-summary">{call.summary || '—'}</p>
          <h3>{t('quality.title')}</h3>
          <QualityDetails quality={call.quality} measured={call.measured} />
          <h3>{t('calls.transcript')}</h3>
          {call.transcript ? <pre className="cai-full">{call.transcript}</pre> : <p className="cai-hint">{t('calls.no_transcript')}</p>}
        </>
      ) : null}
    </Modal>
  );
}
