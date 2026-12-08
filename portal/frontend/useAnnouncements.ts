import { useCallback, useEffect, useRef, useState } from 'react';
import { api } from '@captaincore/api';
import type { PhoneAnnounce } from './portalGreet';

export function useAnnouncements(): {
  items: PhoneAnnounce[];
  pick: PhoneAnnounce | null;
  setPickId: (id: string | null) => void;
  preview: () => void;
  stopPreview: () => void;
} {
  const [items, setItems] = useState<PhoneAnnounce[]>([]);
  const [pickId, setPickId] = useState<string | null>(null);
  const audioRef = useRef<HTMLAudioElement | null>(null);

  useEffect(() => {
    let cancelled = false;
    void api('GET', '/api/v1/portal/phone/announcements').then((res) => {
      if (cancelled || !res.ok) {
        return;
      }
      const next = Array.isArray(res.data.items) ? (res.data.items as PhoneAnnounce[]) : [];
      setItems(next.filter((row) => typeof row.id === 'string' && typeof row.name === 'string'));
    });
    return () => {
      cancelled = true;
    };
  }, []);

  useEffect(() => {
    if (pickId && !items.some((row) => row.id === pickId)) {
      setPickId(null);
    }
  }, [items, pickId]);

  const stopPreview = useCallback(() => {
    const el = audioRef.current;
    if (!el) {
      return;
    }
    el.pause();
    el.removeAttribute('src');
    el.load();
  }, []);

  const preview = useCallback(() => {
    if (!pickId) {
      return;
    }
    stopPreview();
    const el = audioRef.current ?? new Audio();
    audioRef.current = el;
    el.src = '/api/v1/portal/phone/announcements/' + pickId + '/audio';
    void el.play().catch(() => undefined);
  }, [pickId, stopPreview]);

  useEffect(() => () => stopPreview(), [stopPreview]);

  const pick = items.find((row) => row.id === pickId) ?? null;

  return { items, pick, setPickId, preview, stopPreview };
}
