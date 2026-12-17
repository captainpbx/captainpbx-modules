import { useRef, useState, type KeyboardEvent, type PointerEvent, type ReactNode } from 'react';
import { useT } from '@captaincore/i18n';
import { ColHelp } from '@captaincore/ui';

/** Colors by meaning: a and b tell two things apart, the others say good, warning, bad or not important. */
export type Tone = 'a' | 'b' | 'good' | 'warn' | 'bad' | 'off';

export const clock = (seconds: number): string => `${Math.floor(seconds / 60)}:${String(Math.floor(seconds % 60)).padStart(2, '0')}`;

export const utc = (raw: string): Date => new Date(`${raw.slice(0, 19).replace(' ', 'T')}Z`);

export const when = (raw: string): string => utc(raw).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });

export const dayLabel = (day: string): string => new Date(`${day}T12:00:00Z`).toLocaleDateString(undefined, { month: 'short', day: 'numeric', timeZone: 'UTC' });

/** Minutes with one decimal, and none from 100 up. */
export const minutes = (seconds: number): string => (seconds / 60).toLocaleString(undefined, { maximumFractionDigits: seconds >= 6000 ? 0 : 1 });

export function Range({ value, onChange }: { value: string; onChange: (days: string) => void }) {
  const t = useT('captainai');
  return (
    <div className="cai-range" role="group" aria-label={t('calls.period')}>
      {['7', '30', '90'].map((n) => (
        <button key={n} type="button" className="ax-view-ok" aria-pressed={value === n} onClick={() => onChange(n)}>
          {t('calls.days', { n })}
        </button>
      ))}
    </div>
  );
}

export type Tile = { label: string; help: string; value: string; unit?: string; note?: ReactNode };

export function Tiles({ items }: { items: Tile[] }) {
  return (
    <div className="cai-tiles">
      {items.map((x) => (
        <div key={x.label} className="cai-tile">
          <ColHelp label={x.label} help={x.help} />
          <p className="cai-tile__value">
            {x.value}
            {x.unit ? <span> {x.unit}</span> : null}
          </p>
          {x.note ? <p className="cai-tile__note">{x.note}</p> : null}
        </div>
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

export function Card({ title, help, wide = false, action, children }: { title: string; help: string; wide?: boolean; action?: ReactNode; children: ReactNode }) {
  return (
    <section className={`cai-card${wide ? ' is-wide' : ''}`}>
      <header className="cai-card__head">
        <h3>
          <ColHelp label={title} help={help} />
        </h3>
        {action}
      </header>
      {children}
    </section>
  );
}

export function Legend({ items }: { items: Array<{ key: string; label: string; tone: Tone }> }) {
  return (
    <ul className="cai-legend">
      {items.map((x) => (
        <li key={x.key}>
          <span className={`cai-dot cai-tone--${x.tone}`} aria-hidden="true" />
          {x.label}
        </li>
      ))}
    </ul>
  );
}

export type Series = { key: string; label: string; tone: Tone; values: Record<string, number | null | undefined> };

function roundTop(max: number): number {
  const size = 10 ** Math.floor(Math.log10(Math.max(1, max)));
  return ([2, 4, 6, 8, 10].find((n) => n * size >= max) ?? 10) * size;
}

/** One column per day. Point at it, or use the arrow keys, for the numbers. */
export function DayChart({ label, days, series, format }: { label: string; days: string[]; series: Series[]; format: (n: number) => string }) {
  const plot = useRef<HTMLDivElement>(null);
  const [on, setOn] = useState<number | null>(null);
  const sum = (d: string): number => series.reduce((n, s) => n + (s.values[d] ?? 0), 0);
  const top = roundTop(Math.max(0, ...days.map(sum)));
  const marks = [0, Math.floor((days.length - 1) / 2), days.length - 1].filter((n, i, all) => all.indexOf(n) === i);

  function point(e: PointerEvent): void {
    const box = plot.current?.getBoundingClientRect();
    if (box) setOn(Math.min(days.length - 1, Math.max(0, Math.floor(((e.clientX - box.left) / box.width) * days.length))));
  }

  function key(e: KeyboardEvent): void {
    const step = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
    if (step === 0) return;
    e.preventDefault();
    setOn(Math.min(days.length - 1, Math.max(0, (on ?? (step > 0 ? -1 : days.length)) + step)));
  }

  const day = on === null ? undefined : days[on];
  const at = on === null ? 0 : ((on + 0.5) / days.length) * 100;
  return (
    <div className="cai-plot">
      <div className="cai-plot__axis" aria-hidden="true">
        {[top, top / 2, 0].map((n) => (
          <span key={n}>{format(n)}</span>
        ))}
      </div>
      <div ref={plot} className="cai-plot__area" role="group" aria-label={label} tabIndex={0} onPointerMove={point} onPointerLeave={() => setOn(null)} onKeyDown={key} onBlur={() => setOn(null)}>
        {days.map((d, i) => (
          <span key={d} className={`cai-plot__day${i === on ? ' is-on' : ''}`} aria-hidden="true">
            {series.map((s) => {
              const n = s.values[d] ?? 0;
              return n > 0 ? <span key={s.key} className={`cai-tone--${s.tone}`} style={{ height: `max(3px, ${(n / top) * 100}%)` }} /> : null;
            })}
          </span>
        ))}
        {day !== undefined ? (
          <div className={`cai-plot__tip${at > 60 ? ' is-left' : ''}`} style={{ insetInlineStart: `${at}%` }} role="status">
            <strong>{dayLabel(day)}</strong>
            {series.map((s) => (
              <span key={s.key}>
                <span className={`cai-dot cai-tone--${s.tone}`} aria-hidden="true" />
                <b>{typeof s.values[day] === 'number' ? format(s.values[day]) : '—'}</b> {s.label}
              </span>
            ))}
          </div>
        ) : null}
      </div>
      <div className="cai-plot__days" aria-hidden="true">
        {marks.map((i) => (
          <span key={i}>{dayLabel(days[i] ?? '')}</span>
        ))}
      </div>
    </div>
  );
}

export type Share = { key: string; label: string; value: number; tone: Tone | undefined };

/** One whole in parts. A click on a part opens the calls behind it. */
export function Split({ items, onOpen }: { items: Share[]; onOpen?: (key: string) => void }) {
  const t = useT('captainai');
  const all = items.reduce((n, x) => n + x.value, 0);
  return (
    <>
      <div className="cai-split" aria-hidden="true">
        {items.map((x) => (x.value > 0 ? <span key={x.key} className={`cai-tone--${x.tone ?? 'off'}`} style={{ flexGrow: x.value }} /> : null))}
      </div>
      <ul className="cai-shares">
        {items.map((x) => {
          const row = (
            <>
              <span className={`cai-dot cai-tone--${x.tone ?? 'off'}`} aria-hidden="true" />
              <span className="cai-shares__label">{x.label}</span>
              <strong>{x.value.toLocaleString()}</strong>
              <span className="cai-shares__pct">{all > 0 ? `${Math.round((x.value / all) * 100)}%` : '—'}</span>
            </>
          );
          return (
            <li key={x.key}>
              {onOpen && x.value > 0 ? (
                <button type="button" className="ax-view-ok" title={t('report.open_list')} onClick={() => onOpen(x.key)}>
                  {row}
                </button>
              ) : (
                <div>{row}</div>
              )}
            </li>
          );
        })}
      </ul>
    </>
  );
}

/** The most common ones, longest bar first. */
export function Ranking({ items, empty, onOpen }: { items: Array<{ key: string; label: string; value: number; text?: string }>; empty: string; onOpen?: (key: string) => void }) {
  const t = useT('captainai');
  const max = Math.max(1, ...items.map((x) => x.value));
  if (items.length === 0) return <p className="cai-hint">{empty}</p>;
  return (
    <ol className="cai-rank">
      {items.map((x) => {
        const row = (
          <>
            <span className="cai-rank__label">{x.label}</span>
            <strong>{x.text ?? x.value.toLocaleString()}</strong>
            <span className="cai-rank__track" aria-hidden="true">
              <span className="cai-tone--a" style={{ width: `${(x.value / max) * 100}%` }} />
            </span>
          </>
        );
        return (
          <li key={x.key}>
            {onOpen ? (
              <button type="button" className="ax-view-ok" title={t('report.open_list')} onClick={() => onOpen(x.key)}>
                {row}
              </button>
            ) : (
              <div>{row}</div>
            )}
          </li>
        );
      })}
    </ol>
  );
}

/** How much of a limit is used. It turns to a warning at 80% and to red when nothing is left. */
export function Meter({ used, limit, label }: { used: number; limit: number; label: string }) {
  const part = limit > 0 ? used / limit : 0;
  const pct = Math.min(100, Math.round(part * 100));
  return (
    <div className="cai-meter" role="meter" aria-label={label} aria-valuemin={0} aria-valuemax={100} aria-valuenow={pct}>
      <span className={`cai-tone--${part >= 1 ? 'bad' : part >= 0.8 ? 'warn' : 'a'}`} style={{ width: `${pct}%` }} />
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
