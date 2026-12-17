import { useEffect, useRef, useState } from 'react';
import { useT } from '@captaincore/i18n';
import { AudioPlayer, Button, useToast } from '@captaincore/ui';
import { MoodBadge } from './Mood';
import { clock } from './ReportParts';

/** One side speaking. at is in milliseconds from the start of the recording; older agent calls have none. */
export type Turn = { who: string; text: string; at: number | null; mood?: string | null };

/** Seconds played before a sentence, so its first word is never cut off. */
const LEAD = 0.5;

type Props = {
  turns: Turn[];
  names: Record<string, string>;
  /** The recording, or null when there is none. */
  audio: { url: string; ms: number } | null;
  /** Shown in place of the player. */
  noAudio: string;
  noText: string;
  ending?: string;
};

/** The call as a chat: the caller on one side, everybody else on the other. With a recording, a click plays from there. */
export function CallConversation({ turns, names, audio, noAudio, noText, ending }: Props) {
  const t = useT('captainai');
  const toast = useToast();
  const [seek, setSeek] = useState<{ seconds: number; token: number } | null>(null);
  const [now, setNow] = useState<number | null>(null);
  const list = useRef<HTMLOListElement>(null);
  const current = now === null ? -1 : turns.reduce((last, x, i) => (x.at !== null && x.at <= (now + LEAD) * 1000 ? i : last), -1);
  const name = (who: string): string => names[who] ?? who;

  useEffect(() => {
    const box = list.current;
    const item = box?.children[current] as HTMLElement | undefined;
    // Only the conversation scrolls, never the whole window.
    if (box && item) box.scrollTop = item.offsetTop - box.offsetTop - box.clientHeight / 3;
  }, [current]);

  async function copy(): Promise<void> {
    const text = turns.map((x) => `${x.at === null ? '' : `[${clock(x.at / 1000)}] `}${name(x.who)}: ${x.text}`).join('\n');
    try {
      await navigator.clipboard.writeText(text);
      toast.success(t('talk.copied'));
    } catch {
      toast.error(t('talk.copy_failed'));
    }
  }

  return (
    <section className="cai-talk">
      <header className="cai-talk__head">
        <h3>{t('talk.title')}</h3>
        {turns.length > 0 ? (
          <Button variant="ghost" viewOk onClick={() => void copy()}>
            {t('talk.copy')}
          </Button>
        ) : null}
      </header>
      {audio ? <AudioPlayer fetchUrl={audio.url} durationMs={audio.ms} seekRequest={seek} onTime={setNow} onEnded={() => setNow(null)} /> : <p className="cai-hint">{noAudio}</p>}
      {turns.length === 0 ? (
        <p className="cai-hint">{noText}</p>
      ) : (
        <ol className="cai-talk__list" ref={list}>
          {turns.map((x, i) => {
            const at = x.at;
            const said = (
              <>
                <span className="cai-talk__who">
                  {name(x.who)}
                  {at !== null ? <time>{clock(at / 1000)}</time> : null}
                </span>
                <span className="cai-talk__text">{x.text}</span>
                {x.mood === 'negative' || x.mood === 'positive' ? (
                  <span className="cai-talk__mood">
                    <MoodBadge mood={x.mood} />
                  </span>
                ) : null}
              </>
            );
            return (
              <li key={i} className={`${x.who === 'caller' ? 'is-caller' : 'is-agent'}${i === current ? ' is-current' : ''}`}>
                {audio && at !== null ? (
                  <button type="button" className="cai-talk__bubble ax-view-ok" title={t('talk.play_from', { time: clock(at / 1000) })} onClick={() => setSeek({ seconds: Math.max(0, at / 1000 - LEAD), token: Date.now() })}>
                    {said}
                  </button>
                ) : (
                  <div className="cai-talk__bubble">{said}</div>
                )}
              </li>
            );
          })}
          {ending ? <li className="is-event">{ending}</li> : null}
        </ol>
      )}
    </section>
  );
}
