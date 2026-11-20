import { useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, EmptyState, Field, Fields, Page, usePageLoading, useToast } from '@captaincore/ui';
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
        <Fields className="logs-toolbar">
          <Field name="source" label={t('label.source')}>
            <select value={source} onChange={(e) => setSource(e.target.value)}>
              {sources.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.label}
                </option>
              ))}
            </select>
          </Field>
          <Field name="lines" label={t('label.lines')}>
            <select value={String(lines)} onChange={(e) => setLines(Number(e.target.value))}>
              <option value="100">100</option>
              <option value="200">200</option>
              <option value="500">500</option>
              <option value="1000">1000</option>
            </select>
          </Field>
          <Field name="filter" label={t('label.filter')}>
            <input
              value={filter}
              onChange={(e) => setFilter(e.target.value)}
              placeholder={t('placeholder.substring')}
              onKeyDown={(e) => {
                if (e.key === 'Enter') void loadTail();
              }}
            />
          </Field>
          <div className="logs-actions">
            <Button type="button" onClick={() => void loadTail()} disabled={loadingSystem}>
              {loadingSystem ? 'Loading…' : 'Refresh'}
            </Button>
            <Button type="button" variant="ghost" onClick={() => void downloadLog()}>
              Download
            </Button>
          </div>
        </Fields>
        {via ? (
          <p className="logs-meta">
            via <Badge tone="muted">{via}</Badge>
          </p>
        ) : null}
        {logLines.length === 0 ? (
          <EmptyState title={t('page.title_2')} body="Try another source or clear the filter." />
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
