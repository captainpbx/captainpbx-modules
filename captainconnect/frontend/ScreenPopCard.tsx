import { useEffect, useState } from 'react';
import { useT } from '@captaincore/i18n';
import { Button } from '@captaincore/ui';
import './captainconnect.css';

type Pop = { from: string; url: string; extension: string; at: number };

/**
 * User portal: when one of my extensions rings and the organization set a screen pop address,
 * show the caller with a link into the organization's own system. Only the latest ringing call is
 * shown and it fades after a minute; nothing queues up while the portal is closed.
 */
export function ScreenPopCard() {
  const t = useT('captainconnect');
  const [pop, setPop] = useState<Pop | null>(null);

  useEffect(() => {
    const onSignal = (e: Event) => {
      const d = (e as CustomEvent).detail as { signal?: string; data?: Record<string, string> } | undefined;
      if (d?.signal !== 'captainconnect.screen_pop' || !d.data) return;
      const url = String(d.data.url || '');
      if (!/^https?:\/\//i.test(url)) return;
      setPop({ from: String(d.data.from || ''), url, extension: String(d.data.extension || ''), at: Date.now() });
    };
    window.addEventListener('captain:signal', onSignal);
    const id = window.setInterval(() => setPop((p) => (p && Date.now() - p.at > 60000 ? null : p)), 5000);
    return () => {
      window.removeEventListener('captain:signal', onSignal);
      window.clearInterval(id);
    };
  }, []);

  if (!pop) return null;
  return (
    <div className="cx-pop" role="status">
      <div>
        <strong>{t('pop.title', { from: pop.from || t('pop.unknown') })}</strong>
        <div className="cx-muted">{t('pop.on', { ext: pop.extension })}</div>
      </div>
      <span className="cx-inline">
        <a className="ax-btn ax-btn-primary" href={pop.url} target="_blank" rel="noopener noreferrer">
          {t('pop.open')}
        </a>
        <Button type="button" variant="ghost" viewOk onClick={() => setPop(null)}>
          {t('pop.dismiss')}
        </Button>
      </span>
    </div>
  );
}
