import type { ReactNode } from 'react';
import { useT } from '@captaincore/i18n';
import { Button, ColHelp, Pagination, Table } from '@captaincore/ui';

export type CallRow = {
  id: string;
  caller: string;
  /** The number, when the caller has a name. */
  number: string;
  /** Who took the call: the agent, or the other side. */
  other: string;
  topic?: string;
  text: string;
  badges: ReactNode;
  at: string;
  length: string;
};

export function Avatar({ name }: { name: string }) {
  const letters = name.replace(/[^\p{L}\s]/gu, '').trim();
  return (
    <span className="cai-call__avatar" aria-hidden="true">
      {letters === ''
        ? '#'
        : letters
            .split(/\s+/)
            .slice(0, 2)
            .map((w) => [...w][0]?.toUpperCase())
            .join('')}
    </span>
  );
}

type Props = {
  rows: CallRow[];
  /** Heading of the column that says who took the call. */
  other: 'agent' | 'to';
  onOpen?: (id: string) => void;
  picked?: string[];
  onPick?: (ids: string[]) => void;
};

/** Calls as a table: when, who, what about, how it went. The last column opens the call. */
export function CallRows({ rows, other, onOpen, picked = [], onPick }: Props) {
  const t = useT('captainai');
  const head = (key: string) => <ColHelp label={t(`rows.${key}`)} help={t(`help.rows.${key}`)} />;
  return (
    <Table
      wrapClassName="cai-calls"
      columns={[
        ...(onPick
          ? [
              {
                key: 'pick',
                className: 'cai-calls__pick',
                header: <input type="checkbox" aria-label={t('action.select_all')} checked={rows.length > 0 && picked.length === rows.length} onChange={(e) => onPick(e.target.checked ? rows.map((r) => r.id) : [])} />,
              },
            ]
          : []),
        { key: 'at', className: 'cai-calls__at', header: head('when') },
        { key: 'caller', className: 'cai-calls__who', header: head('caller') },
        { key: 'other', className: 'cai-calls__who', header: head(other) },
        { key: 'about', className: 'cai-calls__about', header: head('about') },
        { key: 'result', header: head('result') },
        ...(onOpen ? [{ key: 'open', className: 'cai-calls__open', header: t('rows.details') }] : []),
      ]}
      rows={rows.map((r) => ({
        key: r.id,
        pick: <input type="checkbox" aria-label={t('rows.pick', { name: r.caller })} checked={picked.includes(r.id)} onChange={(e) => onPick?.(e.target.checked ? [...picked, r.id] : picked.filter((x) => x !== r.id))} />,
        at: (
          <>
            {r.at}
            <span>{t('rows.lasted', { time: r.length })}</span>
          </>
        ),
        caller: (
          <>
            <strong>{r.caller}</strong>
            {r.number ? <span>{r.number}</span> : null}
          </>
        ),
        other: r.other,
        about: (
          <>
            {r.topic ? <strong>{r.topic}</strong> : null}
            <span>{r.text}</span>
          </>
        ),
        result: <div className="cai-calls__badges">{r.badges}</div>,
        open: (
          <Button viewOk aria-label={t('rows.view_of', { name: r.caller, at: r.at })} onClick={() => onOpen?.(r.id)}>
            {t('rows.view')}
          </Button>
        ),
      }))}
    />
  );
}

/** Pages, how many rows are shown, and how many fit on a page. */
export function ListFooter({ page, size, total, onPage, onSize }: { page: number; size: number; total: number; onPage: (page: number) => void; onSize: (size: number) => void }) {
  const t = useT('captainai');
  return (
    <div className="cai-list-foot">
      <label>
        {t('rows.per_page')}
        <select value={size} onChange={(e) => onSize(Number(e.target.value))}>
          {[25, 50, 100].map((n) => (
            <option key={n} value={n}>
              {n}
            </option>
          ))}
        </select>
      </label>
      {total <= size ? <p className="ax-pagination-meta">{t('rows.showing', { to: total, total })}</p> : <Pagination page={page} perPage={size} total={total} pageCount={Math.ceil(total / size)} onPage={onPage} />}
    </div>
  );
}
