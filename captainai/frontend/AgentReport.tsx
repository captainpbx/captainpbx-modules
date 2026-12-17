import { useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, EmptyState, Spinner } from '@captaincore/ui';
import { AFTER, AgentSelect, ALL_CALLS, callsUrl, OUTCOMES, useAgentNames, type AgentReportData, type CallFilter } from './AgentCalls';
import { QualitySection } from './AgentQuality';
import { useCode } from './CallStory';
import { Allowance, Card, Change, clock, DayChart, minutes, Range, Ranking, Split, Tiles, type Minutes, type Tone } from './ReportParts';
import { UsagePanel } from './UsagePanel';

const OUTCOME_TONES: Record<string, Tone> = { finished: 'good', transfer: 'a', else: 'warn', blocked: 'off' };
const AFTER_TONES: Record<string, Tone> = { answered: 'good', voicemail: 'a', missed: 'bad', left: 'warn', waiting: 'off', unknown: 'off' };

/** How agents did, how calls sounded and what they used. Only voice agents; transcription has its own report. */
export function AgentReport({ status, filter, onFilter, onOpen }: { status: Minutes; filter: CallFilter; onFilter: (f: CallFilter) => void; onOpen: (f: Partial<CallFilter>) => void }) {
  const t = useT('captainai');
  const code = useCode();
  const [report, setReport] = useState<AgentReportData | null>(null);
  const [error, setError] = useState('');
  const names = useAgentNames(report);
  const { days, agent } = filter;

  useEffect(() => {
    let current = true;
    void api('GET', callsUrl({ ...ALL_CALLS, days, agent }, 1)).then((res) => {
      if (!current) return;
      setError(res.ok ? '' : formatApiError(res.data, t('calls.load_failed')));
      if (res.ok) setReport(res.data as AgentReportData);
    });
    return () => {
      current = false;
    };
  }, [days, agent]);

  if (!report) return error ? <Alert tone="danger">{error}</Alert> : <Spinner block />;

  const calls = OUTCOMES.reduce((n, k) => n + (report.totals[k] ?? 0), 0);
  const handled = (report.totals.transfer ?? 0) + (report.totals.finished ?? 0);
  const list = Object.keys(report.by_day);
  const after = [...AFTER, 'waiting', 'unknown'].map((k) => ({ key: k, label: t(`after.${k}`), value: report.after.results[k] ?? 0, tone: AFTER_TONES[k] })).filter((x) => x.value > 0);
  return (
    <>
      <div className="cai-bar">
        <Range value={days} onChange={(d) => onFilter({ ...filter, days: d })} />
        <AgentSelect value={agent} names={names} onChange={(id) => onFilter({ ...filter, agent: id })} />
      </div>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <Allowance minutes={status} feature="voice_agent" />
      {calls === 0 ? (
        <EmptyState title={t('calls.empty')}>{t('calls.empty_help')}</EmptyState>
      ) : (
        <>
          <Tiles
            items={[
              { label: t('calls.count'), help: t('help.calls.count'), value: calls.toLocaleString(), note: <Change now={calls} before={report.before.calls} days={report.days} /> },
              { label: t('calls.handled'), help: t('help.calls.handled'), value: `${Math.round((handled / calls) * 100)}%`, note: t('report.n_of', { n: handled, all: calls }) },
              {
                label: t('calls.reached'),
                help: t('help.calls.reached'),
                value: report.after.reached_pct === null ? '—' : `${report.after.reached_pct}%`,
                note: report.after.wait_seconds === null ? t('report.no_transfers') : t('report.wait', { time: clock(report.after.wait_seconds) }),
              },
              { label: t('report.talk'), help: t('help.report.talk'), value: minutes(report.seconds), unit: t('report.min'), note: t('report.average', { time: clock(Math.round(report.seconds / calls)) }) },
              { label: t('calls.returning'), help: t('help.calls.returning'), value: report.returning.toLocaleString(), note: t('report.n_of', { n: report.returning, all: calls }) },
            ]}
          />
          <QualitySection report={report.quality} days={list} onGrade={(grade) => onOpen({ grade })} />
          <div className="cai-cards">
            <Card title={t('calls.by_day')} help={t('help.calls.by_day')}>
              <DayChart label={t('calls.by_day')} days={list} series={[{ key: 'calls', label: t('calls.count'), tone: 'a', values: report.by_day }]} format={(n) => n.toLocaleString()} />
            </Card>
            <Card title={t('report.minutes_by_day')} help={t('help.report.minutes_by_day')}>
              <DayChart label={t('report.minutes_by_day')} days={list} series={[{ key: 'seconds', label: t('report.min'), tone: 'a', values: Object.fromEntries(list.map((d) => [d, report.seconds_by_day[d] / 60])) }]} format={(n) => n.toLocaleString(undefined, { maximumFractionDigits: 1 })} />
            </Card>
            <Card title={t('calls.by_outcome')} help={t('help.calls.by_outcome')}>
              <Split items={OUTCOMES.map((k) => ({ key: k, label: t(`outcome.${k}`), value: report.totals[k] ?? 0, tone: OUTCOME_TONES[k] }))} onOpen={(k) => onOpen({ result: `outcome:${k}` })} />
            </Card>
            <Card title={t('after.title')} help={t('help.calls.by_after')}>
              {after.length > 0 ? <Split items={after} onOpen={(k) => onOpen({ result: `after:${k}` })} /> : <p className="cai-hint">{t('report.no_transfers')}</p>}
              {report.after.rescued > 0 ? <p className="cai-hint">{t('report.rescued', { n: report.after.rescued })}</p> : null}
            </Card>
            <Card title={t('calls.by_topic')} help={t('help.calls.by_topic')}>
              <Ranking items={report.topics.map((x) => ({ key: x.topic, label: x.topic, value: x.calls }))} empty={t('report.no_topics')} onOpen={(q) => onOpen({ q })} />
            </Card>
            <Card title={t('calls.by_reason')} help={t('help.calls.by_reason')}>
              <Ranking items={report.by_reason.slice(0, 6).map((r) => ({ key: r.reason, label: code('reason', r.reason), value: r.calls }))} empty="" />
            </Card>
            {agent === '' && report.by_agent.length > 1 ? (
              <Card title={t('calls.by_agent')} help={t('help.calls.by_agent')} wide>
                <Ranking items={report.by_agent.slice(0, 6).map((a) => ({ key: a.id, label: a.name, value: a.calls, text: t('report.agent_line', { n: a.calls, min: minutes(a.seconds) }) }))} empty="" onOpen={(id) => onFilter({ ...filter, agent: id })} />
              </Card>
            ) : null}
          </div>
        </>
      )}
      <UsagePanel feature="voice_agent" />
    </>
  );
}
