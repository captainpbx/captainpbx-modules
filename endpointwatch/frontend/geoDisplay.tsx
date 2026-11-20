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
    <div className="ew-geo">
      {place !== '' ? <div>{place}</div> : null}
      {net !== '' ? <div className="ew-muted ew-geo-net">{net}</div> : null}
    </div>
  );
}
