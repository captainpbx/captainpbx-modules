import { useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, Modal, Spinner } from '@captaincore/ui';
import { CallConversation } from './CallConversation';
import { Fact } from './CallDetails';
import { Avatar } from './CallRows';
import { MoodBadge } from './Mood';
import { clock, when } from './ReportParts';

export type Party = { number?: string; name?: string };

type Detail = {
  conversation: { kind: string; sentiment_overall: string | null; party_a: Party; party_b: Party; audio_url: string | null; usage_seconds: number; created_at: string | null; has_transcript: boolean };
  summary: string;
  utterances: Array<{ start: number; text: string; sentiment: string | null; role: string }>;
};

export const partyName = (p: Party): string => (p.name ?? '').trim() || (p.number ?? '').trim();

/** Name and number in one line, without saying the same thing twice. */
export const partyText = (p: Party): string => [...new Set([(p.name ?? '').trim(), (p.number ?? '').trim()])].filter(Boolean).join(' · ');

/** One transcribed call or voicemail: who, the summary, the recording and what was said. */
export function TranscriptDetails({ id, onClose }: { id: string; onClose: () => void }) {
  const t = useT('captainai');
  const [detail, setDetail] = useState<Detail | null>(null);
  const [failed, setFailed] = useState(false);
  const url = `/api/v1/captainai/tenant/conversations/${id}`;

  useEffect(() => {
    void api('GET', url).then((res) => {
      if (res.ok) setDetail(res.data as Detail);
      else setFailed(true);
    });
  }, [url]);

  if (!detail) {
    return (
      <Modal title={t('kind.call')} size="xl" onClose={onClose}>
        {failed ? <Alert tone="danger">{t('toast.open_failed')}</Alert> : <Spinner block />}
      </Modal>
    );
  }
  const c = detail.conversation;
  const voicemail = c.kind === 'voicemail';
  const other = voicemail ? 'mailbox' : 'callee';
  return (
    <Modal title={t(`kind.${voicemail ? 'voicemail' : 'call'}`)} size="xl" onClose={onClose}>
      <header className="cai-call__head">
        <Avatar name={c.party_a.name ?? ''} />
        <div className="cai-call__who">
          <strong>{partyName(c.party_a) || t('calls.hidden')}</strong>
          <span>{[c.party_a.name ? c.party_a.number : '', c.created_at ? when(c.created_at) : '', clock(c.usage_seconds)].filter(Boolean).join(' · ')}</span>
        </div>
        <div className="cai-call__badges">
          <MoodBadge mood={c.sentiment_overall} />
        </div>
      </header>
      <div className="cai-call__columns">
        <div className="cai-call__side">
          <section className="cai-call__summary">
            <h3>{t('label.summary')}</h3>
            <p>{detail.summary || t('transcripts.no_summary')}</p>
          </section>
          <dl className="cai-call__facts">
            <Fact label={t('party.caller')}>{partyText(c.party_a) || t('calls.hidden')}</Fact>
            <Fact label={t(`party.${other}`)}>{partyText(c.party_b) || '—'}</Fact>
            <Fact label={t('col.duration')}>{clock(c.usage_seconds)}</Fact>
          </dl>
          {c.has_transcript ? (
            <div className="cai-call__files">
              <Button viewOk onClick={() => window.location.assign(`${url}/transcript.pdf`)}>
                {t('transcripts.pdf')}
              </Button>
              <Button viewOk variant="ghost" onClick={() => window.location.assign(`${url}/transcript.json`)}>
                {t('transcripts.json')}
              </Button>
            </div>
          ) : null}
        </div>
        <CallConversation
          turns={detail.utterances.map((u) => ({ who: u.role, text: u.text, at: Math.round(u.start * 1000), mood: u.sentiment }))}
          names={{ caller: partyName(c.party_a) || t('party.caller'), callee: partyName(c.party_b) || t('party.callee'), mailbox: partyName(c.party_b) || t('party.mailbox') }}
          audio={c.audio_url ? { url: c.audio_url, ms: c.usage_seconds * 1000 } : null}
          noAudio={t('transcripts.no_audio')}
          noText={t('empty.transcript')}
        />
      </div>
    </Modal>
  );
}
