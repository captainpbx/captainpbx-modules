import { Badge } from '@captaincore/ui';
import { useT } from '@captaincore/i18n';
import { isMissed } from './format';
import type { PortalCall } from './types';

/** How a call ended, in plain words. */
export function CallResult({ row }: { row: Pick<PortalCall, 'disposition' | 'direction'> }) {
  const t = useT('portal');
  const code = row.disposition.toLowerCase().replace(/\s+/g, '_');
  const label = t(`calls.result.${code}`);
  return (
    <Badge tone={isMissed(row.disposition, row.direction) ? 'bad' : code === 'answered' ? 'ok' : 'muted'}>
      {code === '' ? '—' : label === `calls.result.${code}` ? row.disposition : label}
    </Badge>
  );
}
