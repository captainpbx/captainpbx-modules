import { useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Button, Panel, useToast } from '@captaincore/ui';
import './onboarding.css';

type Props = {
  onNavigate?: (path: string) => void;
};

export function OnboardingRestartCard({ onNavigate }: Props) {
  const t = useT('onboarding');
  const toast = useToast();
  const [busy, setBusy] = useState(false);

  async function onRestart(): Promise<void> {
    setBusy(true);
    const res = await api('POST', '/api/v1/onboarding/restart', {});
    setBusy(false);
    if (!res.ok) {
      toast.error(typeof res.data.message === 'string' ? res.data.message : t('msg.restart_failed'));
      return;
    }
    toast.success(t('toast.restarted'));
    try {
      window.sessionStorage.setItem('captain_onboarding_step', '0');
    } catch {
      /* private mode */
    }
    if (onNavigate) {
      onNavigate('/setup');
      return;
    }
    window.location.assign('/setup');
  }

  return (
    <Panel title={t('page.restart_title')}>
      <div className="onboarding-restart">
        <p className="ax-help-text">{t('page.restart_help')}</p>
        <div className="ax-actions">
          <Button variant="secondary" disabled={busy} onClick={() => void onRestart()}>
            {t('action.restart_wizard')}
          </Button>
        </div>
      </div>
    </Panel>
  );
}
