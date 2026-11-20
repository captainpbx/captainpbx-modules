import { useParkedCalls } from '@modules/parking/frontend/useParkedCalls';
import { useCallback } from 'react';
import { portalLoadTune } from './portalLoadTune';

export function usePortalParkedCalls(active = true) {
  const interval = useCallback(() => {
    const n = portalLoadTune().parkedPollMs;
    return n > 0 ? n : 5000;
  }, []);
  return useParkedCalls('/api/v1/portal/parked-calls', active, interval);
}
