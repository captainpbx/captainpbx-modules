import { useT } from '@captaincore/i18n';
import { Button, ColHelp } from '@captaincore/ui';

export function BarChart({
  title,
  help,
  items,
  activeKey = null,
  onSelect,
  toneFor,
}: {
  title: string;
  help: string;
  items: Array<{ key: string; label: string; value: number }>;
  activeKey?: string | null;
  onSelect?: (key: string | null) => void;
  toneFor?: (key: string) => string;
}) {
  const t = useT('captainai');
  const max = Math.max(1, ...items.map((i) => i.value));
  return (
    <section className="cai-chart">
      <header className="cai-chart__head">
        <ColHelp label={title} help={help} />
        {activeKey && onSelect ? (
          <Button variant="ghost" viewOk onClick={() => onSelect(null)}>
            {t('chart.clear')}
          </Button>
        ) : null}
      </header>
      <ul className="cai-chart__bars">
        {items.map((item) => {
          const pct = Math.round((item.value / max) * 100);
          const active = activeKey === item.key;
          const row = (
            <>
              <span className="cai-chart__label" title={item.label}>{item.label}</span>
              <span className="cai-chart__track">
                <span
                  className={`cai-chart__fill cai-chart__fill--${toneFor?.(item.key) ?? 'default'}`}
                  style={{ width: `${pct}%` }}
                />
              </span>
              <span className="cai-chart__value">{item.value}</span>
            </>
          );
          return (
            <li key={item.key}>
              {onSelect ? (
                <button type="button" className={`cai-chart__row ax-view-ok${active ? ' is-active' : ''}`} onClick={() => onSelect(active ? null : item.key)}>
                  {row}
                </button>
              ) : (
                <div className="cai-chart__row cai-chart__row--plain">{row}</div>
              )}
            </li>
          );
        })}
      </ul>
    </section>
  );
}
