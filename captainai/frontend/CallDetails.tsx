import { useEffect, useState, type ReactNode } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Modal, Spinner } from '@captaincore/ui';
import { CallConversation, type Turn } from './CallConversation';
import { CallFault, type Fault } from './CallFault';
import { Avatar } from './CallRows';
import { AfterBadge, CallParts, Timeline, useCode, type Part, type TimelineEvent } from './CallStory';
import { QualityDetails, type ShortQuality } from './AgentQuality';
import { clock, when } from './ReportParts';

type Detail = {
  id: string;
  at: string;
  agent: string;
  caller: string;
  called: string;
  caller_name: string;
  topic: string;
  summary: string;
  urgency: string;
  outcome: string;
  reason: string;
  seconds: number;
  history: number;
  after: string;
  after_why: string;
  after_wait: number | null;
  turns: Turn[];
  recording_ms: number | null;
  timeline: TimelineEvent[];
  parts: Part[];
  quality: ShortQuality;
  measured: Record<string, unknown> | null;
  fault: Fault | null;
};

export function Fact({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div>
      <dt>{label}</dt>
      <dd>{children}</dd>
    </div>
  );
}

/** One agent call: who called, what they wanted, how it ended and the conversation. Numbers for technicians are folded away. */
export function CallDetails({ id, onClose }: { id: string; onClose: () => void }) {
  const t = useT('captainai');
  const code = useCode();
  const [call, setCall] = useState<Detail | null>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    void api('GET', `/api/v1/captainai/tenant/agents/calls/${id}`).then((res) => {
      if (res.ok) setCall((res.data as { call: Detail }).call);
      else setFailed(true);
    });
  }, [id]);

  if (!call) {
    return (
      <Modal title={t('calls.details')} size="xl" onClose={onClose}>
        {failed ? <Alert tone="danger">{t('calls.load_failed')}</Alert> : <Spinner block />}
      </Modal>
    );
  }

  const name = call.caller_name || call.caller || t('calls.hidden');
  const to = call.parts.find((p) => p.id === call.id)?.to ?? '';
  const result = call.outcome === 'transfer' ? (to ? t('story.to', { name: to }) : t('outcome.transfer')) : code('reason', call.reason);
  const trouble = call.outcome === 'else' || call.outcome === 'blocked';
  return (
    <Modal title={call.topic || t('calls.details')} size="xl" onClose={onClose}>
      <header className="cai-call__head">
        <Avatar name={call.caller_name} />
        <div className="cai-call__who">
          <strong>{name}</strong>
          <span>
            {[call.caller_name ? call.caller : '', when(call.at), clock(call.seconds)].filter(Boolean).join(' · ')}
          </span>
        </div>
        <div className="cai-call__badges">
          {call.urgency === 'high' ? <Badge tone="bad">{t('calls.urgent')}</Badge> : null}
          <Badge tone={trouble ? 'warn' : 'ok'}>{result}</Badge>
        </div>
      </header>

      {call.fault ? <CallFault fault={call.fault} saved={call.outcome !== 'else'} /> : null}

      <div className="cai-call__columns">
        <div className="cai-call__side">
          <section className="cai-call__summary">
            <h3>{t('label.summary')}</h3>
            <p>{call.summary || t('calls.no_summary')}</p>
          </section>
          <dl className="cai-call__facts">
            <Fact label={t('agent.name')}>{call.agent}</Fact>
            {call.called ? <Fact label={t('calls.dialed')}>{call.called}</Fact> : null}
            <Fact label={t('usage.result')}>{result}</Fact>
            {call.after ? (
              <Fact label={t('after.title')}>
                <AfterBadge after={call.after} why={call.after_why} wait={call.after_wait} />
              </Fact>
            ) : null}
            {call.history > 0 ? <Fact label={t('calls.known')}>{t('calls.history_n', { n: call.history })}</Fact> : null}
          </dl>
          {call.parts.length > 1 ? (
            <section>
              <h3>{t('story.title')}</h3>
              <CallParts parts={call.parts} current={call.id} />
            </section>
          ) : null}
        </div>
        <CallConversation
          turns={call.turns}
          names={{ caller: call.caller_name || t('party.caller'), agent: call.agent }}
          audio={call.recording_ms === null ? null : { url: `/api/v1/captainai/tenant/agents/calls/${call.id}/audio`, ms: call.recording_ms }}
          noAudio={t('talk.not_recorded')}
          noText={t('calls.no_transcript')}
          ending={result}
        />
      </div>

      <details className="cai-call__more">
        <summary>
          <strong>{t('quality.heading')}</strong>
          {call.quality.grade ? <Badge tone={call.quality.grade === 'good' ? 'ok' : call.quality.grade === 'fair' ? 'muted' : 'warn'}>{t(`quality.${call.quality.grade}`)}</Badge> : null}
        </summary>
        <QualityDetails quality={call.quality} measured={call.measured} />
      </details>
      <details className="cai-call__more">
        <summary>
          <strong>{t('timeline.title')}</strong>
          <span>{t('timeline.hint')}</span>
        </summary>
        <Timeline events={call.timeline} />
      </details>
    </Modal>
  );
}
