import { useEffect, useRef, useState, type ReactNode } from 'react';
import { useT } from '@captaincore/i18n';
import { issueText, type Issue } from './rows';

/** Row state shown as one pill in every import table. */
export type RowState = 'ready' | 'check' | 'blocked' | 'failed' | 'skipped' | 'written' | 'unchanged';

export const PAGE_SIZES = [25, 50, 100, 200];

export function StatusPill({ state }: { state: RowState }) {
  const t = useT('captainimport');
  return (
    <span className={`ci-pill is-${state}`} title={t(`grid.state_help.${state}`)}>
      <span className="ci-pill-dot" aria-hidden="true" />
      {t(`grid.state.${state}`)}
    </span>
  );
}

/** Search box that waits for typing to pause before it asks the server. */
export function SearchBox({
  value,
  placeholder,
  help,
  onSearch,
}: {
  value: string;
  placeholder: string;
  help: string;
  onSearch: (next: string) => void;
}) {
  const t = useT('captainimport');
  const [draft, setDraft] = useState(value);
  const first = useRef(true);
  useEffect(() => setDraft(value), [value]);
  useEffect(() => {
    if (first.current) {
      first.current = false;
      return;
    }
    const timer = window.setTimeout(() => {
      if (draft.trim() !== value.trim()) {
        onSearch(draft.trim());
      }
    }, 300);
    return () => window.clearTimeout(timer);
  }, [draft]);
  return (
    <label className="ci-search" title={help}>
      <span className="ci-search-icon" aria-hidden="true">
        ⌕
      </span>
      <span className="ci-sr">{t('grid.search')}</span>
      <input type="search" value={draft} placeholder={placeholder} onChange={(e) => setDraft(e.target.value)} />
    </label>
  );
}

export type FilterTab = { id: string; label: string; count: number; tone?: 'bad' | 'warn' | 'muted' | 'ok' };

/** Filter tabs that double as the step summary: each shows how many rows it holds. */
export function FilterTabs({ tabs, current, onChange }: { tabs: FilterTab[]; current: string; onChange: (id: string) => void }) {
  const t = useT('captainimport');
  return (
    <div className="ci-filters" role="tablist" aria-label={t('grid.filters')}>
      {tabs.map((tab) => (
        <button
          key={tab.id}
          type="button"
          role="tab"
          aria-selected={tab.id === current}
          className={`ci-filter${tab.id === current ? ' is-active' : ''}${tab.tone ? ` is-${tab.tone}` : ''}`}
          onClick={() => onChange(tab.id)}
        >
          <span className="ci-filter-count">{tab.count.toLocaleString()}</span>
          <span className="ci-filter-label">{tab.label}</span>
        </button>
      ))}
    </div>
  );
}

export function BulkBar({
  count,
  disabled,
  onSkip,
  onRestore,
  onClear,
}: {
  count: number;
  disabled: boolean;
  onSkip: () => void;
  onRestore: () => void;
  onClear: () => void;
}) {
  const t = useT('captainimport');
  if (count === 0) {
    return null;
  }
  return (
    <div className="ci-bulk" role="region" aria-label={t('grid.bulk')}>
      <strong>{t('grid.selected', { n: count.toLocaleString() })}</strong>
      <button type="button" className="ci-bulk-btn" disabled={disabled} title={t('help.skip_one')} onClick={onSkip}>
        {t('grid.skip_selected')}
      </button>
      <button type="button" className="ci-bulk-btn" disabled={disabled} title={t('help.restore_selected')} onClick={onRestore}>
        {t('grid.restore_selected')}
      </button>
      <button type="button" className="ci-link" onClick={onClear}>
        {t('grid.clear_selection')}
      </button>
    </div>
  );
}

/** Page numbers to show: always first and last, a window around the current page, gaps as null. */
export function pageList(page: number, pageCount: number): (number | null)[] {
  if (pageCount <= 7) {
    return Array.from({ length: pageCount }, (_, i) => i + 1);
  }
  const from = Math.max(2, Math.min(page - 1, pageCount - 4));
  const to = Math.min(pageCount - 1, Math.max(page + 1, 5));
  const out: (number | null)[] = [1];
  if (from > 2) {
    out.push(null);
  }
  for (let n = from; n <= to; n += 1) {
    out.push(n);
  }
  if (to < pageCount - 1) {
    out.push(null);
  }
  out.push(pageCount);
  return out;
}

export function GridFooter({
  page,
  perPage,
  total,
  onPage,
  onPerPage,
}: {
  page: number;
  perPage: number;
  total: number;
  onPage: (page: number) => void;
  onPerPage: (size: number) => void;
}) {
  const t = useT('captainimport');
  const pageCount = Math.max(1, Math.ceil(total / perPage));
  const first = total === 0 ? 0 : (page - 1) * perPage + 1;
  const last = Math.min(total, page * perPage);
  const [jump, setJump] = useState('');
  const go = (n: number) => {
    const target = Math.min(pageCount, Math.max(1, n));
    if (target !== page) {
      onPage(target);
    }
  };
  if (total === 0) {
    return null;
  }
  return (
    <div className="ci-foot">
      <span className="ci-foot-range" aria-live="polite">
        {t('grid.range', { first: first.toLocaleString(), last: last.toLocaleString(), total: total.toLocaleString() })}
      </span>
      {pageCount > 1 ? (
        <nav className="ci-pager" aria-label={t('grid.pages')}>
          <button type="button" className="ci-page is-arrow" disabled={page <= 1} aria-label={t('grid.prev')} title={t('grid.prev')} onClick={() => go(page - 1)}>
            ‹
          </button>
          {pageList(page, pageCount).map((n, i) =>
            n === null ? (
              <span key={`gap${i}`} className="ci-page-gap" aria-hidden="true">
                …
              </span>
            ) : (
              <button
                key={n}
                type="button"
                className={`ci-page${n === page ? ' is-active' : ''}`}
                aria-current={n === page ? 'page' : undefined}
                aria-label={t('grid.page_n', { n: String(n) })}
                onClick={() => go(n)}
              >
                {n.toLocaleString()}
              </button>
            ),
          )}
          <button type="button" className="ci-page is-arrow" disabled={page >= pageCount} aria-label={t('grid.next')} title={t('grid.next')} onClick={() => go(page + 1)}>
            ›
          </button>
        </nav>
      ) : (
        <span />
      )}
      <div className="ci-foot-right">
        {pageCount > 7 ? (
          <form
            className="ci-jump"
            onSubmit={(e) => {
              e.preventDefault();
              const n = Number.parseInt(jump, 10);
              if (Number.isFinite(n)) {
                go(n);
              }
              setJump('');
            }}
          >
            <label>
              <span className="ci-sr">{t('grid.go_to')}</span>
              <input
                inputMode="numeric"
                value={jump}
                placeholder={t('grid.go_to')}
                title={t('grid.go_to_help', { n: pageCount.toLocaleString() })}
                onChange={(e) => setJump(e.target.value.replace(/\D/g, ''))}
              />
            </label>
          </form>
        ) : null}
        <label className="ci-size" title={t('help.people_per_page')}>
          <span className="ci-sr">{t('grid.per_page')}</span>
          <select value={perPage} onChange={(e) => onPerPage(Number(e.target.value))}>
            {PAGE_SIZES.map((n) => (
              <option key={n} value={n}>
                {t('grid.n_per_page', { n: String(n) })}
              </option>
            ))}
          </select>
        </label>
      </div>
    </div>
  );
}

/** Issues of one row, worst first, as a short list with a coloured marker. */
export function IssueList({ issues }: { issues: Issue[] }) {
  const t = useT('captainimport');
  const order: Record<string, number> = { blocker: 0, warning: 1, info: 2 };
  const sorted = [...issues].sort((a, b) => (order[a.severity] ?? 3) - (order[b.severity] ?? 3));
  if (sorted.length === 0) {
    return <p className="ci-dim">{t('grid.no_notes')}</p>;
  }
  return (
    <ul className="ci-issues">
      {sorted.map((issue, i) => (
        <li key={`${issue.code}-${issue.field ?? ''}-${i}`} className={`is-${issue.severity}`}>
          <span className="ci-issue-mark" aria-hidden="true" />
          <span>{issueText(t, issue)}</span>
        </li>
      ))}
    </ul>
  );
}

/** Short chip that opens a row's details; shows the most serious count. */
export function NotesChip({ issues, open, onToggle }: { issues: Issue[]; open: boolean; onToggle: () => void }) {
  const t = useT('captainimport');
  const blockers = issues.filter((i) => i.severity === 'blocker').length;
  const warnings = issues.filter((i) => i.severity === 'warning').length;
  const infos = issues.length - blockers - warnings;
  const label =
    blockers > 0
      ? t('grid.n_fix', { n: String(blockers) })
      : warnings > 0
        ? t('grid.n_warn', { n: String(warnings) })
        : infos > 0
          ? t('grid.n_info', { n: String(infos) })
          : t('grid.details');
  const tone = blockers > 0 ? 'bad' : warnings > 0 ? 'warn' : 'muted';
  return (
    <button type="button" className={`ci-chip is-${tone}`} aria-expanded={open} onClick={onToggle}>
      {label}
      <span className={`ci-caret${open ? ' is-open' : ''}`} aria-hidden="true">
        ▸
      </span>
    </button>
  );
}

export function GridEmpty({ children }: { children: ReactNode }) {
  return <div className="ci-empty">{children}</div>;
}
