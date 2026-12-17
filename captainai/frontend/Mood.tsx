import { useT } from '@captaincore/i18n';
import { Badge } from '@captaincore/ui';
import type { Tone } from './ReportParts';

export const MOODS = ['positive', 'neutral', 'negative', 'unknown'] as const;
export const MOOD_TONES: Record<string, Tone> = { positive: 'good', neutral: 'a', negative: 'bad', unknown: 'off' };

export function MoodBadge({ mood }: { mood: string | null | undefined }) {
  const t = useT('captainai');
  if (mood !== 'positive' && mood !== 'negative' && mood !== 'neutral') return null;
  return <Badge tone={mood === 'positive' ? 'ok' : mood === 'negative' ? 'bad' : 'muted'}>{t(`sentiment.${mood}`)}</Badge>;
}
