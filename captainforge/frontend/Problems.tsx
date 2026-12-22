import { useT } from '@captaincore/i18n';
import type { Problem } from './forge';

type Props = { items: Problem[]; explain?: (p: Problem) => string; className?: string };

/** What is wrong, line by line. */
export function Problems({ items, explain, className }: Props) {
  const t = useT('captainforge');
  const words = explain ?? ((p: Problem) => t(`problem.${p.code}`, { name: p.name, text: p.text ?? '' }));
  return (
    <>
      <ul className={className}>
        {items.slice(0, 20).map((p, i) => (
          <li key={i}>
            {p.line > 0 ? <b>{t('problem.line', { line: p.line })} </b> : null}
            {words(p)}
          </li>
        ))}
      </ul>
      {items.length > 20 ? <p>{t('problem.more', { count: items.length - 20 })}</p> : null}
    </>
  );
}
