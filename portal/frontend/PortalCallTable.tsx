import { useCallback, useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { AudioPlayer, Badge, Button, EmptyState, Pagination, Table } from '@captaincore/ui';
import { formatDuration, formatWhen, isMissed } from './format';
import type { PortalCall } from './types';

type Props = {
  myNumber: string;
  perPage?: number;
  emptyTitle: string;
  onDial?: (number: string) => void;
  dialDisabled?: boolean;
  compact?: boolean;
};

function asCalls(data: Record<string, unknown>): PortalCall[] {
  const items = data.items ?? data.records;
  return Array.isArray(items) ? (items as PortalCall[]) : [];
}

function asTotal(value: unknown): number | null {
  return typeof value === 'number' && Number.isFinite(value) ? value : null;
}

export function PortalCallTable({
  myNumber,
  perPage = 25,
  emptyTitle,
  onDial,
  dialDisabled = false,
  compact = false,
}: Props) {
  const t = useT('portal');
  const [rows, setRows] = useState<PortalCall[]>([]);
  const [page, setPage] = useState(1);
  const [total, setTotal] = useState<number | null>(null);
  const [pageCount, setPageCount] = useState<number | null>(null);
  const [hasMore, setHasMore] = useState(false);
  const [size, setSize] = useState(perPage);
  const [loading, setLoading] = useState(true);

  const load = useCallback(
    async (pageNum: number, pageSize: number) => {
      setLoading(true);
      const res = await api('GET', `/api/v1/cdr/calls?page=${pageNum}&per_page=${pageSize}`);
      setLoading(false);
      if (!res.ok) {
        setRows([]);
        setTotal(null);
        setPageCount(null);
        setHasMore(false);
        return;
      }
      const data = res.data as Record<string, unknown>;
      setRows(asCalls(data));
      const nextSize = Math.max(1, Number(data.per_page ?? pageSize));
      setSize(nextSize);
      setTotal(asTotal(data.total));
      setPageCount(asTotal(data.page_count));
      setHasMore(data.has_more === true);
      setPage(Math.max(1, Number(data.page ?? pageNum)));
    },
    [],
  );

  useEffect(() => {
    void load(1, perPage);
  }, [load, perPage]);

  function dirLabel(direction: string): string {
    const key = `calls.dir.${direction}`;
    const label = t(key);
    return label === key ? direction : label;
  }

  return (
    <div className={`portal-call-log${compact ? ' is-compact' : ''}`}>
      {rows.length === 0 && !loading ? (
        <EmptyState title={emptyTitle} />
      ) : (
        <Table className="portal-call-table" wrapClassName="portal-call-table-wrap">
          <thead>
            <tr>
              <th>{t('calls.when')}</th>
              <th>{t('calls.from')}</th>
              <th>{t('calls.to')}</th>
              {compact ? null : <th>{t('calls.direction')}</th>}
              <th>{t('calls.disposition')}</th>
              <th>{t('calls.duration')}</th>
              {compact ? null : <th>{t('calls.talk')}</th>}
              {compact ? null : <th>{t('calls.recording')}</th>}
            </tr>
          </thead>
          <tbody>
            {rows.map((row) => {
              const missed = isMissed(row.disposition, row.direction);
              const answered = row.disposition.toUpperCase() === 'ANSWERED';
              return (
                <tr key={row.id} className={missed ? 'is-missed' : undefined}>
                  <td>{formatWhen(row.start_at ?? row.end_at)}</td>
                  <td className={myNumber !== '' && row.source === myNumber ? 'is-mine' : undefined}>
                    {onDial && row.source ? (
                      <Button variant="ghost" onClick={() => onDial(row.source)} disabled={dialDisabled}>
                        {row.source}
                      </Button>
                    ) : (
                      row.source || '—'
                    )}
                  </td>
                  <td className={myNumber !== '' && row.destination === myNumber ? 'is-mine' : undefined}>
                    {onDial && row.destination ? (
                      <Button variant="ghost" onClick={() => onDial(row.destination)} disabled={dialDisabled}>
                        {row.destination}
                      </Button>
                    ) : (
                      row.destination || '—'
                    )}
                  </td>
                  {compact ? null : (
                    <td>
                      <Badge tone={row.direction === 'inbound' ? 'ok' : row.direction === 'outbound' ? 'warn' : 'muted'}>
                        {dirLabel(row.direction)}
                      </Badge>
                    </td>
                  )}
                  <td>
                    <Badge tone={missed ? 'bad' : answered ? 'ok' : 'muted'}>{row.disposition || '—'}</Badge>
                  </td>
                  <td>{formatDuration(row.duration)}</td>
                  {compact ? null : <td>{formatDuration(row.billsec ?? 0)}</td>}
                  {compact ? null : (
                    <td>{row.recording?.stream_url ? <AudioPlayer fetchUrl={row.recording.stream_url} /> : '—'}</td>
                  )}
                </tr>
              );
            })}
          </tbody>
        </Table>
      )}
      <Pagination
        page={page}
        pageCount={pageCount ?? undefined}
        hasMore={hasMore}
        onPage={(next) => void load(next, size)}
        total={total}
        perPage={size}
        numeric={!compact}
      />
    </div>
  );
}
