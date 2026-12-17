import { useCallback, useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { AudioPlayer, DataTable, type DataColumn } from '@captaincore/ui';
import { CallResult } from './CallResult';
import { formatDuration, formatWhen } from './format';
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

  function party(number: string) {
    if (!number) {
      return '—';
    }
    if (number === myNumber) {
      return <span className="portal-mine">{number}</span>;
    }
    return onDial ? (
      <button type="button" className="ax-linkbtn" onClick={() => onDial(number)} disabled={dialDisabled}>
        {number}
      </button>
    ) : (
      number
    );
  }

  const columns: DataColumn<PortalCall>[] = [
    { key: 'when', className: 'ax-cell-nowrap', label: t('calls.when'), render: (row) => formatWhen(row.start_at ?? row.end_at) },
    { key: 'from', label: t('calls.from'), render: (row) => party(row.source) },
    { key: 'to', label: t('calls.to'), render: (row) => party(row.destination) },
    { key: 'direction', label: t('calls.direction'), render: (row) => dirLabel(row.direction) },
    { key: 'result', label: t('calls.disposition'), render: (row) => <CallResult row={row} /> },
    { key: 'duration', label: t('calls.duration'), align: 'end', render: (row) => formatDuration(row.duration) },
    { key: 'talk', label: t('calls.talk'), align: 'end', render: (row) => formatDuration(row.billsec ?? 0) },
    {
      key: 'recording',
      label: t('calls.recording'),
      width: '12rem',
      render: (row) => (row.recording?.stream_url ? <AudioPlayer fetchUrl={row.recording.stream_url} /> : '—'),
    },
  ];

  return (
    <DataTable
      label={t('page.calls')}
      columns={compact ? columns.filter((column) => !['direction', 'talk', 'recording'].includes(column.key)) : columns}
      rows={rows}
      rowKey={(row) => row.id}
      loading={loading}
      empty={emptyTitle}
      page={page}
      pageCount={pageCount ?? undefined}
      hasMore={hasMore}
      total={total}
      perPage={size}
      onPage={(next) => void load(next, size)}
    />
  );
}
