import { useEffect, useRef, useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Button } from '@captaincore/ui';

export type ColumnGroup<K extends string> = { title: string; columns: K[] };

/**
 * Column chooser for the import tables: columns in named groups, locked columns always shown, plus Show all and
 * Reset. Closes on Escape or a click outside.
 */
export function ColumnPicker<K extends string>({
  groups,
  visible,
  locked,
  defaults,
  label,
  onChange,
}: {
  groups: ColumnGroup<K>[];
  visible: K[];
  locked: ReadonlySet<K>;
  defaults: K[];
  label: (key: K) => string;
  onChange: (next: K[]) => void;
}) {
  const t = useT('captainimport');
  const [open, setOpen] = useState(false);
  const box = useRef<HTMLDivElement>(null);
  const order = groups.flatMap((group) => group.columns);

  useEffect(() => {
    if (!open) {
      return;
    }
    const click = (e: MouseEvent): void => {
      if (box.current && !box.current.contains(e.target as Node)) {
        setOpen(false);
      }
    };
    const key = (e: KeyboardEvent): void => {
      if (e.key === 'Escape') {
        setOpen(false);
      }
    };
    document.addEventListener('mousedown', click);
    document.addEventListener('keydown', key);
    return () => {
      document.removeEventListener('mousedown', click);
      document.removeEventListener('keydown', key);
    };
  }, [open]);

  function toggle(key: K): void {
    if (locked.has(key)) {
      return;
    }
    const on = visible.includes(key);
    onChange(order.filter((k) => (k === key ? !on : visible.includes(k))));
  }

  return (
    <div className="captainimport-colpick" ref={box}>
      <Button variant="secondary" onClick={() => setOpen(!open)} aria-expanded={open} aria-haspopup="true">
        {t('columns.button', { shown: String(visible.length), total: String(order.length) })}
      </Button>
      {open ? (
        <div className="captainimport-colpick-menu" role="dialog" aria-label={t('columns.title')}>
          <div className="captainimport-colpick-head">
            <strong>{t('columns.title')}</strong>
            <span>
              <button type="button" className="captainimport-text-btn" onClick={() => onChange(order)}>
                {t('columns.all')}
              </button>
              <button type="button" className="captainimport-text-btn" onClick={() => onChange(defaults)}>
                {t('columns.reset')}
              </button>
            </span>
          </div>
          <p className="captainimport-colpick-help">{t('columns.help')}</p>
          <div className="captainimport-colpick-groups">
            {groups.map((group) => (
              <fieldset key={group.title}>
                <legend>{group.title}</legend>
                {group.columns.map((key) => (
                  <label key={key} className={locked.has(key) ? 'is-locked' : undefined}>
                    <input
                      type="checkbox"
                      checked={visible.includes(key)}
                      disabled={locked.has(key)}
                      onChange={() => toggle(key)}
                    />
                    <span>{label(key)}</span>
                    {locked.has(key) ? <small>{t('columns.always')}</small> : null}
                  </label>
                ))}
              </fieldset>
            ))}
          </div>
        </div>
      ) : null}
    </div>
  );
}
