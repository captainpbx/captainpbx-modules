import { createPortal } from 'react-dom';
import { Badge, Button } from '@captaincore/ui';
import { IconHeadset } from '@captaincore/icons';
import { useT } from '@captaincore/i18n';
import { usePortalPhone } from './PortalPhone';

export function IncomingCallCard({ line }: { line: string }) {
  const t = useT('portal');
  const phone = usePortalPhone();
  if (!phone.incoming || typeof document === 'undefined') {
    return null;
  }
  return createPortal(
    <div className="portal-incoming" role="alert" aria-live="assertive" aria-label={t('phone.incoming')}>
      <div className="portal-incoming-card">
        <div className="portal-incoming-head">
          <div className="portal-incoming-pulse" aria-hidden="true">
            <IconHeadset width={22} height={22} />
          </div>
          <div className="portal-incoming-copy">
            <h2>{phone.incoming.waiting ? t('phone.waiting') : t('phone.incoming')}</h2>
            <p className="portal-caller">{phone.incoming.from}</p>
            {line !== '' ? <p className="portal-incoming-line">{t('phone.for_line', { number: line })}</p> : null}
          </div>
        </div>
        {phone.waitingCount > 1 ? (
          <Badge tone="warn">{t('phone.waiting_count', { count: String(phone.waitingCount) })}</Badge>
        ) : phone.incoming.waiting ? (
          <Badge tone="warn">{t('phone.waiting')}</Badge>
        ) : null}
        <div className="portal-incoming-actions">
          <Button variant="primary" onClick={() => void phone.answer()}>
            {t('phone.answer')}
          </Button>
          <Button variant="danger" onClick={() => void phone.decline()}>
            {t('phone.decline')}
          </Button>
          <Button variant="ghost" onClick={() => phone.ignoreRing()}>
            {t('phone.ignore')}
          </Button>
        </div>
      </div>
    </div>,
    document.body,
  );
}
