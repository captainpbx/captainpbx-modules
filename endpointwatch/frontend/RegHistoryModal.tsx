import { useCallback, useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Button, Modal, Spinner } from '@captaincore/ui';
import { GeoCell, type GeoInfo } from './geoDisplay';

type IpDetail = {
  ip?: string;
  roles?: string[];
  public?: boolean;
  geo?: GeoInfo | null;
};

type RegEvent = {
  id?: string;
  type?: string;
  event?: string;
  ip?: string | null;
  device_ip?: string | null;
  network_ip?: string | null;
  user_agent?: string | null;
  country?: string | null;
  city?: string | null;
  asn?: number | null;
  org?: string | null;
  public?: boolean;
  occurred_at?: string;
};

type RegDetail = {
  id?: string;
  range?: string;
  summary?: {
    last_reg_at?: string | null;
    last_network_ip?: string | null;
    last_device_ip?: string | null;
    active_instances?: number;
    instances_in_range?: number;
    drop_count?: number;
    unique_ip_details?: IpDetail[];
    unique_ips?: string[];
  };
  events?: RegEvent[];
  geoip?: { ready?: boolean };
};

type Props = {
  extensionId: string;
  title: string;
  onClose: () => void;
};

function eventLabel(type: string, t: (k: string) => string): string {
  if (type === 'reg') return t('reg.event.joined');
  if (type === 'dereg') return t('reg.event.left');
  if (type === 'update' || type === 'reg_update') return t('reg.event.changed');
  return type || '—';
}

function eventClass(type: string): string {
  if (type === 'reg') return 'is-reg';
  if (type === 'dereg') return 'is-dereg';
  return 'is-update';
}

function formatWhen(raw?: string | null): string {
  if (!raw) return '—';
  const d = new Date(raw.includes('T') ? raw : raw.replace(' ', 'T') + 'Z');
  if (Number.isNaN(d.getTime())) return raw;
  return d.toLocaleString();
}

export function RegHistoryModal({ extensionId, title, onClose }: Props) {
  const t = useT('endpointwatch');
  const [range, setRange] = useState<'24h' | '7d' | '30d'>('7d');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [detail, setDetail] = useState<RegDetail | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await api('GET', `/api/v1/endpointwatch/endpoints/${encodeURIComponent(extensionId)}/reg-history?range=${range}`);
      if (!res.ok) {
        setError(typeof res.data.message === 'string' ? res.data.message : t('reg.load_failed'));
        setDetail(null);
        return;
      }
      setDetail(res.data as RegDetail);
    } catch (e) {
      setError(e instanceof Error ? e.message : t('reg.load_failed'));
      setDetail(null);
    } finally {
      setLoading(false);
    }
  }, [extensionId, range, t]);

  useEffect(() => {
    void load();
  }, [load]);

  const summary = detail?.summary;
  const events = detail?.events ?? [];
  const ipDetails =
    summary?.unique_ip_details ??
    (summary?.unique_ips ?? []).map((ip) => ({ ip, roles: ['network'] as string[], public: true, geo: null }));

  return (
    <Modal
      title={t('reg.modal_title', { number: title })}
      hint={t('reg.modal_hint')}
      size="lg"
      onClose={onClose}
    >
      <div className="ew-reg">
        <div className="ew-range ew-reg-ranges" role="group" aria-label={t('reg.range_label')}>
          {(['24h', '7d', '30d'] as const).map((r) => (
            <button
              key={r}
              type="button"
              className={range === r ? 'is-active' : undefined}
              disabled={loading}
              onClick={() => setRange(r)}
            >
              {t(`range.${r}`)}
            </button>
          ))}
          {loading ? (
            <span className="ew-range-busy" role="status" aria-live="polite">
              <Spinner />
              {t('filter.applying')}
            </span>
          ) : null}
        </div>

        {loading && !detail ? <p className="ew-muted">{t('empty.loading')}</p> : null}
        {error ? <p className="ew-reg-error">{error}</p> : null}

        {detail && !error ? (
          <div className={loading ? 'ew-history-body is-busy' : 'ew-history-body'} aria-busy={loading}>
            <section className="ew-reg-section">
              <h3 className="ew-reg-section-title">{t('reg.at_a_glance')}</h3>
              <p className="ew-muted">{t('reg.at_a_glance_sub')}</p>
              <div className="ew-reg-kpis">
                <div className="ew-reg-kpi">
                  <span className="ew-reg-kpi-label">{t('reg.last_registered')}</span>
                  <strong>{formatWhen(summary?.last_reg_at)}</strong>
                </div>
                <div className="ew-reg-kpi is-ok">
                  <span className="ew-reg-kpi-label">{t('reg.online_now')}</span>
                  <strong>{summary?.active_instances ?? 0}</strong>
                </div>
                <div className="ew-reg-kpi is-bad">
                  <span className="ew-reg-kpi-label">{t('reg.went_offline')}</span>
                  <strong>{summary?.drop_count ?? 0}</strong>
                </div>
                <div className="ew-reg-kpi">
                  <span className="ew-reg-kpi-label">{t('reg.ips_used')}</span>
                  <strong>{ipDetails.length}</strong>
                </div>
              </div>
            </section>

            <section className="ew-reg-section">
              <h3 className="ew-reg-section-title">{t('reg.ips_title')}</h3>
              <p className="ew-muted">{t('reg.ips_sub')}</p>
              {ipDetails.length === 0 ? (
                <p className="ew-muted">{t('reg.no_ips')}</p>
              ) : (
                <table className="ew-table ew-reg-ips-table">
                  <thead>
                    <tr>
                      <th>{t('reg.col.ip')}</th>
                      <th>{t('reg.col.seen_as')}</th>
                      <th>{t('reg.col.location')}</th>
                    </tr>
                  </thead>
                  <tbody>
                    {ipDetails.map((d) => {
                      const roles = (d.roles ?? []).map((r) => (r === 'device' ? t('reg.role.device') : t('reg.role.network')));
                      return (
                        <tr key={d.ip}>
                          <td><code className="ew-reg-ip">{d.ip || '—'}</code></td>
                          <td>{roles.length ? roles.join(' + ') : '—'}</td>
                          <td>{d.public === false ? t('reg.private_lan') : <GeoCell geo={d.geo} />}</td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              )}
              <p className="ew-geoip-credit ew-geoip-credit--inline">
                <a href="https://db-ip.com" target="_blank" rel="noopener noreferrer">
                  {t('geoip.attribution')}
                </a>
                <span className="ew-geoip-credit-hint">{t('geoip.attribution_hint')}</span>
              </p>
            </section>

            <section className="ew-reg-section">
              <h3 className="ew-reg-section-title">{t('reg.activity_title')}</h3>
              <p className="ew-muted">{t('reg.activity_sub')}</p>
              <div className="ew-reg-legend">
                <span><span className="ew-reg-pill is-reg">{t('reg.event.joined')}</span> {t('reg.legend.joined')}</span>
                <span><span className="ew-reg-pill is-update">{t('reg.event.changed')}</span> {t('reg.legend.changed')}</span>
                <span><span className="ew-reg-pill is-dereg">{t('reg.event.left')}</span> {t('reg.legend.left')}</span>
              </div>
              {events.length === 0 ? (
                <p className="ew-muted">{t('reg.no_activity')}</p>
              ) : (
                <div className="ew-reg-table-wrap">
                  <table className="ew-table">
                    <thead>
                      <tr>
                        <th>{t('reg.col.when')}</th>
                        <th>{t('reg.col.what')}</th>
                        <th>{t('reg.col.ip')}</th>
                        <th>{t('reg.col.location')}</th>
                        <th>{t('reg.col.device')}</th>
                      </tr>
                    </thead>
                    <tbody>
                      {events.map((ev) => {
                        const type = String(ev.type || ev.event || '');
                        return (
                          <tr key={ev.id || `${ev.occurred_at}-${type}-${ev.ip}`}>
                            <td>{formatWhen(ev.occurred_at)}</td>
                            <td>
                              <span className={`ew-reg-pill ${eventClass(type)}`}>{eventLabel(type, t)}</span>
                            </td>
                            <td>{ev.network_ip || ev.device_ip || '—'}</td>
                            <td>
                              {ev.public === false || ev.country === 'Private network' ? (
                                t('reg.private_lan')
                              ) : (
                                <GeoCell
                                  geo={{
                                    city: ev.city,
                                    country: ev.country,
                                    asn: ev.asn,
                                    org: ev.org,
                                  }}
                                />
                              )}
                            </td>
                            <td className="ew-reg-ua" title={ev.user_agent || undefined}>{ev.user_agent || '—'}</td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              )}
              <p className="ew-muted">{t('reg.retention')}</p>
            </section>
          </div>
        ) : null}

        <div className="ew-reg-actions">
          <Button type="button" variant="secondary" onClick={onClose}>
            {t('action.cancel')}
          </Button>
        </div>
      </div>
    </Modal>
  );
}
