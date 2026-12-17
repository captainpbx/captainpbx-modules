import { useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Page, Panel, usePageLoading } from '@captaincore/ui';

export const routePath = '/system';

export function SystemPage() {
  const t = useT('system');
  const [health, setHealth] = useState<Record<string, unknown> | null>(null);
  const [loading, finishLoading] = usePageLoading();

  useEffect(() => {
    void (async () => {
      try {
        const res = await api('GET', '/api/v1/system/health');
        if (res.ok) {
          setHealth((res.data.health as Record<string, unknown>) ?? null);
        }
      } finally {
        finishLoading();
      }
    })();
  }, [finishLoading]);

  return (
    <Page title={t('health.title')} lede={t('health.lede')} loading={loading}>
      <Panel>
        <pre className="ax-help-text">{health ? JSON.stringify(health, null, 2) : t('text.no_health_data')}</pre>
      </Panel>
    </Page>
  );
}
