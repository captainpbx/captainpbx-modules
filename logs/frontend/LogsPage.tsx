import { useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Button, EmptyState, FilterBar, FilterSelect, SearchBox, Page, usePageLoading, useToast } from '@captaincore/ui';
import './logs.css';

export const routePath = '/logs';

type Source = { id: string; label: string };

type Props = {
  platformAdmin: boolean;
  /** Kept for App.tsx wiring; Logs is platform-only (hidden in tenant nav). */
  inTenant?: boolean;
};

/**
 * Platform system log viewer (SYSTEM view only). Tenant call detail lives in CDR.
 */
export function LogsPage({ platformAdmin, inTenant = false }: Props) {
  const t = useT('logs');
  const toast = useToast();
  const allowed = platformAdmin && !inTenant;
  const [error, setError] = useState('');
  const [sources, setSources] = useState<Source[]>([]);
  const [source, setSource] = useState('all');
  const [lines, setLines] = useState(200);
  const [filter, setFilter] = useState('');
  const [logLines, setLogLines] = useState<string[]>([]);
  const [via, setVia] = useState('');
  const [loadingSystem, setLoadingSystem] = useState(false);
  const [pageLoading, finishLoading] = usePageLoading();

  async function loadSources(): Promise<void> {
    const res = await api('GET', '/api/v1/logs/sources');
    if (!res.ok) {
      throw new Error(String(res.data.error ?? 'sources_failed'));
    }
    const list = Array.isArray(res.data.sources) ? (res.data.sources as Source[]) : [];
    setSources(list);
    if (list.length > 0 && !list.some((s) => s.id === source)) {
      setSource(list[0].id);
    }
  }

  async function loadTail(): Promise<void> {
    setLoadingSystem(true);
    setError('');
    try {
      const params = new URLSearchParams({
        source,
        lines: String(lines),
        q: filter.trim(),
      });
      const res = await api('GET', `/api/v1/logs/tail?${params.toString()}`);
      if (!res.ok) {
        throw new Error(String(res.data.error ?? 'tail_failed'));
      }
      setLogLines(Array.isArray(res.data.lines) ? (res.data.lines as string[]) : []);
      setVia(String(res.data.via ?? ''));
    } catch (e) {
      setError(e instanceof Error ? e.message : 'tail_failed');
      setLogLines([]);
    } finally {
      setLoadingSystem(false);
    }
  }

  async function downloadLog(): Promise<void> {
    setError('');
    try {
      const params = new URLSearchParams({ source, lines: '5000' });
      const res = await fetch(`/api/v1/logs/download?${params.toString()}`, { credentials: 'same-origin' });
      if (!res.ok) {
        throw new Error('download_failed');
      }
      const blob = await res.blob();
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = `captain-${source}.log`;
      a.click();
      URL.revokeObjectURL(url);
      toast.success(t('toast.download_started'));
    } catch (e) {
      setError(e instanceof Error ? e.message : 'download_failed');
    }
  }

  useEffect(() => {
    if (!allowed) {
      finishLoading();
      return;
    }
    void loadSources()
      .then(() => loadTail())
      .catch((e: Error) => setError(e.message))
      .finally(() => finishLoading());
    // eslint-disable-next-line react-hooks/exhaustive-deps -- intentional mount/gate
  }, [allowed]);

  useEffect(() => {
    if (!pageLoading) {
      void loadTail();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps -- a new choice reads the log again
  }, [source, lines, filter]);

  if (!allowed) {
    return (
      <Page title={t('page.title')} lede={t('page.lede_platform')} loading={pageLoading}>
        <EmptyState
          title={t('page.title_5')}
          body={t('body.call_tracer_and_activity_require_a_tenant_contex')}
        />
      </Page>
    );
  }

  return (
    <Page
      title={t('page.title')}
      lede={t('page.lede_platform')}
      loading={pageLoading}
    >
      {error ? <Alert tone="danger">{error}</Alert> : null}

      <div className="logs-system">
        <FilterBar
          action={
            <>
              <Button viewOk onClick={() => void downloadLog()}>
                {t('text.download')}
              </Button>
              <Button viewOk busy={loadingSystem} onClick={() => void loadTail()}>
                {t('text.refresh')}
              </Button>
            </>
          }
          count={via ? t('via', { via }) : undefined}
          search={
            <SearchBox
              label={t('label.filter')}
              placeholder={t('placeholder.substring')}
              value={filter}
              onSearch={setFilter}
            />
          }
        >
          <FilterSelect label={t('label.source')} value={source} onChange={setSource} options={sources.map((s) => ({ value: s.id, label: s.label }))} />
          <FilterSelect label={t('label.lines')} value={String(lines)} onChange={(v) => setLines(Number(v))} options={['100', '200', '500', '1000'].map((n) => ({ value: n, label: n }))} />
        </FilterBar>
        {logLines.length === 0 ? (
          <EmptyState title={t('page.title_2')} body={t('body.try_another_source_or_clear_the_filter')} />
        ) : (
          <pre className="logs-pane" tabIndex={0}>
            {logLines.map((line, i) => (
              <div
                key={`${i}-${line.slice(0, 24)}`}
                className={filter && line.toLowerCase().includes(filter.toLowerCase()) ? 'logs-hit' : undefined}
              >
                {line}
              </div>
            ))}
          </pre>
        )}
      </div>
    </Page>
  );
}
