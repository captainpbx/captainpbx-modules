import { useCallback, useEffect, useState } from 'react';
import { useT } from '@captaincore/i18n';
import { api } from '@captaincore/api';
import { Button } from '@captaincore/ui';
import './captainshield.css';

const DISMISS_KEY = 'captain-captainshield-setup-dismissed';

type Props = {
  visible: boolean;
  onOpenFirewall: () => void;
};

/**
 * Sticky reminder for platform admins until Captain Shield has at least one Admin allow entry.
 * Session dismiss only - returns on next login until setup is done.
 */
export function CaptainShieldSetupBanner({ visible, onOpenFirewall }: Props) {
  const t = useT('captainshield');
  const [needed, setNeeded] = useState(false);
  const [dismissed, setDismissed] = useState(() => {
    try {
      return sessionStorage.getItem(DISMISS_KEY) === '1';
    } catch {
      return false;
    }
  });

  const refresh = useCallback(async () => {
    if (!visible) {
      setNeeded(false);
      return;
    }
    const res = await api('GET', '/api/v1/captainshield/status');
    if (!res.ok) {
      return;
    }
    const fw = res.data.firewall as { setup_needed?: boolean } | undefined;
    setNeeded(fw?.setup_needed === true);
    if (fw?.setup_needed !== true) {
      try {
        sessionStorage.removeItem(DISMISS_KEY);
      } catch {
        /* ignore */
      }
      setDismissed(false);
    }
  }, [visible]);

  useEffect(() => {
    void refresh();
  }, [refresh]);

  if (!visible || !needed || dismissed) {
    return null;
  }

  return (
    <div className="captainshield-setup-banner" role="status">
      <div className="captainshield-setup-banner-copy">
        <strong>{t('text.captain_shield_setup_required')}</strong>
        <span>
          {t('text.add_your_ip_and_finish_the_setup_wizard_befo')}
        </span>
      </div>
      <div className="captainshield-setup-banner-actions">
        <Button variant="primary" onClick={onOpenFirewall}>
          {t('text.set_up_captain_shield')}
        </Button>
        <Button
          variant="ghost"
          onClick={() => {
            try {
              sessionStorage.setItem(DISMISS_KEY, '1');
            } catch {
              /* ignore */
            }
            setDismissed(true);
          }}
        >
          {t('text.later_this_session')}
        </Button>
      </div>
    </div>
  );
}
