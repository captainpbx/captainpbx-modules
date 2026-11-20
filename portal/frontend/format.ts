export function peerOf(source: string, destination: string, myNumber: string): string {
  if (myNumber !== '' && source === myNumber) {
    return destination || '—';
  }
  if (myNumber !== '' && destination === myNumber) {
    return source || '—';
  }
  return destination || source || '—';
}

/** "Ada | 1001" when the name is set and not just the number; otherwise the number. */
export function partyLabel(displayName?: string | null, number?: string | null): string {
  const ext = (number ?? '').trim();
  const name = (displayName ?? '').trim();
  if (name === '' || (ext !== '' && name.toLowerCase() === ext.toLowerCase())) {
    return ext || name;
  }
  if (ext === '') {
    return name;
  }
  return `${name} | ${ext}`;
}

export function formatWhen(iso: string | null | undefined): string {
  if (!iso) {
    return '—';
  }
  const parsed = new Date(iso);
  if (Number.isNaN(parsed.getTime())) {
    return iso;
  }
  return parsed.toLocaleString();
}

export function formatDuration(sec: number): string {
  const s = Math.max(0, Math.floor(sec));
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

export function isMissed(disposition: string, direction: string): boolean {
  const d = disposition.toUpperCase().replace(/\s+/g, '_');
  return direction === 'inbound' && (d === 'NO_ANSWER' || d === 'NOANSWER' || d === 'BUSY' || d === 'FAILED');
}
