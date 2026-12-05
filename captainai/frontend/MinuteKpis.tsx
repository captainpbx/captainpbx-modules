import { useT } from '@captaincore/i18n';
import { ColHelp } from '@captaincore/ui';

export type Minutes = { used: Record<string, number>; usage_seconds: number; cap_minutes: number };

/** This part's minutes, next to the total and the cap that all parts share. */
export function MinuteKpis({ minutes, feature }: { minutes: Minutes; feature: 'transcription' | 'voice_agent' }) {
  const t = useT('captainai');
  const min = (seconds: number): string => t('usage.minutes', { n: (seconds / 60).toFixed(1) });
  const items = [
    [`kpi.used_${feature}`, min(minutes.used[feature] ?? 0)],
    ['kpi.used_all', min(minutes.usage_seconds)],
    ['kpi.cap', minutes.cap_minutes > 0 ? t('usage.minutes', { n: minutes.cap_minutes }) : '∞'],
  ];
  return (
    <div className="cai-kpis">
      {items.map(([key, value]) => (
        <div key={key} className="cai-kpi">
          <div className="cai-kpi__label">
            <ColHelp label={t(key)} help={t(`help.${key}`)} />
          </div>
          <div className="cai-kpi__value">{value}</div>
        </div>
      ))}
    </div>
  );
}
