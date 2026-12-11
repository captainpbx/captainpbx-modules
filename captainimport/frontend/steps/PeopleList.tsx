import { useEffect, useMemo, useRef, useState } from 'react';
import { ColumnPicker, type ColumnGroup } from './ColumnPicker';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Button, ColHelp, useToast } from '@captaincore/ui';
import { FilterTabs, GridFooter, IssueList, NotesChip, StatusPill, type RowState } from './grid';
import { type Issue } from './rows';

const STATE: Record<Check, RowState> = { ready: 'ready', check: 'check', blocked: 'blocked', skipped: 'skipped' };

type Check = 'ready' | 'check' | 'blocked' | 'skipped';

type Person = {
  id: string;
  source_key: string;
  status: string;
  check: Check;
  payload?: Record<string, unknown>;
  teams?: string[];
  issues?: Issue[];
  decision?: Record<string, unknown>;
};

type Counts = {
  all: number;
  ready: number;
  problems: number;
  blockers: number;
  skipped: number;
  no_email: number;
  no_team: number;
};

type SortKey = 'name' | 'username' | 'extension' | 'email' | 'title' | 'department' | 'teams' | 'status';

type ColumnKey =
  | SortKey
  | 'first_name'
  | 'last_name'
  | 'company'
  | 'mobile_phone'
  | 'work_phone'
  | 'home_phone'
  | 'fax_number'
  | 'locale'
  | 'timezone'
  | 'notes';

const FILTERS: (keyof Counts)[] = ['all', 'ready', 'problems', 'blockers', 'skipped', 'no_email', 'no_team'];
const SORTABLE = new Set<ColumnKey>(['name', 'username', 'extension', 'email', 'title', 'department', 'teams', 'status']);
const GROUPS: { title: string; columns: ColumnKey[] }[] = [
  { title: 'people.group.who', columns: ['name', 'first_name', 'last_name', 'username', 'extension', 'email'] },
  { title: 'people.group.work', columns: ['title', 'department', 'company', 'teams'] },
  { title: 'people.group.phones', columns: ['mobile_phone', 'work_phone', 'home_phone', 'fax_number'] },
  { title: 'people.group.more', columns: ['locale', 'timezone', 'notes'] },
  { title: 'people.group.check', columns: ['status'] },
];
const ALL_COLUMNS: ColumnKey[] = GROUPS.flatMap((group) => group.columns);
const DEFAULT_COLUMNS: ColumnKey[] = ['name', 'username', 'extension', 'email', 'title', 'department', 'teams', 'status'];
const FIXED_COLUMNS = new Set<ColumnKey>(['name', 'status']);
const SIZES = [25, 50, 100, 200];
const STORE = 'captainimport.people.view';

function text(payload: Record<string, unknown> | undefined, key: string): string {
  const value = payload?.[key];
  return typeof value === 'string' || typeof value === 'number' ? String(value) : '';
}

function loadView(): { columns: ColumnKey[]; perPage: number } {
  try {
    const raw = JSON.parse(window.localStorage.getItem(STORE) ?? '{}') as { columns?: unknown; perPage?: unknown };
    const columns = Array.isArray(raw.columns)
      ? ALL_COLUMNS.filter((key) => (raw.columns as unknown[]).includes(key) || FIXED_COLUMNS.has(key))
      : DEFAULT_COLUMNS;
    const perPage = SIZES.includes(Number(raw.perPage)) ? Number(raw.perPage) : 50;
    return { columns, perPage };
  } catch {
    return { columns: DEFAULT_COLUMNS, perPage: 50 };
  }
}

function saveView(columns: ColumnKey[], perPage: number): void {
  try {
    window.localStorage.setItem(STORE, JSON.stringify({ columns, perPage }));
  } catch {
    // Browser storage is optional; the view just resets next time.
  }
}

export function PeopleList({
  jobId,
  viewOnly,
  onChanged,
}: {
  jobId: string;
  viewOnly: boolean;
  onChanged: () => Promise<void>;
}) {
  const t = useT('captainimport');
  const toast = useToast();
  const initial = useMemo(loadView, []);
  const [q, setQ] = useState('');
  const [query, setQuery] = useState('');
  const [team, setTeam] = useState('');
  const [filter, setFilter] = useState<keyof Counts>('all');
  const [sort, setSort] = useState<SortKey>('name');
  const [dir, setDir] = useState<'asc' | 'desc'>('asc');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(initial.perPage);
  const [columns, setColumns] = useState<ColumnKey[]>(initial.columns);
  const [people, setPeople] = useState<Person[]>([]);
  const [total, setTotal] = useState(0);
  const [counts, setCounts] = useState<Counts | null>(null);
  const [teams, setTeams] = useState<{ name: string; people: number }[]>([]);
  const [loading, setLoading] = useState(true);
  const [openRows, setOpenRows] = useState<Set<string>>(new Set());
  const seq = useRef(0);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      setQuery(q.trim());
      setPage(1);
    }, 250);
    return () => window.clearTimeout(timer);
  }, [q]);

  useEffect(() => saveView(columns, perPage), [columns, perPage]);

  async function load(): Promise<void> {
    const mine = ++seq.current;
    setLoading(true);
    try {
      const params = new URLSearchParams({ q: query, team, filter, sort, dir, page: String(page), per_page: String(perPage) });
      const res = await api('GET', `/api/v1/captainimport/jobs/${jobId}/people?${params.toString()}`);
      if (mine !== seq.current) {
        return;
      }
      if (!res.ok) {
        toast.error(formatApiError(res.data));
        return;
      }
      setPeople(Array.isArray(res.data.people) ? (res.data.people as Person[]) : []);
      setTotal(Number(res.data.total ?? 0));
      setCounts((res.data.counts as Counts) ?? null);
      setTeams(Array.isArray(res.data.teams) ? (res.data.teams as { name: string; people: number }[]) : []);
      if (Number(res.data.page ?? page) !== page) {
        setPage(Number(res.data.page));
      }
    } finally {
      if (mine === seq.current) {
        setLoading(false);
      }
    }
  }

  useEffect(() => {
    void load();
  }, [jobId, query, team, filter, sort, dir, page, perPage]);

  async function patch(sourceKey: string, body: Record<string, unknown>): Promise<void> {
    const res = await api('POST', `/api/v1/captainimport/jobs/${jobId}/decisions`, { source_key: sourceKey, ...body });
    if (!res.ok) {
      toast.error(formatApiError(res.data));
      return;
    }
    await load();
    await onChanged();
  }

  async function skip(body: { source_keys?: string[]; all_blocked?: boolean; skip: boolean }): Promise<void> {
    const res = await api('POST', `/api/v1/captainimport/jobs/${jobId}/steps/people/skip`, body);
    if (!res.ok) {
      toast.error(formatApiError(res.data));
      return;
    }
    toast.success(t(body.skip ? 'skip.toast_out' : 'skip.toast_in', { n: String(res.data.changed ?? 0) }));
    await load();
    await onChanged();
  }

  function sortBy(key: ColumnKey): void {
    if (!SORTABLE.has(key)) {
      return;
    }
    if (sort === key) {
      setDir(dir === 'asc' ? 'desc' : 'asc');
    } else {
      setSort(key as SortKey);
      setDir('asc');
    }
    setPage(1);
  }

  function clearFilters(): void {
    setQ('');
    setQuery('');
    setTeam('');
    setFilter('all');
    setPage(1);
  }

  const filtered = query !== '' || team !== '' || filter !== 'all';

  const tabs = FILTERS.filter((key) => key === 'all' || key === 'ready' || (counts?.[key] ?? 0) > 0).map((key) => ({
    id: key,
    label: t(`people.filter.${key}`),
    count: counts?.[key] ?? 0,
    tone:
      key === 'blockers' ? ('bad' as const) : key === 'problems' ? ('warn' as const) : key === 'skipped' ? ('muted' as const) : key === 'ready' ? ('ok' as const) : undefined,
  }));

  return (
    <div className="ci-grid captainimport-people">
      <FilterTabs
        tabs={tabs}
        current={filter}
        onChange={(id) => {
          setFilter(id as keyof Counts);
          setPage(1);
        }}
      />

      <div className="ci-toolbar">
        <label className="ci-search" title={t('help.people_search')}>
          <span className="ci-search-icon" aria-hidden="true">
            ⌕
          </span>
          <span className="ci-sr">{t('people.search')}</span>
          <input type="search" value={q} placeholder={t('people.search_hint')} onChange={(e) => setQ(e.target.value)} />
        </label>
        <label className="ci-select">
          <span>{t('people.team')}</span>
          <select
            value={team}
            title={t('help.people_team')}
            onChange={(e) => {
              setTeam(e.target.value);
              setPage(1);
            }}
          >
            <option value="">{t('people.any_team')}</option>
            {teams.map((row) => (
              <option key={row.name} value={row.name}>
                {row.name} ({row.people})
              </option>
            ))}
          </select>
        </label>
        <ColumnPicker<ColumnKey>
          groups={GROUPS.map((group): ColumnGroup<ColumnKey> => ({ title: t(group.title), columns: group.columns }))}
          visible={columns}
          locked={FIXED_COLUMNS}
          defaults={DEFAULT_COLUMNS}
          label={(key) => t(`people.col.${key}`)}
          onChange={setColumns}
        />
        {!viewOnly && (counts?.blockers ?? 0) > 0 ? (
          <Button
            variant="secondary"
            title={t('help.skip_all_blocked')}
            onClick={() => void skip({ all_blocked: true, skip: true })}
          >
            {t('skip.all_blocked', { n: String(counts?.blockers ?? 0) })}
          </Button>
        ) : null}
        {filtered ? (
          <button type="button" className="ci-link" onClick={clearFilters}>
            {t('people.clear')}
          </button>
        ) : null}
      </div>

      <div className={`ci-table-wrap${loading ? ' is-loading' : ''}`}>
        <table className="ci-table captainimport-people-table" aria-busy={loading}>
          <thead>
            <tr>
              {columns.map((key) => {
                const active = sort === key;
                const label = t(`people.col.${key}`);
                return (
                  <th
                    key={key}
                    className={`captainimport-col-${key}`}
                    aria-sort={active ? (dir === 'asc' ? 'ascending' : 'descending') : undefined}
                  >
                    {SORTABLE.has(key) ? (
                      <button
                        type="button"
                        className={`captainimport-sort${active ? ' is-active' : ''}`}
                        title={t('people.sort_by', { col: label })}
                        onClick={() => sortBy(key)}
                      >
                        {key === 'status' ? <ColHelp label={label} help={t(`help.people_col.${key}`)} /> : label}
                        <span className="captainimport-sort-mark" aria-hidden="true">
                          {active ? (dir === 'asc' ? '▲' : '▼') : '↕'}
                        </span>
                      </button>
                    ) : (
                      label
                    )}
                  </th>
                );
              })}
            </tr>
          </thead>
          <tbody>
            {people.map((person) => (
              <PersonRow
                key={person.id}
                person={person}
                columns={columns}
                viewOnly={viewOnly}
                onPatch={(body) => void patch(person.source_key, body)}
                onSkip={(out) => void skip({ source_keys: [person.source_key], skip: out })}
                open={openRows.has(person.id)}
                onToggle={() =>
                  setOpenRows((prev) => {
                    const next = new Set(prev);
                    if (next.has(person.id)) {
                      next.delete(person.id);
                    } else {
                      next.add(person.id);
                    }
                    return next;
                  })
                }
              />
            ))}
          </tbody>
        </table>
        {!loading && people.length === 0 ? (
          <div className="ci-empty">
            {filtered ? t('people.none_filtered') : t('people.none')}
            {filtered ? (
              <>
                {' '}
                <button type="button" className="ci-link" onClick={clearFilters}>
                  {t('people.clear')}
                </button>
              </>
            ) : null}
          </div>
        ) : null}
      </div>

      <GridFooter
        page={page}
        perPage={perPage}
        total={total}
        onPage={setPage}
        onPerPage={(size) => {
          setPerPage(size);
          setPage(1);
        }}
      />
    </div>
  );
}

function PersonRow({
  person,
  columns,
  viewOnly,
  onPatch,
  onSkip,
  open,
  onToggle,
}: {
  person: Person;
  columns: ColumnKey[];
  viewOnly: boolean;
  open: boolean;
  onToggle: () => void;
  onPatch: (body: Record<string, unknown>) => void;
  onSkip: (out: boolean) => void;
}) {
  const t = useT('captainimport');
  const p = person.payload ?? {};
  const decision = person.decision ?? {};
  const issues = person.issues ?? [];
  const blockers = issues.filter((issue) => issue.severity === 'blocker');
  const notes = issues.filter((issue) => issue.severity === 'warning' || issue.severity === 'info');
  const emailTaken = issues.find((issue) => issue.code === 'email_taken' || issue.code === 'email_duplicate_in_import');
  const loginIssue = issues.find((issue) => issue.code === 'login_taken' || issue.code === 'invalid_login');
  const username = String(decision.username ?? '') || text(p, 'username');
  const email = decision.drop_email ? '' : String(decision.email ?? '') || text(p, 'email');
  const name = text(p, 'display_name') || username;
  const teams = person.teams ?? [];

  function plain(value: string) {
    return value !== '' ? (
      <span className="captainimport-ellipsis" title={value}>
        {value}
      </span>
    ) : (
      <span className="captainimport-dim">—</span>
    );
  }

  function cell(key: ColumnKey) {
    switch (key) {
      case 'name':
        return <span className="ax-cell-title">{name}</span>;
      case 'username':
        return <code className="captainimport-mono">{username || '—'}</code>;
      case 'extension':
        return <span className="captainimport-mono">{text(p, 'default_extension') || '—'}</span>;
      case 'email':
        return plain(email);
      case 'teams':
        return teams.length === 0 ? (
          <span className="captainimport-dim">—</span>
        ) : (
          <span className="captainimport-tags" title={teams.join(', ')}>
            {teams.slice(0, 2).map((team) => (
              <span key={team} className="captainimport-tag">
                {team}
              </span>
            ))}
            {teams.length > 2 ? <span className="captainimport-tag is-more">+{teams.length - 2}</span> : null}
          </span>
        );
      case 'status':
        return (
          <div className="ci-status-cell">
            <StatusPill state={STATE[person.check]} />
            <NotesChip issues={issues} open={open} onToggle={onToggle} />
          </div>
        );
      default:
        return plain(text(p, key));
    }
  }

  return (
    <>
      <tr className={`ci-row is-${STATE[person.check]}${open ? ' is-open' : ''}`}>
        {columns.map((key) => (
          <td key={key} className={`captainimport-col-${key}`}>
            {cell(key)}
          </td>
        ))}
      </tr>
      {open ? (
        <tr className="ci-detail-row">
          <td colSpan={columns.length}>
            <div className="ci-detail">
              <div className="ci-detail-notes">
                <h4>{t('grid.notes_title')}</h4>
                {person.check === 'skipped' ? <p className="ci-dim">{t('skip.people_note')}</p> : <IssueList issues={[...blockers, ...notes]} />}
              </div>
              <div className="ci-detail-fix">
                {loginIssue || emailTaken ? <h4>{t('grid.fix_title')}</h4> : null}
                {loginIssue ? (
                  <FixInput
                    label={t('field.username')}
                    help={t('help.usernameOverride')}
                    value={String(decision.username ?? loginIssue.suggestion?.username ?? '')}
                    disabled={viewOnly}
                    onCommit={(next) => onPatch({ username: next })}
                  />
                ) : null}
                {emailTaken ? (
                  <div className="captainimport-people-fixrow">
                    <FixInput
                      label={t('field.email')}
                      help={t('help.emailOverride')}
                      value={String(decision.email ?? '')}
                      disabled={viewOnly}
                      onCommit={(next) => onPatch({ email: next, drop_email: false, link_login: '' })}
                    />
                    <Button variant="secondary" disabled={viewOnly} onClick={() => onPatch({ drop_email: true, email: '', link_login: '' })}>
                      {t('choice.dropEmail')}
                    </Button>
                  </div>
                ) : null}
                <div className="ci-detail-actions">
                  {person.check === 'skipped' ? (
                    <button type="button" className="ci-row-btn" disabled={viewOnly} onClick={() => onSkip(false)}>
                      {t('skip.undo')}
                    </button>
                  ) : person.check !== 'ready' ? (
                    <button type="button" className="ci-row-btn" title={t('help.skip_one')} disabled={viewOnly} onClick={() => onSkip(true)}>
                      {t('skip.one')}
                    </button>
                  ) : null}
                </div>
              </div>
            </div>
          </td>
        </tr>
      ) : null}
    </>
  );
}

function FixInput({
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
    <label className="captainimport-people-fix">
      <span>{label}</span>
      <input
        value={draft}
        disabled={disabled}
        onChange={(e) => setDraft(e.target.value)}
        onBlur={() => {
          const next = draft.trim();
          if (next !== '' && next !== value.trim()) {
            onCommit(next);
          }
        }}
      />
      <small>{help}</small>
    </label>
  );
}
