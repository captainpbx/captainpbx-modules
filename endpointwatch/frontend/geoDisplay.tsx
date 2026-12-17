import { useT } from '@captaincore/i18n';
import { CellSub } from '@captaincore/ui';

export type GeoInfo = {
  country?: string | null;
  city?: string | null;
  asn?: number | null;
  org?: string | null;
};

export function geoPlace(geo?: GeoInfo | null): string {
  if (!geo) {
    return '';
  }
  return [geo.city, geo.country].filter((part) => typeof part === 'string' && part.trim() !== '').join(', ');
}

export function geoNetwork(geo?: GeoInfo | null): string {
  if (!geo) {
    return '';
  }
  const asn = typeof geo.asn === 'number' && Number.isFinite(geo.asn) && geo.asn > 0 ? `AS${geo.asn}` : '';
  const org = typeof geo.org === 'string' ? geo.org.trim() : '';
  return [asn, org].filter(Boolean).join(' ');
}

export function formatLoc(geo?: GeoInfo | null): string {
  const place = geoPlace(geo);
  const net = geoNetwork(geo);
  if (place !== '' && net !== '') {
    return `${place} · ${net}`;
  }
  return place || net || '—';
}

export function GeoCell({ geo }: { geo?: GeoInfo | null }) {
  const place = geoPlace(geo);
  const net = geoNetwork(geo);
  if (place === '' && net === '') {
    return '—';
  }
  return (
    <>
      {place || net}
      {place !== '' && net !== '' ? <CellSub>{net}</CellSub> : null}
    </>
  );
}

/** The location data license asks for this line wherever locations show. */
export function GeoCredit() {
  const t = useT('endpointwatch');
  return (
    <p className="ew-credit">
      <a href="https://db-ip.com" target="_blank" rel="noopener noreferrer">
        {t('geoip.attribution')}
      </a>{' '}
      {t('geoip.attribution_hint')}
    </p>
  );
}

function parse(raw: string): Date {
  return new Date(raw.includes('T') ? raw : raw.replace(' ', 'T'));
}

/** A sample time as the "2026-12-17 14:20" the charts read, on the clock of the person looking. */
export function chartTime(raw?: string): string {
  const d = parse(raw ?? '');
  if (!raw || Number.isNaN(d.getTime())) {
    return raw ?? '';
  }
  const two = (n: number): string => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${two(d.getMonth() + 1)}-${two(d.getDate())} ${two(d.getHours())}:${two(d.getMinutes())}`;
}
