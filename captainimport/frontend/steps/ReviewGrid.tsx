import { Fragment, useEffect, useMemo, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { useToast } from '@captaincore/ui';
import { BulkBar, FilterTabs, GridEmpty, GridFooter, IssueList, NotesChip, PAGE_SIZES, SearchBox, StatusPill, type RowState } from './grid';
import { backupDetail, backupTitle, mappedName, NAMED, tail, field, voicemailText, type Item, type Patch } from './rows';

type Facets = { all: number; attention: number; warnings: number; skipped: number; ready: number };
const FILTERS: (keyof Facets)[] = ['all', 'attention', 'warnings', 'skipped', 'ready'];
const STORE = 'captainimport.grid.size';

function savedSize(): number {
  const n = Number(window.localStorage.getItem(STORE) ?? 50);
  return PAGE_SIZES.includes(n) ? n : 50;
}

export function rowState(item: Item): RowState {
  const issues = item.issues ?? [];
  if (item.decision?.include === false || item.status === 'skip' || item.status === 'skipped') {
    return 'skipped';
  }
  if (item.status === 'failed') {
    return 'failed';
  }
  if (item.status === 'blocked' || issues.some((i) => i.severity === 'blocker')) {
    return 'blocked';
  }
  if (item.status === 'done') {
    return 'written';
  }
  if (item.status === 'same') {
    return 'unchanged';
  }
  return issues.some((i) => i.severity === 'warning') ? 'check' : 'ready';
}

/** Name the row will have; edited in place and saved when the field loses focus. */
function NameInput({ value, label, disabled, onCommit }: { value: string; label: string; disabled: boolean; onCommit: (next: string) => void }) {
  const [text, setText] = useState(value);
  useEffect(() => setText(value), [value]);
  return (
    <input
      className="ci-inline-input"
      aria-label={label}
      value={text}
      disabled={disabled}
      onChange={(e) => setText(e.target.value)}
      onKeyDown={(e) => {
        if (e.key === 'Enter') {
          (e.target as HTMLInputElement).blur();
        }
      }}
      onBlur={() => {
        const next = text.trim();
        if (next !== '' && next !== value.trim()) {
          onCommit(next);
        } else {
          setText(value);
        }
      }}
    />
  );
}

function FixField({
  label,
  help,
  value,
  disabled,
  onCommit,
}: {
  label: string;
  help: string;
  value: string;
  disabled: boolean;
  onCommit: (next: string) => void;
}) {
  const [draft, setDraft] = useState(value);
  useEffect(() => setDraft(value), [value]);
  return (
    <label className="ci-fix">
      <span className="ci-fix-label">{label}</span>
      <input
        value={draft}
        disabled={disabled}
        onChange={(e) => setDraft(e.target.value)}
        onBlur={() => {
          if (draft.trim() !== value.trim()) {
            onCommit(draft.trim());
          }
        }}
      />
      <small>{help}</small>
    </label>
  );
}

/**
 * Review table for one step: server-side filter tabs with counts, search, type filter, paging, bulk "don't import",
 * and a details row per item for its notes and fixes. Works the same with ten rows or ten thousand.
 */
export function ReviewGrid({
  jobId,
  step,
  viewOnly,
  version,
  focusAttention = 0,
  onChanged,
}: {
  jobId: string;
  step: string;
  viewOnly: boolean;
  /** Bumped by the step when rows may have changed (after validate). */
  version: number;
  /** Bumped to jump to the rows that must be fixed. */
  focusAttention?: number;
  onChanged: () => Promise<void>;
}) {
  const t = useT('captainimport');
  const toast = useToast();
  const [filter, setFilter] = useState<keyof Facets>('all');
  const [kind, setKind] = useState('');
  const [q, setQ] = useState('');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(savedSize);
  const [items, setItems] = useState<Item[]>([]);
  const [total, setTotal] = useState(0);
  const [facets, setFacets] = useState<Facets>({ all: 0, attention: 0, warnings: 0, skipped: 0, ready: 0 });
  const [kinds, setKinds] = useState<Record<string, number>>({});
  const [loading, setLoading] = useState(true);
  const [selected, setSelected] = useState<Set<string>>(new Set());
  const [open, setOpen] = useState<Set<string>>(new Set());
  const [working, setWorking] = useState(false);
  const canSkip = step !== 'teams' && !viewOnly;

  async function load(): Promise<void> {
    setLoading(true);
    const params = new URLSearchParams({
      step,
      filter,
      page: String(page),
      per_page: String(perPage),
    });
    if (kind !== '') {
      params.set('kind', kind);
    }
    if (q !== '') {
      params.set('q', q);
    }
    const res = await api('GET', `/api/v1/captainimport/jobs/${jobId}/items?${params.toString()}`);
    setLoading(false);
    if (!res.ok) {
      toast.error(formatApiError(res.data));
      return;
    }
    const rows = Array.isArray(res.data.items) ? (res.data.items as Item[]) : [];
    const count = Number(res.data.total ?? 0);
    setItems(rows);
    setTotal(count);
    setFacets({ ...facets, ...((res.data.facets ?? {}) as Partial<Facets>) });
    setKinds((res.data.kinds ?? {}) as Record<string, number>);
    if (rows.length === 0 && page > 1 && count > 0) {
      setPage(Math.max(1, Math.ceil(count / perPage)));
    }
  }

  useEffect(() => {
    void load();
  }, [jobId, step, filter, kind, q, page, perPage, version]);

  useEffect(() => {
    setSelected(new Set());
  }, [filter, kind, q, page, perPage, step]);

  useEffect(() => {
    if (focusAttention > 0) {
      setFilter('attention');
      setKind('');
      setQ('');
      setPage(1);
    }
  }, [focusAttention]);

  useEffect(() => {
    setFilter('all');
    setKind('');
    setQ('');
    setPage(1);
    setOpen(new Set());
  }, [step]);

  const kindList = useMemo((): [string, number][] => Object.keys(kinds).map((k): [string, number] => [k, Number(kinds[k] ?? 0)]).sort((a, b) => b[1] - a[1]), [kinds]);
  const showKind = kindList.length > 1;
  const kindLabel = (k: string) => t(`kind.${k}`, { kind: k });

  async function patch(sourceKey: string, body: Patch): Promise<void> {
    const res = await api('POST', `/api/v1/captainimport/jobs/${jobId}/decisions`, { source_key: sourceKey, ...body });
    if (!res.ok) {
      toast.error(formatApiError(res.data));
      return;
    }
    await onChanged();
  }

  async function skip(keys: string[], out: boolean): Promise<void> {
    if (keys.length === 0) {
      return;
    }
    setWorking(true);
    try {
      const res = await api('POST', `/api/v1/captainimport/jobs/${jobId}/steps/${step}/skip`, { source_keys: keys, skip: out });
      if (!res.ok) {
        toast.error(formatApiError(res.data));
        return;
      }
      toast.success(t(out ? 'skip.toast_out' : 'skip.toast_in'));
      setSelected(new Set());
      await onChanged();
    } finally {
      setWorking(false);
    }
  }

  async function retry(): Promise<void> {
    const res = await api('POST', `/api/v1/captainimport/jobs/${jobId}/steps/${step}/retry`, {});
    if (!res.ok) {
      toast.error(formatApiError(res.data));
      return;
    }
    toast.success(t('toast.retry'));
    await onChanged();
  }

  function toggle(set: Set<string>, key: string): Set<string> {
    const next = new Set(set);
    if (next.has(key)) {
      next.delete(key);
    } else {
      next.add(key);
    }
    return next;
  }

  const tabs = FILTERS.map((id) => ({
    id,
    label: t(`grid.filter.${id}`),
    count: facets[id],
    tone: id === 'attention' ? ('bad' as const) : id === 'warnings' ? ('warn' as const) : id === 'skipped' ? ('muted' as const) : id === 'ready' ? ('ok' as const) : undefined,
  }));
  const pageKeys = items.map((item) => item.source_key);
  const allOnPage = pageKeys.length > 0 && pageKeys.every((key) => selected.has(key));
  const filtered = filter !== 'all' || kind !== '' || q !== '';
  const columns = 5 + (canSkip ? 1 : 0) + (showKind ? 1 : 0);

  return (
    <div className="ci-grid">
      <FilterTabs
        tabs={tabs}
        current={filter}
        onChange={(id) => {
          setFilter(id as keyof Facets);
          setPage(1);
        }}
      />
      <div className="ci-toolbar">
        <SearchBox
          value={q}
          placeholder={t('grid.search_hint')}
          help={t('help.grid_search')}
          onSearch={(next) => {
            setQ(next);
            setPage(1);
          }}
        />
        {showKind ? (
          <label className="ci-select" title={t('help.grid_kind')}>
            <span>{t('grid.kind')}</span>
            <select
              value={kind}
              onChange={(e) => {
                setKind(e.target.value);
                setPage(1);
              }}
            >
              <option value="">{t('grid.any_kind')}</option>
              {kindList.map(([k, n]: [string, number]) => (
                <option key={k} value={k}>
                  {kindLabel(k)} ({n.toLocaleString()})
                </option>
              ))}
            </select>
          </label>
        ) : null}
        {filtered ? (
          <button
            type="button"
            className="ci-link"
            onClick={() => {
              setFilter('all');
              setKind('');
              setQ('');
              setPage(1);
            }}
          >
            {t('grid.clear_filters')}
          </button>
        ) : null}
        <span className="ci-toolbar-spacer" />
        <BulkBar
          count={selected.size}
          disabled={viewOnly || working}
          onSkip={() => void skip([...selected], true)}
          onRestore={() => void skip([...selected], false)}
          onClear={() => setSelected(new Set())}
        />
      </div>

      <div className={`ci-table-wrap${loading ? ' is-loading' : ''}`}>
        <table className="ci-table" aria-busy={loading}>
          <thead>
            <tr>
              {canSkip ? (
                <th className="ci-col-check">
                  <input
                    type="checkbox"
                    aria-label={t('grid.select_page')}
                    checked={allOnPage}
                    onChange={() => {
                      const next = new Set(selected);
                      for (const key of pageKeys) {
                        if (allOnPage) {
                          next.delete(key);
                        } else {
                          next.add(key);
                        }
                      }
                      setSelected(next);
                    }}
                  />
                </th>
              ) : null}
              <th>{t(`source.${step}`)}</th>
              {showKind ? <th className="ci-col-kind">{t('grid.col.kind')}</th> : null}
              <th>{step === 'teams' ? t('col.team_name') : t('grid.col.becomes')}</th>
              <th className="ci-col-state">{t('grid.col.state')}</th>
              <th className="ci-col-notes">{t('grid.col.notes')}</th>
              <th className="ci-col-act">
                <span className="ci-sr">{t('grid.col.actions')}</span>
              </th>
            </tr>
          </thead>
          <tbody>
            {items.map((item) => {
              const state = rowState(item);
              const vm = voicemailText(t, item);
              const title = vm ? vm.title : backupTitle(item);
              const detail = vm ? vm.detail : backupDetail(item, title);
              const decision = item.decision ?? {};
              const issues = item.issues ?? [];
              const isOpen = open.has(item.id);
              const leftOut = state === 'skipped';
              const userOut = decision.include === false;
              const renumber = issues.find((i) => i.code === 'number_conflict' || i.code === 'feature_conflict');
              const destPick = issues.find((i) =>
                ['dest_unmapped', 'dest_unresolved', 'passthrough_lost', 'missing_extension'].includes(i.code),
              );
              const teamName = field(item.payload ?? {}, 'team_name') || tail(field(item.payload ?? {}, 'team_ref'));
              return (
                <Fragment key={item.id}>
                  <tr className={`ci-row is-${state}${isOpen ? ' is-open' : ''}${selected.has(item.source_key) ? ' is-selected' : ''}`}>
                    {canSkip ? (
                      <td className="ci-col-check">
                        <input
                          type="checkbox"
                          aria-label={t('grid.select_row', { name: title })}
                          checked={selected.has(item.source_key)}
                          onChange={() => setSelected(toggle(selected, item.source_key))}
                        />
                      </td>
                    ) : null}
                    <td className="ci-col-main">
                      <div className="ci-title" title={title}>
                        {title}
                      </div>
                      {detail !== '' ? (
                        <div className="ci-sub" title={detail}>
                          {detail}
                        </div>
                      ) : null}
                    </td>
                    {showKind ? (
                      <td className="ci-col-kind">
                        <span className="ci-kind">{kindLabel(item.kind)}</span>
                      </td>
                    ) : null}
                    <td className="ci-col-becomes">
                      {leftOut ? (
                        <span className="ci-dim">{t('map.not_created')}</span>
                      ) : NAMED.has(item.kind) ? (
                        <NameInput
                          value={mappedName(item, String(decision.name ?? '').trim())}
                          label={kindLabel(item.kind)}
                          disabled={viewOnly}
                          onCommit={(next) => void patch(item.source_key, { name: next })}
                        />
                      ) : item.kind === 'team_member' ? (
                        <span>{teamName}</span>
                      ) : (
                        <span className="ci-dim">{kindLabel(item.kind)}</span>
                      )}
                    </td>
                    <td className="ci-col-state">
                      <StatusPill state={state} />
                    </td>
                    <td className="ci-col-notes">
                      <NotesChip issues={issues} open={isOpen} onToggle={() => setOpen(toggle(open, item.id))} />
                    </td>
                    <td className="ci-col-act">
                      {canSkip && userOut ? (
                        <button type="button" className="ci-row-btn" disabled={working} onClick={() => void skip([item.source_key], false)}>
                          {t('skip.undo')}
                        </button>
                      ) : canSkip && !leftOut && state !== 'ready' && state !== 'written' && state !== 'unchanged' ? (
                        <button
                          type="button"
                          className="ci-row-btn"
                          title={t('help.skip_one')}
                          disabled={working}
                          onClick={() => void skip([item.source_key], true)}
                        >
                          {t('skip.one')}
                        </button>
                      ) : null}
                    </td>
                  </tr>
                  {isOpen ? (
                    <tr className="ci-detail-row">
                      <td colSpan={columns}>
                        <div className="ci-detail">
                          <div className="ci-detail-notes">
                            <h4>{t('grid.notes_title')}</h4>
                            <IssueList issues={issues} />
                          </div>
                          {!leftOut && (renumber || destPick || state === 'failed') ? (
                            <div className="ci-detail-fix">
                              <h4>{t('grid.fix_title')}</h4>
                              {renumber ? (
                                <FixField
                                  label={t('field.number')}
                                  help={t('help.renumber')}
                                  value={String(decision.number ?? renumber.suggestion?.number ?? '')}
                                  disabled={viewOnly}
                                  onCommit={(next) => void patch(item.source_key, { number: next })}
                                />
                              ) : null}
                              {destPick ? (
                                <>
                                  <FixField
                                    label={t('field.destination')}
                                    help={t('help.destination')}
                                    value={String(decision.destination_type ?? '')}
                                    disabled={viewOnly}
                                    onCommit={(next) => void patch(item.source_key, { destination_type: next })}
                                  />
                                  <FixField
                                    label={t('field.destinationId')}
                                    help={t('help.destination')}
                                    value={String(decision.destination_id ?? '')}
                                    disabled={viewOnly}
                                    onCommit={(next) => void patch(item.source_key, { destination_id: next })}
                                  />
                                </>
                              ) : null}
                              {state === 'failed' ? (
                                <button type="button" className="ci-row-btn" disabled={viewOnly} title={t('help.retryItem')} onClick={() => void retry()}>
                                  {t('action.retryItem')}
                                </button>
                              ) : null}
                            </div>
                          ) : null}
                        </div>
                      </td>
                    </tr>
                  ) : null}
                </Fragment>
              );
            })}
          </tbody>
        </table>
        {!loading && items.length === 0 ? (
          <GridEmpty>
            {filtered ? t('grid.none_filtered') : t('preview.empty')}
            {filtered ? (
              <button
                type="button"
                className="ci-link"
                onClick={() => {
                  setFilter('all');
                  setKind('');
                  setQ('');
                  setPage(1);
                }}
              >
                {t('grid.clear_filters')}
              </button>
            ) : null}
          </GridEmpty>
        ) : null}
      </div>

      <GridFooter
        page={page}
        perPage={perPage}
        total={total}
        onPage={setPage}
        onPerPage={(size) => {
          window.localStorage.setItem(STORE, String(size));
          setPerPage(size);
          setPage(1);
        }}
      />
    </div>
  );
}
