import { useCallback, useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Button } from '@captaincore/ui';
import './onboarding.css';

type Props = {
  /** When false, skip fetch (e.g. not a platform admin). */
  active?: boolean;
  onOpenSetup?: () => void;
  onOpenShield?: () => void;
};

/**
 * Persistent header nag when onboarding reports firewall_nag.
 * No dismiss - clears only after Captain Shield setup is done.
 */
export function OnboardingFirewallNag({ active = true, onOpenSetup, onOpenShield }: Props) {
  const t = useT('onboarding');
  const [show, setShow] = useState(false);

  const refresh = useCallback(async () => {
    if (!active) {
      setShow(false);
      return;
    }
    const res = await api('GET', '/api/v1/onboarding/status');
    if (!res.ok) {
      return;
    }
    const onboarding = res.data.onboarding as { firewall_nag?: boolean } | undefined;
    setShow(onboarding?.firewall_nag === true);
  }, [active]);

  useEffect(() => {
    void refresh();
  }, [refresh]);

  if (!show) {
    return null;
  }

  return (
    <div className="onboarding-nag" role="status">
      <div>
        <strong>{t('nag.message')}</strong>
      </div>
      <div className="onboarding-nag-actions">
        <Button
          variant="primary"
          onClick={() => {
            if (onOpenShield) {
              onOpenShield();
              return;
            }
            window.location.assign('/captain-shield');
          }}
        >
          {t('nag.open_shield')}
        </Button>
        <Button
          variant="secondary"
          onClick={() => {
            if (onOpenSetup) {
              onOpenSetup();
              return;
            }
            window.location.assign('/setup');
          }}
        >
          {t('nag.open_setup')}
        </Button>
      </div>
    </div>
  );
}
