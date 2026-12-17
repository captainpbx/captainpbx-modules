import { useDeferredValue, useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import {
  Badge,
  Button,
  CellTitle,
  DataTable,
  FilterBar,
  FilterSelect,
  Modal,
  Page,
  RangeBar,
  SearchBox,
  Table,
} from '@captaincore/ui';
import './audit.css';

export const routePath = '/audit';
const PAGE_SIZE = 25;

type Change = { entity: string; field: string; before: string | null; after: string | null };
type RequestFact = { label: string; value: string };
type EventRow = {
  id: string;
  when: string;
  who: string;
  who_id?: string | null;
  action: string;
  action_key: string;
  entity: string;
  what: string;
  details: { ip?: string | null; request?: RequestFact[]; changes: Change[] };
};
type Actor = { id: string; username: string };
type DatePreset = 'today' | 'yesterday' | '7d' | '';

function badgeTone(key: string): 'muted' | 'ok' | 'warn' | 'bad' {
  if (key === 'created' || key === 'login') {
    return 'ok';
  }
  if (key === 'deleted' || key === 'login_failed') {
    return 'bad';
  }
  if (key === 'updated') {
    return 'warn';
  }
  return 'muted';
}

function pad(n: number): string {
  return String(n).padStart(2, '0');
}

function toLocalInput(d: Date): string {
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

function startOfDay(d: Date): Date {
  const x = new Date(d);
  x.setHours(0, 0, 0, 0);
  return x;
}

function endOfDay(d: Date): Date {
  const x = new Date(d);
  x.setHours(23, 59, 0, 0);
  return x;
}

function presetRange(key: DatePreset): { from: string; to: string } {
  const now = new Date();
  if (key === 'today') {
    return { from: toLocalInput(startOfDay(now)), to: toLocalInput(endOfDay(now)) };
  }
  if (key === 'yesterday') {
    const y = new Date(now);
    y.setDate(y.getDate() - 1);
    return { from: toLocalInput(startOfDay(y)), to: toLocalInput(endOfDay(y)) };
  }
  if (key === '7d') {
    const a = new Date(now);
    a.setDate(a.getDate() - 6);
    return { from: toLocalInput(startOfDay(a)), to: toLocalInput(endOfDay(now)) };
  }
  return { from: '', to: '' };
}

function toApiDateTime(local: string, endOfMinute = false): string {
  const raw = local.trim().replace('T', ' ');
  const full = raw.match(/^(\d{4}-\d{2}-\d{2})[ ](\d{2}):(\d{2})(?::(\d{2}))?/);
  if (!full) {
    return raw;
  }
  const sec = full[4] ?? (endOfMinute ? '59' : '00');
  return `${full[1]} ${full[2]}:${full[3]}:${sec}`;
}

export function AuditPage() {
  const t = useT('audit');
  const [rows, setRows] = useState<EventRow[]>([]);
  const [actors, setActors] = useState<Actor[]>([]);
  const [timezone, setTimezone] = useState('UTC');
  const [page, setPage] = useState(1);
  const [pageCount, setPageCount] = useState<number | undefined>(undefined);
  const [total, setTotal] = useState<number | null>(null);
  const [hasMore, setHasMore] = useState(false);
  const [who, setWho] = useState('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [preset, setPreset] = useState<DatePreset>('');
  const [filter, setFilter] = useState('');
  const deferredFilter = useDeferredValue(filter);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [open, setOpen] = useState<EventRow | null>(null);

  useEffect(() => {
    setPage(1);
  }, [deferredFilter, who, from, to]);

  useEffect(() => {
    let cancelled = false;
    void (async () => {
      const res = await api('GET', '/api/v1/audit/actors');
      if (cancelled || !res.ok) {
        return;
      }
      setActors(Array.isArray(res.data.actors) ? (res.data.actors as Actor[]) : []);
      if (typeof res.data.timezone === 'string' && res.data.timezone !== '') {
        setTimezone(res.data.timezone);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, []);

  useEffect(() => {
    let cancelled = false;
    const params = new URLSearchParams({
      page: String(page),
      per_page: String(PAGE_SIZE),
      q: deferredFilter.trim(),
    });
    if (who.trim() !== '') {
      params.set('who', who.trim());
    }
    if (from.trim() !== '') {
      params.set('from', toApiDateTime(from, false));
    }
    if (to.trim() !== '') {
      params.set('to', toApiDateTime(to, true));
    }
    setLoading(true);
    setError(null);
    void (async () => {
      const res = await api('GET', `/api/v1/audit?${params.toString()}`);
      if (cancelled) {
        return;
      }
      if (!res.ok) {
        setError(typeof res.data.error === 'string' ? res.data.error : t('error.load'));
        setRows([]);
        setLoading(false);
        return;
      }
      setRows(Array.isArray(res.data.events) ? (res.data.events as EventRow[]) : []);
      setTotal(typeof res.data.total === 'number' ? res.data.total : null);
      setPageCount(typeof res.data.page_count === 'number' ? Math.max(1, res.data.page_count) : undefined);
      setHasMore(res.data.has_more === true);
      if (typeof res.data.page === 'number' && res.data.page !== page) {
        setPage(res.data.page);
      }
      if (typeof res.data.timezone === 'string' && res.data.timezone !== '') {
        setTimezone(res.data.timezone);
      }
      setLoading(false);
    })();
    return () => {
      cancelled = true;
    };
  }, [page, deferredFilter, who, from, to, t]);

  function applyPreset(next: DatePreset): void {
    setPreset(next);
    const range = presetRange(next);
    setFrom(range.from);
    setTo(range.to);
  }

  const requestFacts = open?.details.request ?? [];
  const filtered = deferredFilter.trim() !== '' || who.trim() !== '' || from.trim() !== '' || to.trim() !== '';

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede', { timezone })}
      loading={loading && rows.length === 0}
    >
      <RangeBar
        type="datetime-local"
        presets={(['today', 'yesterday', '7d'] as const)
          .map((key) => ({ key: key as string, label: t(`filter.${key}`) }))
          .concat({ key: 'all', label: t('filter.all') })}
        value={preset || (from || to ? '' : 'all')}
        onPick={(key) => applyPreset((key === 'all' ? '' : key) as DatePreset)}
        from={from}
        to={to}
        onDates={(field, value) => {
          setPreset('');
          (field === 'from' ? setFrom : setTo)(value);
        }}
      />
      <FilterBar
        search={
          <SearchBox label={t('filter.search')} placeholder={t('placeholder.who_action_ip_or_item')} value={filter} onSearch={setFilter} />
        }
      >
        <FilterSelect
          label={t('filter.who')}
          value={who}
          onChange={setWho}
          options={[
            { value: '', label: t('filter.who_all') },
            ...actors.map((actor) => ({ value: actor.username, label: actor.username })),
          ]}
        />
      </FilterBar>
      <DataTable
        label={t('page.title')}
        loading={loading}
        error={error}
        rows={rows}
        rowKey={(row) => String(row.id)}
        onRow={setOpen}
        empty={<p>{filtered ? t('empty.no_match') : t('empty.none')}</p>}
        page={page}
        pageCount={pageCount ?? undefined}
        hasMore={hasMore}
        total={total ?? undefined}
        perPage={PAGE_SIZE}
        onPage={setPage}
        columns={[
          { key: 'when', label: t('col.when'), render: (row) => row.when || '—' },
          { key: 'who', label: t('col.who'), render: (row) => <CellTitle>{row.who}</CellTitle> },
          { key: 'action', label: t('col.action'), render: (row) => <Badge tone={badgeTone(row.action_key)}>{row.action}</Badge> },
          { key: 'what', label: t('col.what'), render: (row) => row.what },
          {
            key: 'open',
            label: t('action.details'),
            hideLabel: true,
            align: 'end',
            render: (row) => (
              <Button variant="ghost" viewOk onClick={() => setOpen(row)}>
                {t('action.details')}
              </Button>
            ),
          },
        ]}
      />

      {open ? (
        <Modal
          title={`${open.action}: ${open.what}`}
          eyebrow={open.who}
          hint={[open.when, timezone, open.details.ip].filter(Boolean).join(', ')}
          size="lg"
          onClose={() => setOpen(null)}
        >
          {requestFacts.length > 0 ? (
            <Table>
              <thead>
                <tr>
                  <th>{t('details.request')}</th>
                  <th>{t('details.value')}</th>
                </tr>
              </thead>
              <tbody>
                {requestFacts.map((fact) => (
                  <tr key={fact.label}>
                    <td>{fact.label}</td>
                    <td>{fact.value}</td>
                  </tr>
                ))}
              </tbody>
            </Table>
          ) : null}
          {open.details.changes.length === 0 ? (
            <p className="lede">{t('details.no_changes')}</p>
          ) : (
            <Table>
              <thead>
                <tr>
                  <th>{t('details.item')}</th>
                  <th>{t('details.field')}</th>
                  <th>{t('details.before')}</th>
                  <th>{t('details.after')}</th>
                </tr>
              </thead>
              <tbody>
                {open.details.changes.map((change, index) => (
                  <tr key={String(index)}>
                    <td>{change.entity}</td>
                    <td>{change.field}</td>
                    <td>{change.before ?? '—'}</td>
                    <td>{change.after ?? '—'}</td>
                  </tr>
                ))}
              </tbody>
            </Table>
          )}
        </Modal>
      ) : null}
    </Page>
  );
}
