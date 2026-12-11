import { useEffect, useMemo, useRef, useState } from 'react';
import { ColumnPicker, type ColumnGroup } from './ColumnPicker';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Badge, Button, ColHelp, useToast } from '@captaincore/ui';
import { FilterTabs, GridFooter, NotesChip, StatusPill, type RowState } from './grid';
import { issueText, type Issue } from './rows';

const STATE: Record<Check, RowState> = { ready: 'ready', check: 'check', blocked: 'blocked', skipped: 'skipped' };

type Check = 'ready' | 'check' | 'blocked' | 'skipped';

type Phone = { type: string; label: string; max_contacts: number };

type Summary = {
  number?: string;
  name?: string;
  email?: string;
  call_waiting?: boolean | null;
  person?: string;
  person_new?: boolean;
  phones?: Phone[];
  phone_count?: number;
  mailbox?: boolean;
  mailbox_email?: boolean;
  outbound_cid?: string;
  fwd_always?: string;
  fwd_busy?: string;
  fwd_noanswer?: string;
  dnd?: boolean;
  record_inbound?: string;
  record_outbound?: string;
  ring_timeout?: number;
  language?: string;
  call_group?: string;
  pickup_group?: string;
  follow_me?: boolean;
};

type Desk = {
  id: string;
  source_key: string;
  check: Check;
  number: string;
  summary: Summary;
  not_in_backup?: string[];
  issues?: Issue[];
  decision?: Record<string, unknown>;
};

type Counts = {
  all: number;
  ready: number;
  problems: number;
  blockers: number;
  skipped: number;
  new_person: number;
  browser: number;
  forwarding: number;
  no_phone: number;
  no_mailbox: number;
};

type Totals = {
  desks: number;
  phones: number;
  desk_phones: number;
  browser_phones: number;
  mailboxes: number;
  new_people: number;
};

type SortKey = 'number' | 'name' | 'person' | 'phones' | 'mailbox' | 'status';
type ColumnKey =
  | 'number'
  | 'name'
  | 'person'
  | 'email'
  | 'phone'
  | 'vm'
  | 'vm_email'
  | 'dnd'
  | 'cw'
  | 'cf'
  | 'cfb'
  | 'cfna'
  | 'fmfm'
  | 'sign_ins'
  | 'outbound_cid'
  | 'recording'
  | 'ring_timeout'
  | 'language'
  | 'call_group'
  | 'pickup_group'
  | 'status';

const FILTERS: (keyof Counts)[] = ['all', 'ready', 'problems', 'blockers', 'skipped', 'new_person', 'browser', 'forwarding', 'no_phone', 'no_mailbox'];
/** Column => server sort key. */
const SORT_BY: Partial<Record<ColumnKey, SortKey>> = {
  number: 'number',
  name: 'name',
  person: 'person',
  phone: 'phones',
  vm: 'mailbox',
  status: 'status',
};
const GROUPS: { title: string; columns: ColumnKey[] }[] = [
  { title: 'desks.group.desk', columns: ['number', 'name', 'person', 'email'] },
  { title: 'desks.group.phone', columns: ['phone', 'sign_ins'] },
  { title: 'desks.group.voicemail', columns: ['vm', 'vm_email'] },
  { title: 'desks.group.calls', columns: ['dnd', 'cw', 'cf', 'cfb', 'cfna', 'fmfm', 'ring_timeout'] },
  { title: 'desks.group.more', columns: ['outbound_cid', 'recording', 'language', 'call_group', 'pickup_group'] },
  { title: 'desks.group.check', columns: ['status'] },
];
const ALL_COLUMNS: ColumnKey[] = GROUPS.flatMap((group) => group.columns);
const DEFAULT_COLUMNS: ColumnKey[] = ['number', 'name', 'person', 'email', 'phone', 'vm', 'vm_email', 'dnd', 'cw', 'cf', 'cfb', 'cfna', 'fmfm', 'status'];
const FIXED_COLUMNS = new Set<ColumnKey>(['number', 'status']);
const SIZES = [25, 50, 100, 200];
const STORE = 'captainimport.desks.view';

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

export function DesksList({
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
  const [filter, setFilter] = useState<keyof Counts>('all');
  const [sort, setSort] = useState<SortKey>('number');
  const [dir, setDir] = useState<'asc' | 'desc'>('asc');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(initial.perPage);
  const [columns, setColumns] = useState<ColumnKey[]>(initial.columns);
  const [desks, setDesks] = useState<Desk[]>([]);
  const [total, setTotal] = useState(0);
  const [counts, setCounts] = useState<Counts | null>(null);
  const [totals, setTotals] = useState<Totals | null>(null);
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
      const params = new URLSearchParams({ q: query, filter, sort, dir, page: String(page), per_page: String(perPage) });
      const res = await api('GET', `/api/v1/captainimport/jobs/${jobId}/desks?${params.toString()}`);
      if (mine !== seq.current) {
        return;
      }
      if (!res.ok) {
        toast.error(formatApiError(res.data));
        return;
      }
      setDesks(Array.isArray(res.data.desks) ? (res.data.desks as Desk[]) : []);
      setTotal(Number(res.data.total ?? 0));
      setCounts((res.data.counts as Counts) ?? null);
      setTotals((res.data.totals as Totals) ?? null);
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
  }, [jobId, query, filter, sort, dir, page, perPage]);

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
    const res = await api('POST', `/api/v1/captainimport/jobs/${jobId}/steps/desks/skip`, body);
    if (!res.ok) {
      toast.error(formatApiError(res.data));
      return;
    }
    toast.success(t(body.skip ? 'skip.toast_out' : 'skip.toast_in', { n: String(res.data.changed ?? 0) }));
    await load();
    await onChanged();
  }

  function sortBy(key: ColumnKey): void {
    const by = SORT_BY[key];
    if (!by) {
      return;
    }
    if (sort === by) {
      setDir(dir === 'asc' ? 'desc' : 'asc');
    } else {
      setSort(by);
      setDir('asc');
    }
    setPage(1);
  }

  function clearFilters(): void {
    setQ('');
    setQuery('');
    setFilter('all');
    setPage(1);
  }

  const filtered = query !== '' || filter !== 'all';
  const tabs = FILTERS.filter((key) => key === 'all' || key === 'ready' || (counts?.[key] ?? 0) > 0).map((key) => ({
    id: key,
    label: t(`desks.filter.${key}`),
    count: counts?.[key] ?? 0,
    tone:
      key === 'blockers' ? ('bad' as const) : key === 'problems' ? ('warn' as const) : key === 'skipped' ? ('muted' as const) : key === 'ready' ? ('ok' as const) : undefined,
  }));

  return (
    <div className="ci-grid captainimport-people">
      {totals ? (
        <section className="captainimport-explain" aria-label={t('desks.explain.title')}>
          <h3>{t('desks.explain.title')}</h3>
          <p className="captainimport-lede">{t('desks.explain.lede')}</p>
          <div className="captainimport-explain-grid">
            <div className="captainimport-explain-card">
              <strong>{t('desks.explain.desks', { n: String(totals.desks) })}</strong>
              <p>{t('desks.explain.desks_body')}</p>
            </div>
            <div className="captainimport-explain-card">
              <strong>{t('desks.explain.phones', { n: String(totals.phones) })}</strong>
              <span className="ax-cell-sub">
                {t('desks.explain.phones_split', { desk: String(totals.desk_phones), browser: String(totals.browser_phones) })}
              </span>
              <p>{t('desks.explain.phones_body')}</p>
            </div>
            <div className="captainimport-explain-card">
              <strong>{t('desks.explain.mailboxes', { n: String(totals.mailboxes) })}</strong>
              <p>{t('desks.explain.mailboxes_body')}</p>
            </div>
            {totals.new_people > 0 ? (
              <div className="captainimport-explain-card">
                <strong>{t('desks.explain.people', { n: String(totals.new_people) })}</strong>
                <p>{t('desks.explain.people_body')}</p>
              </div>
            ) : null}
          </div>
          <p className="captainimport-explain-note">{t('desks.explain.not_copied')}</p>
          <p className="captainimport-explain-note">{t('desks.explain.nothing_yet')}</p>
        </section>
      ) : null}

      <FilterTabs
        tabs={tabs}
        current={filter}
        onChange={(id) => {
          setFilter(id as keyof Counts);
          setPage(1);
        }}
      />

      <div className="ci-toolbar">
        <label className="ci-search" title={t('help.desks_search')}>
          <span className="ci-search-icon" aria-hidden="true">
            ⌕
          </span>
          <span className="ci-sr">{t('people.search')}</span>
          <input type="search" value={q} placeholder={t('desks.search_hint')} onChange={(e) => setQ(e.target.value)} />
        </label>
        <ColumnPicker<ColumnKey>
          groups={GROUPS.map((group): ColumnGroup<ColumnKey> => ({ title: t(group.title), columns: group.columns }))}
          visible={columns}
          locked={FIXED_COLUMNS}
          defaults={DEFAULT_COLUMNS}
          label={(key) => t(`desks.colname.${key}`)}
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
              {columns.map((key: ColumnKey) => {
                const by = SORT_BY[key];
                const active = by !== undefined && sort === by;
                const label = t(`desks.col.${key}`);
                const help = t(`help.desks_col.${key}`);
                const head = help !== `help.desks_col.${key}` ? <ColHelp label={label} help={help} /> : label;
                return (
                  <th
                    key={key}
                    title={t(`desks.colname.${key}`) !== label ? t(`desks.colname.${key}`) : undefined}
                    className={`captainimport-col-${key}`}
                    aria-sort={active ? (dir === 'asc' ? 'ascending' : 'descending') : undefined}
                  >
                    {by ? (
                      <button
                        type="button"
                        className={`captainimport-sort${active ? ' is-active' : ''}`}
                        title={t('people.sort_by', { col: label })}
                        onClick={() => sortBy(key)}
                      >
                        {head}
                        <span className="captainimport-sort-mark" aria-hidden="true">
                          {active ? (dir === 'asc' ? '▲' : '▼') : '↕'}
                        </span>
                      </button>
                    ) : (
                      head
                    )}
                  </th>
                );
              })}
            </tr>
          </thead>
          <tbody>
            {desks.map((desk) => (
              <DeskRow
                key={desk.id}
                desk={desk}
                columns={columns}
                viewOnly={viewOnly}
                onPatch={(body) => void patch(desk.source_key, body)}
                onSkip={(out) => void skip({ source_keys: [desk.source_key], skip: out })}
                open={openRows.has(desk.id)}
                onToggle={() =>
                  setOpenRows((prev) => {
                    const next = new Set(prev);
                    if (next.has(desk.id)) {
                      next.delete(desk.id);
                    } else {
                      next.add(desk.id);
                    }
                    return next;
                  })
                }
              />
            ))}
          </tbody>
        </table>
        {!loading && desks.length === 0 ? (
          <div className="ci-empty">
            {filtered ? t('desks.none_filtered') : t('desks.none')}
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

function DeskRow({
  desk,
  columns,
  viewOnly,
  onPatch,
  onSkip,
  open,
  onToggle,
}: {
  desk: Desk;
  columns: ColumnKey[];
  viewOnly: boolean;
  open: boolean;
  onToggle: () => void;
  onPatch: (body: Record<string, unknown>) => void;
  onSkip: (out: boolean) => void;
}) {
  const t = useT('captainimport');
  const s = desk.summary ?? {};
  const decision = desk.decision ?? {};
  const issues = desk.issues ?? [];
  const blockers = issues.filter((issue) => issue.severity === 'blocker');
  const notes = issues.filter((issue) => issue.severity !== 'blocker' && issue.code !== 'desk_without_login');
  const renumber = issues.find((issue) => issue.code === 'invalid_number' || issue.code === 'number_conflict');
  const phones = s.phones ?? [];
  const phoneCount = s.phone_count ?? phones.length;

  function dim(value: string = '—') {
    return <span className="captainimport-dim">{value}</span>;
  }

  function issueLine(issue: Issue): string {
    if (issue.code === 'no_equivalent' && issue.field) {
      const label = t(`desks.setting.${issue.field}`);
      return t('desks.issue.no_equivalent', { setting: label !== `desks.setting.${issue.field}` ? label : issue.field });
    }
    if (issue.code === 'email_owner_suggestion') {
      return t('desks.issue.email_owner_suggestion');
    }
    return issueText(t, issue);
  }

  function rec(value: string | undefined): string {
    const key = `desks.rec.${value || 'default'}`;
    const label = t(key);
    return label !== key ? label : value || '';
  }

  function onOff(on: boolean, title?: string) {
    return (
      <span title={title || undefined}>
        <Badge tone={on ? 'ok' : 'muted'}>{on ? t('desks.on') : t('desks.off')}</Badge>
      </span>
    );
  }

  function fwd(to: string | undefined) {
    const target = (to ?? '').trim();
    return onOff(target !== '', target !== '' ? t('desks.fwd.to', { to: target }) : undefined);
  }

  function cell(key: ColumnKey) {
    switch (key) {
      case 'number':
        return (
          <>
            <code>{desk.number || '—'}</code>
            {desk.number !== (s.number ?? '') && s.number ? (
              <div className="ax-cell-sub">{t('desks.was_number', { number: s.number })}</div>
            ) : null}
          </>
        );
      case 'name':
        return s.name ? <span className="captainimport-ellipsis" title={s.name}>{s.name}</span> : dim();
      case 'person':
        return s.person ? (
          <>
            <span className="captainimport-ellipsis" title={s.person}>{s.person}</span>
            {s.person_new ? <div className="ax-cell-sub">{t('desks.person_new')}</div> : null}
          </>
        ) : (
          dim(t('desks.no_owner'))
        );
      case 'email':
        return s.email ? <span className="captainimport-ellipsis" title={s.email}>{s.email}</span> : dim();
      case 'phone': {
        if (phoneCount === 0) {
          return (
            <span title={t('desks.phone.virtual_help')}>
              <Badge tone="muted">{t('desks.phone.virtual')}</Badge>
            </span>
          );
        }
        const browser = phones.filter((ph) => ph.type === 'webrtc').length;
        const sip = phoneCount - browser;
        return (
          <span className="captainimport-badges" title={phones.map((ph) => ph.label).filter((v) => v).join(', ')}>
            {sip > 0 ? <Badge tone="ok">{sip > 1 ? t('desks.phone.sip_n', { n: String(sip) }) : t('desks.phone.sip')}</Badge> : null}
            {browser > 0 ? (
              <Badge tone="ok">{browser > 1 ? t('desks.phone.browser_n', { n: String(browser) }) : t('desks.phone.browser')}</Badge>
            ) : null}
          </span>
        );
      }
      case 'sign_ins':
        return phoneCount === 0 ? dim() : phones.map((ph) => String(ph.max_contacts || 1)).join(', ');
      case 'vm':
        return onOff(s.mailbox === true);
      case 'vm_email':
        return s.mailbox ? onOff(s.mailbox_email === true, s.mailbox_email ? t('desks.mailbox.email') : undefined) : dim();
      case 'dnd':
        return onOff(s.dnd === true);
      case 'cw':
        return s.call_waiting === null || s.call_waiting === undefined
          ? <span title={t('desks.not_in_backup_help')}>{dim(t('desks.default'))}</span>
          : onOff(s.call_waiting);
      case 'cf':
        return fwd(s.fwd_always);
      case 'cfb':
        return fwd(s.fwd_busy);
      case 'cfna':
        return fwd(s.fwd_noanswer);
      case 'fmfm':
        return onOff(s.follow_me === true);
      case 'outbound_cid':
        return s.outbound_cid ? <code>{s.outbound_cid}</code> : dim(t('desks.cid.own'));
      case 'recording':
        return (
          <span className="captainimport-nowrap">
            {t('desks.rec.in', { mode: rec(s.record_inbound) })} · {t('desks.rec.out', { mode: rec(s.record_outbound) })}
          </span>
        );
      case 'ring_timeout':
        return s.ring_timeout ? t('desks.seconds', { n: String(s.ring_timeout) }) : dim(t('desks.default'));
      case 'language':
        return s.language || dim(t('desks.default'));
      case 'call_group':
        return s.call_group || dim();
      case 'pickup_group':
        return s.pickup_group || dim();
      case 'status':
        return (
          <div className="ci-status-cell">
            <StatusPill state={STATE[desk.check]} />
            <NotesChip issues={[...issues, ...(desk.not_in_backup ?? []).map((f) => ({ severity: 'info', code: `nib_${f}` }))]} open={open} onToggle={onToggle} />
          </div>
        );
      default:
        return dim();
    }
  }

  const lines = [...blockers.map((issue) => ({ tone: 'blocker', text: issueLine(issue) })), ...notes.map((issue) => ({ tone: issue.severity, text: issueLine(issue) }))];
  if ((desk.not_in_backup ?? []).length > 0) {
    lines.push({
      tone: 'info',
      text: t('desks.issue.not_in_backup', { settings: (desk.not_in_backup ?? []).map((f) => t(`desks.setting.${f}`)).join(', ') }),
    });
  }

  return (
    <>
      <tr className={`ci-row is-${STATE[desk.check]}${open ? ' is-open' : ''}`}>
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
                {desk.check === 'skipped' ? (
                  <p className="ci-dim">{t('skip.desks_note')}</p>
                ) : lines.length === 0 ? (
                  <p className="ci-dim">{t('grid.no_notes')}</p>
                ) : (
                  <ul className="ci-issues">
                    {lines.map((line, i) => (
                      <li key={i} className={`is-${line.tone}`}>
                        <span className="ci-issue-mark" aria-hidden="true" />
                        <span>{line.text}</span>
                      </li>
                    ))}
                  </ul>
                )}
              </div>
              <div className="ci-detail-fix">
                {renumber ? (
                  <>
                    <h4>{t('grid.fix_title')}</h4>
                    <RenumberInput
                      value={String(decision.number ?? renumber.suggestion?.number ?? '')}
                      disabled={viewOnly}
                      onCommit={(next) => onPatch({ number: next })}
                    />
                  </>
                ) : null}
                <div className="ci-detail-actions">
                  {desk.check === 'skipped' ? (
                    <button type="button" className="ci-row-btn" disabled={viewOnly} onClick={() => onSkip(false)}>
                      {t('skip.undo')}
                    </button>
                  ) : desk.check !== 'ready' ? (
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

function RenumberInput({ value, disabled, onCommit }: { value: string; disabled: boolean; onCommit: (next: string) => void }) {
  const t = useT('captainimport');
  const [draft, setDraft] = useState(value);
  useEffect(() => setDraft(value), [value]);
  return (
    <label className="captainimport-people-fix">
      <span>{t('desks.new_number')}</span>
      <input
        inputMode="numeric"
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
      <small>{t('help.renumber')}</small>
    </label>
  );
}
