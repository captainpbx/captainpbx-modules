import { useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Spinner } from '@captaincore/ui';
import './core.css';

export const routePath = '/';

type ServiceRow = { id: string; label: string; status: string; detail?: string };
type ProcessRow = { id: string; label: string; status: string; detail?: string };
type AlertRow = {
  id?: string;
  severity?: string;
  title?: string;
  body?: string;
  source_module?: string;
};
type WarningRow = { severity?: string; title?: string; body?: string; source?: string };

type Dashboard = {
  overall?: string;
  generated_at?: string;
  services?: ServiceRow[];
  processes?: ProcessRow[];
  resources?: { disk_used_pct?: number | null; mem_used_pct?: number | null };
  telephony?: {
    cdr_today?: { calls?: number; answered?: number; day?: string };
    extensions?: number;
    registered?: number;
    unregistered?: number;
  };
  alerts?: AlertRow[];
  warnings?: WarningRow[];
  tenant?: { mode?: string; tenant_id?: string | null };
};

function statusClass(status: string | undefined): string {
  if (status === 'up' || status === 'ok') return 'is-ok';
  if (status === 'degraded' || status === 'warning') return 'is-warn';
  if (status === 'down' || status === 'critical') return 'is-bad';
  return 'is-muted';
}

export function DashboardPage() {
  const t = useT('core');
  const [data, setData] = useState<Dashboard | null>(null);

  useEffect(() => {
    void (async () => {
      const res = await api('GET', '/api/v1/core/dashboard');
      if (res.ok) {
        setData((res.data.dashboard as Dashboard) ?? null);
      }
    })();
  }, []);

  const overall = data?.overall ?? '…';
  const cdr = data?.telephony?.cdr_today;
  const resources = data?.resources;

  return (
    <section className="ops-dash">
      <div className="ops-dash-hero">
        <div>
          <p className="ops-kicker">{t('dash.kicker')}</p>
          <h1>{t('dash.title')}</h1>
          <p className="lede">{t('dash.lede')}</p>
        </div>
        <div className={`ops-overall ${statusClass(overall)}`}>
          <span>{t('dash.platform')}</span>
          <strong>{String(overall).toUpperCase()}</strong>
          {data?.generated_at ? <small>{data.generated_at}</small> : null}
        </div>
      </div>

      {!data ? (
        <Spinner block />
      ) : (
        <>
          <div className="ops-stats">
            <article>
              <span>{t('dash.callsToday')}</span>
              <strong>{cdr?.calls ?? 0}</strong>
              <small>{cdr?.answered ?? 0} answered · {cdr?.day ?? ''}</small>
            </article>
            <article>
              <span>{t('dash.extensions')}</span>
              <strong>{data.telephony?.extensions ?? 0}</strong>
              <small>{data.telephony?.registered ?? 0} registered</small>
            </article>
            <article>
              <span>{t('dash.disk')}</span>
              <strong>{resources?.disk_used_pct != null ? `${resources.disk_used_pct}%` : '—'}</strong>
              <small>{t('text.used_on')}</small>
            </article>
            <article>
              <span>{t('dash.memory')}</span>
              <strong>{resources?.mem_used_pct != null ? `${resources.mem_used_pct}%` : '—'}</strong>
              <small>used</small>
            </article>
          </div>

          <div className="ops-grid">
            <div className="ops-card">
              <h2>{t('dash.services')}</h2>
              <p className="ops-hint">{t('dash.servicesHint')}</p>
              <ul className="ops-status-list">
                {(data.services ?? []).map((s) => (
                  <li key={s.id} className={statusClass(s.status)}>
                    <span>{s.label}</span>
                    <em>{s.status}</em>
                    <small>{s.detail}</small>
                  </li>
                ))}
              </ul>
            </div>

            <div className="ops-card">
              <h2>{t('dash.processes')}</h2>
              <p className="ops-hint">{t('dash.processesHint')}</p>
              <ul className="ops-status-list">
                {(data.processes ?? []).map((p) => (
                  <li key={p.id} className={statusClass(p.status)}>
                    <span>{p.label}</span>
                    <em>{p.status}</em>
                    <small>{p.detail}</small>
                  </li>
                ))}
              </ul>
            </div>

            <div className="ops-card ops-card-wide">
              <h2>{t('text.alerts_warnings')}</h2>
              <p className="ops-hint">{t('text.actionable_items_only_health_probes_plus_not')}</p>
              {(data.warnings ?? []).length === 0 && (data.alerts ?? []).length === 0 ? (
                <p className="ops-empty">{t('text.no_active_warnings')}</p>
              ) : (
                <ul className="ops-alert-list">
                  {(data.warnings ?? []).map((w, i) => (
                    <li key={`w-${i}`} className={`severity-${w.severity ?? 'warning'}`}>
                      <strong>{w.title}</strong>
                      <span>{w.body}</span>
                    </li>
                  ))}
                  {(data.alerts ?? []).map((a) => (
                    <li key={a.id ?? a.title} className={`severity-${a.severity ?? 'info'}`}>
                      <strong>{a.title}</strong>
                      <span>{a.body}</span>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </div>
        </>
      )}
    </section>
  );
}
