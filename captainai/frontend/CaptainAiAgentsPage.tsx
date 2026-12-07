import { useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Page, Tabs, TabPanel, usePageLoading } from '@captaincore/ui';
import { AgentCalls } from './AgentCalls';
import { AgentsPanel } from './AgentsPanel';
import { CallersPanel } from './CallersPanel';
import { MinuteKpis, type Minutes } from './MinuteKpis';
import { UsagePanel } from './UsagePanel';
import './captainai.css';

export const routePath = '/captain-ai-agents';

export function CaptainAiAgentsPage() {
  const t = useT('captainai');
  const [loading, finish] = usePageLoading();
  const [tab, setTab] = useState('agents');
  const [status, setStatus] = useState<Minutes | null>(null);

  useEffect(() => {
    void api('GET', '/api/v1/captainai/tenant/status')
      .then((res) => {
        if (res.ok) setStatus(res.data as Minutes);
      })
      .finally(finish);
  }, []);

  return (
    <Page title={t('page.agents_title')} lede={t('page.agents_lede')} loading={loading}>
      {status === null ? (
        <Alert tone="warning">{t('page.not_entitled')}</Alert>
      ) : (
        <div className="cai-page">
          <Tabs
            aria-label={t('page.agents_title')}
            variant="bar"
            current={tab}
            onChange={setTab}
            tabs={[
              { id: 'agents', label: t('tab.agent_setup') },
              { id: 'calls', label: t('tab.agent_calls') },
              { id: 'callers', label: t('tab.callers') },
              { id: 'usage', label: t('tab.usage') },
            ]}
          />
          <TabPanel id="agents" current={tab}>
            {tab === 'agents' ? <AgentsPanel /> : null}
          </TabPanel>
          <TabPanel id="calls" current={tab}>
            {tab === 'calls' ? <AgentCalls /> : null}
          </TabPanel>
          <TabPanel id="callers" current={tab}>
            {tab === 'callers' ? <CallersPanel /> : null}
          </TabPanel>
          <TabPanel id="usage" current={tab}>
            {tab === 'usage' ? (
              <>
                <MinuteKpis minutes={status} feature="voice_agent" />
                <UsagePanel scope="tenant" features={['voice_agent']} />
              </>
            ) : null}
          </TabPanel>
        </div>
      )}
    </Page>
  );
}
