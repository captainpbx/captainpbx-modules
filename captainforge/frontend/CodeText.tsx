import type { ComponentProps, Ref } from 'react';
import { lineKind } from './forge';

type Props = Omit<ComponentProps<'textarea'>, 'value' | 'onChange' | 'ref'> & {
  value: string;
  /** Without it the text is only shown. */
  onChange?: (next: string) => void;
  badLines?: ReadonlySet<number>;
  textRef?: Ref<HTMLTextAreaElement>;
  label: string;
  /** What a comment starts with. Left out for Asterisk text. */
  comments?: readonly string[];
};

/** Settings text with line numbers. Wrong lines are marked. */
export function CodeText({ value, onChange, badLines, textRef, label, comments, ...rest }: Props) {
  const lines = value.split('\n');
  return (
    <div className={`fg-code${onChange ? ' is-edit' : ''}`} role={onChange ? undefined : 'region'} aria-label={onChange ? undefined : label} tabIndex={onChange ? undefined : 0}>
      <div className="fg-code-lines" aria-hidden={onChange ? true : undefined}>
        {lines.map((line, i) => (
          <div key={i} className={`fg-line is-${lineKind(line, comments)}${badLines?.has(i + 1) ? ' is-bad' : ''}`} data-line={i + 1}>
            <span className="fg-no" aria-hidden="true">{i + 1}</span>
            <span>{line === '' ? '\u200b' : line}</span>
          </div>
        ))}
      </div>
      {onChange ? (
        <textarea
          {...rest}
          className="fg-text ax-view-ok"
          ref={textRef}
          aria-label={label}
          value={value}
          onChange={(e) => onChange(e.target.value)}
          spellCheck={false}
          autoCapitalize="off"
          autoCorrect="off"
          wrap="off"
        />
      ) : null}
    </div>
  );
}
