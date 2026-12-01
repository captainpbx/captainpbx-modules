import { useCallback, useEffect, useState } from 'react';
import { api, axFetch } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, AudioPlayer, TranscriptPanel, Button, EmptyState, Page, Pagination, usePageLoading, useToast } from '@captaincore/ui';
import { recordingPlayable } from './recordingPlayable';
import './recordings.css';

function formatWhen(iso: string | null | undefined): string {
  if (!iso) {
    return '—';
  }
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? iso : d.toLocaleString();
}

type Row = {
  linkedid: string;
  start_at: string | null;
  source: string;
  destination: string;
  direction: string;
  billsec: number;
  bytes?: number;
  status?: string;
  disposition?: string;
  playable?: boolean;
  stream_url: string;
  download_url: string;
};

export function PortalRecordingsPage() {
  const t = useT('portal');
  const toast = useToast();
  const [rows, setRows] = useState<Row[]>([]);
  const [page, setPage] = useState(1);
  const [total, setTotal] = useState<number | null>(0);
  const [pageCount, setPageCount] = useState<number | null>(1);
  const [hasMore, setHasMore] = useState(false);
  const [error, setError] = useState('');
  const [loading, finishLoading] = usePageLoading();

  const load = useCallback(async (): Promise<void> => {
    try {
      const res = await api('GET', `/api/v1/recordings?page=${page}&per_page=25`);
      if (!res.ok) {
        throw new Error(String(res.data.message ?? res.data.error ?? 'load_failed'));
      }
      setRows((res.data.items as Row[]) ?? []);
      setTotal((res.data.total as number | null) ?? null);
      setPageCount((res.data.page_count as number | null) ?? null);
      setHasMore(Boolean(res.data.has_more));
      setError('');
    } catch (err) {
      setError(err instanceof Error ? err.message : 'load_failed');
      setRows([]);
    } finally {
      finishLoading();
    }
  }, [page, finishLoading]);

  useEffect(() => {
    void load();
  }, [load]);

  async function download(row: Row): Promise<void> {
    try {
      const res = await axFetch(row.download_url);
      if (!res.ok) throw new Error('download_failed');
      const blob = await res.blob();
      const href = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = href;
      a.download = `${row.linkedid}.wav`;
      a.click();
      URL.revokeObjectURL(href);
      toast.success(t('rec.download_ok'));
    } catch {
      toast.error(t('rec.download_fail'));
    }
  }

  return (
    <Page title={t('page.recordings')} lede={t('rec.lede')} loading={loading}>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {rows.length === 0 ? (
        <EmptyState title={t('rec.empty')}>{t('rec.empty_hint')}</EmptyState>
      ) : (
        <ul className="portal-rec-list">
          {rows.map((row) => (
            <li key={row.linkedid} className="portal-rec-card">
              <div className="portal-rec-meta">
                <div>
                  <strong>
                    {row.source || '—'} → {row.destination || '—'}
                  </strong>
                  <small>{row.direction}</small>
                </div>
                <time>{formatWhen(row.start_at)}</time>
              </div>
              {recordingPlayable(row) ? (
                <div>
                  <AudioPlayer fetchUrl={row.stream_url} durationMs={row.billsec * 1000} />
                  <TranscriptPanel sourceType="call_recording" sourceId={row.linkedid} />
                </div>
              ) : (
                <p className="rec-status">{t('rec.no_audio')}</p>
              )}
              {recordingPlayable(row) ? (
                <div className="portal-rec-actions">
                  <Button type="button" variant="secondary" viewOk onClick={() => void download(row)}>
                    {t('rec.download')}
                  </Button>
                </div>
              ) : null}
            </li>
          ))}
        </ul>
      )}
      <Pagination page={page} pageCount={pageCount ?? undefined} hasMore={hasMore} total={total} onPage={setPage} />
    </Page>
  );
}
