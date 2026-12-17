import { useT } from '@captaincore/i18n';
import { Badge } from '@captaincore/ui';

export type Part = { id: string; at: string; agent: string; outcome: string; to: string; reason: string; seconds: number; after: string; after_why: string; after_wait: number | null };
export type TimelineEvent = [number, string, string | number];

const TONE: Record<string, 'ok' | 'warn'> = { answered: 'ok', voicemail: 'ok', waiting: 'ok' };

/** Who the caller reached after the agent. */
export function AfterBadge({ after, why, wait }: { after: string; why?: string; wait?: number | null }) {
  const t = useT('captainai');
  if (!after) return null;
  return (
    <>
      <Badge tone={TONE[after] ?? 'warn'}>{t(`after.${after}`)}</Badge>
      {after === 'answered' && typeof wait === 'number' ? <div className="cai-usage-id">{t('after.wait_n', { n: wait })}</div> : null}
      {after === 'missed' && why === 'busy' ? <div className="cai-usage-id">{t('after.busy')}</div> : null}
    </>
  );
}

/** A text for a code, or the code itself when there is none yet. */
export function useCode(): (prefix: string, code: string) => string {
  const t = useT('captainai');
  return (prefix, code) => {
    const label = t(`${prefix}.${code}`);
    return label === `${prefix}.${code}` ? code.replace(/_/g, ' ') : label;
  };
}

/** Every step of the call, from the first agent to the person who answered. */
export function CallParts({ parts, current }: { parts: Part[]; current: string }) {
  const t = useT('captainai');
  const code = useCode();
  if (parts.length === 0) return null;
  return (
    <ol className="cai-story">
      {parts.map((p) => (
        <li key={p.id}>
          <div>
            <strong>{p.agent}</strong> · {t('story.talked', { time: `${Math.floor(p.seconds / 60)}:${String(p.seconds % 60).padStart(2, '0')}` })}
            {p.id === current && parts.length > 1 ? ` · ${t('story.this')}` : ''}
          </div>
          <div className="cai-usage-id">{p.to ? t('story.to', { name: p.to }) : `${t(`outcome.${p.outcome}`)}: ${code('reason', p.reason)}`}</div>
          <AfterBadge after={p.after} why={p.after_why} wait={p.after_wait} />
        </li>
      ))}
    </ol>
  );
}

export function Timeline({ events }: { events: TimelineEvent[] }) {
  const t = useT('captainai');
  const code = useCode();
  if (events.length === 0) return <p className="cai-hint">{t('timeline.none')}</p>;
  const detail = (event: string, d: string | number): string => {
    if (d === '') return '';
    if (event === 'answered') return t('timeline.after', { n: (Number(d) / 1000).toFixed(1) });
    if (event === 'end' || event === 'leaving' || event === 'stayed') return code('reason', String(d));
    if (event === 'action') {
      const [name, arg] = String(d).split(':');
      return [code('timeline.action', name ?? ''), arg].filter(Boolean).join(': ');
    }
    return String(d);
  };
  return (
    <div className="cai-timeline">
      <table>
        <tbody>
          {events.map(([at, event, d], i) => (
            <tr key={i}>
              <td>{(at / 1000).toFixed(1)} s</td>
              <td>{code('timeline', event)}</td>
              <td>{detail(event, d)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
