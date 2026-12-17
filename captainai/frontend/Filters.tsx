import { useEffect, useState, type ReactNode } from 'react';
import { useT } from '@captaincore/i18n';
import { Button, Field } from '@captaincore/ui';

export type Dates = { days: string; from: string; to: string };

/** The filters of a list in one box, with a way back to everything. */
export function Filters({ active, onClear, children }: { active: boolean; onClear: () => void; children: ReactNode }) {
  const t = useT('captainai');
  return (
    <section className="cai-filters" aria-label={t('filters.title')}>
      <div className="cai-bar">{children}</div>
      {active ? (
        <Button variant="ghost" viewOk onClick={onClear}>
          {t('filters.clear')}
        </Button>
      ) : null}
    </section>
  );
}

/** Typing waits a moment before it searches. Clearing the filters empties the box too. */
export function Search({ value, label, help, hint, onChange }: { value: string; label: string; help: string; hint: string; onChange: (q: string) => void }) {
  const [text, setText] = useState(value);
  useEffect(() => setText(value), [value]);
  useEffect(() => {
    const timer = setTimeout(() => {
      if (text !== value) onChange(text);
    }, 300);
    return () => clearTimeout(timer);
  }, [text]);
  return (
    <Field name="list_search" label={label} help={help}>
      <input type="search" value={text} maxLength={64} placeholder={hint} onChange={(e) => setText(e.target.value)} />
    </Field>
  );
}

/** The last days, or a first and last day. */
export function Period({ value, onChange }: { value: Dates; onChange: (d: Dates) => void }) {
  const t = useT('captainai');
  const [own, setOwn] = useState(value.from !== '' || value.to !== '');
  useEffect(() => {
    if (value.from === '' && value.to === '') setOwn(false);
  }, [value]);
  return (
    <>
      <Field name="list_period" label={t('calls.period')} help={t('help.filters.period')}>
        <select
          value={own ? 'own' : value.days}
          onChange={(e) => {
            setOwn(e.target.value === 'own');
            if (e.target.value !== 'own') onChange({ days: e.target.value, from: '', to: '' });
          }}
        >
          {['7', '30', '90'].map((n) => (
            <option key={n} value={n}>
              {t('calls.days', { n })}
            </option>
          ))}
          <option value="own">{t('filters.own')}</option>
        </select>
      </Field>
      {own ? (
        <>
          <Field name="list_from" label={t('usage.from')} help={t('help.filters.from')}>
            <input type="date" value={value.from} max={value.to || undefined} onChange={(e) => onChange({ ...value, from: e.target.value })} />
          </Field>
          <Field name="list_to" label={t('usage.to')} help={t('help.filters.to')}>
            <input type="date" value={value.to} min={value.from || undefined} onChange={(e) => onChange({ ...value, to: e.target.value })} />
          </Field>
        </>
      ) : null}
    </>
  );
}
