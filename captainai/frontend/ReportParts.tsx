import { type ReactNode } from 'react';
import { useT } from '@captaincore/i18n';
import { ColHelp, Metric, RangeBar, type ChartSeries, type ChartTone } from '@captaincore/ui';

export type Tone = ChartTone;

export const clock = (seconds: number): string => `${Math.floor(seconds / 60)}:${String(Math.floor(seconds % 60)).padStart(2, '0')}`;

export const utc = (raw: string): Date => new Date(`${raw.slice(0, 19).replace(' ', 'T')}Z`);

export const when = (raw: string): string => utc(raw).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });

/** Minutes with one decimal, and none from 100 up. */
export const minutes = (seconds: number): string => (seconds / 60).toLocaleString(undefined, { maximumFractionDigits: seconds >= 6000 ? 0 : 1 });

export function Range({ value, onChange }: { value: string; onChange: (days: string) => void }) {
  const t = useT('captainai');
  return <RangeBar presets={['7', '30', '90'].map((n) => ({ key: n, label: t('calls.days', { n }) }))} value={value} onPick={onChange} />;
}

export type Tile = { label: string; help: string; value: string; unit?: string; note?: ReactNode };

export function Tiles({ items }: { items: Tile[] }) {
  return (
    <div className="ax-metrics">
      {items.map((x) => (
        <Metric key={x.label} label={x.label} help={x.help} value={x.value} unit={x.unit} note={x.note} />
      ))}
    </div>
  );
}

/** How an amount changed against the same number of days before. */
export function Change({ now, before, days }: { now: number; before: number; days: number }) {
  const t = useT('captainai');
  if (before === 0) return <>{t(now > 0 ? 'report.no_before' : 'report.nothing')}</>;
  const pct = Math.round(((now - before) / before) * 100);
  return <>{pct === 0 ? t('report.same', { n: days }) : t(pct > 0 ? 'report.more' : 'report.less', { pct: Math.abs(pct), n: days })}</>;
}

export { ReportCard as Card } from '@captaincore/ui';

export type Series = ChartSeries;

export { Chart as DayChart, Legend, Split, Ranking } from '@captaincore/ui';

/** How much of a limit is used. It turns to a warning at 80% and to red when nothing is left. */
export function Meter({ used, limit, label }: { used: number; limit: number; label: string }) {
  const part = limit > 0 ? used / limit : 0;
  const pct = Math.min(100, Math.round(part * 100));
  return (
    <div className="cai-meter" role="meter" aria-label={label} aria-valuemin={0} aria-valuemax={100} aria-valuenow={pct}>
      <span className={`ax-tone--${part >= 1 ? 'bad' : part >= 0.8 ? 'warn' : 'a'}`} style={{ width: `${pct}%` }} />
    </div>
  );
}

export type Minutes = { used: Record<string, number>; limits: Record<string, number> };

/** This section's minutes this month and what is left of its own limit. */
export function Allowance({ minutes: m, feature }: { minutes: Minutes; feature: 'transcription' | 'voice_agent' }) {
  const t = useT('captainai');
  const used = m.used[feature] ?? 0;
  const limit = m.limits[feature] ?? 0;
  return (
    <section className="cai-allow">
      <div className="cai-allow__text">
        <ColHelp label={t(`allow.${feature}`)} help={t(`help.allow.${feature}`)} />
        <strong>{t('usage.minutes', { n: minutes(used) })}</strong>
      </div>
      {limit > 0 ? (
        <>
          <Meter used={used} limit={limit * 60} label={t('allow.limit')} />
          <div className="cai-allow__text">
            <ColHelp label={t('allow.left')} help={t(`help.allow.left_${feature}`)} />
            <strong>{t('allow.left_of', { n: minutes(Math.max(0, limit * 60 - used)), cap: limit.toLocaleString() })}</strong>
          </div>
        </>
      ) : (
        <p className="cai-allow__none">{t('allow.none')}</p>
      )}
    </section>
  );
}
