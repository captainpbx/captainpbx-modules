import { useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Field, Fields, Page, Panel, Tabs, TabPanel, Toggle, usePageLoading, useToast } from '@captaincore/ui';
import { PeoplePoliciesPanel } from './PeoplePoliciesPanel';
import type { Minutes } from './ReportParts';
import { TranscriptionReport } from './TranscriptionReport';
import { ALL_TRANSCRIPTS, Transcripts, type TranscriptFilter } from './Transcripts';
import './captainai.css';

export const routePath = '/captain-ai-tenant';

const PARTS = {
  calls: ['call_inbound', 'call_outbound', 'call_internal', 'call_external'],
  voicemail: ['voicemail'],
  portal: ['portal_transcripts'],
} as const;

type Switch = (typeof PARTS)[keyof typeof PARTS][number];

type Status = Minutes & { entitled: boolean; settings: Record<Switch, boolean> & { language: string } };

export function CaptainAiTenantPage() {
  const t = useT('captainai');
  const toast = useToast();
  const [loading, finish] = usePageLoading();
  const [tab, setTab] = useState('overview');
  const [status, setStatus] = useState<Status | null>(null);
  const [filter, setFilter] = useState<TranscriptFilter>(ALL_TRANSCRIPTS);

  useEffect(() => {
    void api('GET', '/api/v1/captainai/tenant/status')
      .then((res) => {
        if (res.ok) setStatus(res.data as Status);
      })
      .finally(finish);
  }, []);

  async function save(key: Switch, on: boolean): Promise<void> {
    if (!status) return;
    const res = await api('PUT', '/api/v1/captainai/tenant/settings', { ...status.settings, [key]: on });
    if (!res.ok) {
      toast.error(formatApiError(res.data, t('toast.settings_failed')));
      return;
    }
    setStatus(res.data as Status);
    toast.success(t('toast.settings_saved'));
  }

  return (
    <Page title={t('page.tenant_title')} lede={t('page.transcription_lede')} loading={loading}>
      {status === null ? (
        <Alert tone="warning">{t('page.not_entitled')}</Alert>
      ) : (
        <div className="cai-page">
          <Tabs
            aria-label={t('page.tenant_title')}
            variant="bar"
            current={tab}
            onChange={setTab}
            tabs={['overview', 'transcripts', 'people', 'settings'].map((id) => ({ id, label: t(`tab.${id}`) }))}
          />
          <TabPanel id="overview" current={tab} className="cai-report">
            <TranscriptionReport
              status={status}
              days={filter.days}
              onDays={(days) => setFilter({ ...filter, days })}
              onOpen={(f) => {
                setFilter({ ...ALL_TRANSCRIPTS, days: filter.days, ...f });
                setTab('transcripts');
              }}
            />
          </TabPanel>
          <TabPanel id="transcripts" current={tab} className="cai-report">
            <Transcripts filter={filter} onFilter={setFilter} />
          </TabPanel>
          <TabPanel id="people" current={tab}>
            <Panel title={t('panel.people')}>
              <PeoplePoliciesPanel />
            </Panel>
          </TabPanel>
          <TabPanel id="settings" current={tab} className="cai-report">
            <Alert tone="info">{t('settings.people_too')}</Alert>
            {(Object.keys(PARTS) as Array<keyof typeof PARTS>).map((part) => (
              <Panel key={part} title={t(`settings.${part}`)}>
                <Fields>
                  {PARTS[part].map((key) => (
                    <Field key={key} name={key} label={t(`label.${key}`)} help={t(`help.${key}`)}>
                      <Toggle checked={status.settings[key]} onChange={(on) => void save(key, on)} />
                    </Field>
                  ))}
                </Fields>
              </Panel>
            ))}
          </TabPanel>
        </div>
      )}
    </Page>
  );
}
