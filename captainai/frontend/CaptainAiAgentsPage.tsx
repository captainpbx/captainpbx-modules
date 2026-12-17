import { useEffect, useState } from 'react';
import { api } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Page, Tabs, TabPanel, usePageLoading } from '@captaincore/ui';
import { AgentCalls, ALL_CALLS, type CallFilter } from './AgentCalls';
import { AgentsPanel } from './AgentsPanel';
import { AgentReport } from './AgentReport';
import { CallersPanel } from './CallersPanel';
import type { Minutes } from './ReportParts';
import './captainai.css';

export const routePath = '/captain-ai-agents';

export function CaptainAiAgentsPage() {
  const t = useT('captainai');
  const [loading, finish] = usePageLoading();
  const [tab, setTab] = useState(() => (new URLSearchParams(window.location.search).get('tab') === 'report' ? 'report' : 'agents'));
  const [status, setStatus] = useState<Minutes | null>(null);
  const [filter, setFilter] = useState<CallFilter>(ALL_CALLS);

  useEffect(() => {
    void api('GET', '/api/v1/captainai/tenant/status')
      .then((res) => {
        if (res.ok) setStatus(res.data as Minutes);
      })
      .finally(finish);
  }, []);

  return (
    <Page title={t('page.agents_title')} lede={t('page.voice_lede')} loading={loading}>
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
              { id: 'calls', label: t('tab.calls') },
              { id: 'report', label: t('tab.report') },
              { id: 'callers', label: t('tab.callers') },
            ]}
          />
          <TabPanel id="agents" current={tab}>
            <AgentsPanel
              onCalls={(agent) => {
                setFilter({ ...ALL_CALLS, agent });
                setTab('calls');
              }}
            />
          </TabPanel>
          <TabPanel id="calls" current={tab} className="cai-report">
            <AgentCalls filter={filter} onFilter={setFilter} />
          </TabPanel>
          <TabPanel id="report" current={tab} className="cai-report">
            <AgentReport
              status={status}
              filter={filter}
              onFilter={setFilter}
              onOpen={(f) => {
                setFilter({ ...ALL_CALLS, days: filter.days, agent: filter.agent, ...f });
                setTab('calls');
              }}
            />
          </TabPanel>
          <TabPanel id="callers" current={tab}>
            <CallersPanel />
          </TabPanel>
        </div>
      )}
    </Page>
  );
}
