import { useCallback, useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Button } from '@captaincore/ui';

type AlertRow = {
  id?: string;
  alert_key?: string;
  severity?: string;
  title?: string;
  message?: string;
};

type Props = {
  total?: number;
  online?: number;
  offline?: number;
  initialItems?: AlertRow[];
  onOpenEndpointWatch?: () => void;
};

function sevClass(severity: string | undefined): 'error' | 'warn' | 'info' {
  if (severity === 'critical' || severity === 'error') return 'error';
  if (severity === 'warn' || severity === 'warning') return 'warn';
  return 'info';
}

function sevLabel(severity: string | undefined): 'critical' | 'warning' | 'info' {
  const cls = sevClass(severity);
  return cls === 'error' ? 'critical' : cls === 'warn' ? 'warning' : 'info';
}

export function EndpointAlertsPanel({
  total,
  online,
  offline,
  initialItems = [],
  onOpenEndpointWatch,
}: Props) {
  const t = useT('systemwatch');
  const [alerts, setAlerts] = useState<AlertRow[]>(initialItems);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const showCounts = total != null || online != null || offline != null;

  const load = useCallback(async () => {
    try {
      const res = await api('GET', '/api/v1/endpointwatch/alerts');
      if (!res.ok) {
        setAlerts([]);
        setError(null);
        return;
      }
      setAlerts((res.data.alerts as AlertRow[] | undefined) ?? []);
      setError(null);
    } catch {
      setError(t('endpoint_alerts.load_failed'));
    }
  }, [t]);

  useEffect(() => {
    setAlerts(initialItems);
  }, [initialItems]);

  useEffect(() => {
    void load();
    const id = window.setInterval(() => {
      void load();
    }, 20000);
    return () => window.clearInterval(id);
  }, [load]);

  async function resolveOne(row: AlertRow) {
    const key = row.alert_key || row.id;
    if (!key) return;
    setBusy(true);
    try {
      await api('POST', `/api/v1/endpointwatch/alerts/${encodeURIComponent(key)}/resolve`, {});
      await load();
    } finally {
      setBusy(false);
    }
  }

  async function resolveAll() {
    setBusy(true);
    try {
      await api('POST', '/api/v1/endpointwatch/alerts/resolve-all', {});
      await load();
    } finally {
      setBusy(false);
    }
  }

  if (error) {
    return <p className="pulse-ep-alerts__err">{error}</p>;
  }

  return (
    <div className="pulse-ep-alerts-panel">
      {showCounts ? (
        <div className="pulse-ep-kpis pulse-mini-grid pulse-mini-3">
          <article className="pulse-chip">
            <span>{t('endpoints.total')}</span>
            <strong>{total ?? 0}</strong>
          </article>
          <article className="pulse-chip is-ok">
            <span>{t('endpoints.online')}</span>
            <strong>{online ?? 0}</strong>
          </article>
          <article className="pulse-chip is-bad">
            <span>{t('endpoints.offline')}</span>
            <strong>{offline ?? 0}</strong>
          </article>
        </div>
      ) : null}
      <div className="pulse-ep-alerts__toolbar">
        <span className="pulse-ep-alerts__count">
          {alerts.length === 0
            ? t('endpoint_alerts.empty')
            : t('endpoint_alerts.count', { count: String(alerts.length) })}
        </span>
        <div className="pulse-ep-alerts__actions">
          {alerts.length > 0 ? (
            <Button type="button" variant="secondary" disabled={busy} onClick={() => void resolveAll()}>
              {t('endpoint_alerts.resolve_all')}
            </Button>
          ) : null}
          {onOpenEndpointWatch ? (
            <Button type="button" variant="primary" viewOk onClick={onOpenEndpointWatch}>
              {t('endpoints.open')}
            </Button>
          ) : null}
        </div>
      </div>
      {alerts.length > 0 ? (
        <ul className="pulse-ep-alerts__list">
          {alerts.map((a) => (
            <li key={a.id || a.alert_key} className={`pulse-ep-alerts__item is-${sevClass(a.severity)}`}>
              <div>
                <strong className="pulse-ep-alerts__sev">{t('severity.' + sevLabel(a.severity))}</strong>
                <span className="pulse-ep-alerts__name">{a.title}</span>
                {a.message ? <p>{a.message}</p> : null}
              </div>
              <Button type="button" variant="secondary" disabled={busy} onClick={() => void resolveOne(a)}>
                {t('endpoint_alerts.resolve')}
              </Button>
            </li>
          ))}
        </ul>
      ) : null}
    </div>
  );
}
