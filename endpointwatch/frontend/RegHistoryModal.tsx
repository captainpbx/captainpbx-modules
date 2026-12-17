import { useCallback, useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, DataTable, Metric, Modal, RangeBar, ReportFrame } from '@captaincore/ui';
import { GeoCell, GeoCredit, type GeoInfo } from './geoDisplay';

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
  if (type === 'reg') return 'is-ok';
  if (type === 'dereg') return 'is-bad';
  return 'is-off';
}

function formatWhen(raw?: string | null): string {
  if (!raw) return '—';
  const d = new Date(raw.includes('T') ? raw : raw.replace(' ', 'T') + 'Z');
  if (Number.isNaN(d.getTime())) return raw;
  return d.toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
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
      <ReportFrame
        busy={loading}
        range={
          <RangeBar
            presets={(['24h', '7d', '30d'] as const).map((key) => ({ key, label: t(`range.${key}`) }))}
            value={range}
            onPick={(key) => setRange(key as typeof range)}
          />
        }
        metrics={
          detail && !error ? (
            <>
              <Metric label={t('reg.last_registered')} value={formatWhen(summary?.last_reg_at)} />
              <Metric label={t('reg.online_now')} value={summary?.active_instances ?? 0} />
              <Metric label={t('reg.went_offline')} value={summary?.drop_count ?? 0} tone={(summary?.drop_count ?? 0) > 0 ? 'danger' : 'neutral'} />
              <Metric label={t('reg.ips_used')} value={ipDetails.length} />
            </>
          ) : null
        }
      >
        {loading && !detail ? <p className="ax-muted">{t('empty.loading')}</p> : null}
        {error ? <Alert tone="danger">{error}</Alert> : null}
        {detail && !error ? (
          <>
            <DataTable
              title={t('reg.ips_title')}
              label={t('reg.ips_title')}
              rows={ipDetails}
              rowKey={(d) => String(d.ip)}
              empty={<p>{t('reg.no_ips')}</p>}
              columns={[
                { key: 'ip', label: t('reg.col.ip'), render: (d) => d.ip || '—' },
                {
                  key: 'seen',
                  label: t('reg.col.seen_as'),
                  render: (d) => (d.roles ?? []).map((r) => (r === 'device' ? t('reg.role.device') : t('reg.role.network'))).join(', ') || '—',
                },
                { key: 'geo', label: t('reg.col.location'), render: (d) => (d.public === false ? t('reg.private_lan') : <GeoCell geo={d.geo} />) },
              ]}
            />
            <GeoCredit />
            <DataTable
              title={t('reg.activity_title')}
              label={t('reg.activity_title')}
              rows={events}
              rowKey={(ev) => ev.id || `${ev.occurred_at}-${ev.type || ev.event}-${ev.ip}`}
              empty={<p>{t('reg.no_activity')}</p>}
              columns={[
                { key: 'when', label: t('reg.col.when'), render: (ev) => formatWhen(ev.occurred_at) },
                {
                  key: 'what',
                  label: t('reg.col.what'),
                  help: ['joined', 'changed', 'left'].map((k) => `${t(`reg.event.${k}`)}: ${t(`reg.legend.${k}`)}`).join('\n'),
                  render: (ev) => {
                    const type = String(ev.type || ev.event || '');
                    return <span className={`ax-status ${eventClass(type)}`}>{eventLabel(type, t)}</span>;
                  },
                },
                { key: 'ip', label: t('reg.col.ip'), render: (ev) => ev.network_ip || ev.device_ip || '—' },
                {
                  key: 'geo',
                  label: t('reg.col.location'),
                  render: (ev) =>
                    ev.public === false || ev.country === 'Private network' ? (
                      t('reg.private_lan')
                    ) : (
                      <GeoCell geo={{ city: ev.city, country: ev.country, asn: ev.asn, org: ev.org }} />
                    ),
                },
                { key: 'device', label: t('reg.col.device'), render: (ev) => ev.user_agent || '—' },
              ]}
            />
            <p className="ax-muted">{t('reg.retention')}</p>
          </>
        ) : null}
      </ReportFrame>
    </Modal>
  );
}
