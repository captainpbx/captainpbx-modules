import { useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, EmptyState, Field, Spinner } from '@captaincore/ui';
import { GRADES, QUALITY_BADGES, type QualityReport, type ShortQuality } from './AgentQuality';
import { CallDetails } from './CallDetails';
import { CallRows, ListFooter } from './CallRows';
import { useCode } from './CallStory';
import { Filters, Period, Search, type Dates } from './Filters';
import { clock, when } from './ReportParts';

export type Call = {
  id: string;
  at: string;
  agent: string;
  caller: string;
  called: string;
  urgency: string;
  caller_name: string;
  topic: string;
  summary: string;
  outcome: string;
  reason: string;
  seconds: number;
  history: number;
  quality: ShortQuality;
  after: string;
  after_why: string;
  after_wait: number | null;
};

export type AgentReportData = {
  days: number;
  totals: Record<string, number>;
  seconds: number;
  before: { calls: number; seconds: number };
  returning: number;
  quality: QualityReport;
  after: { results: Record<string, number>; reached_pct: number | null; wait_seconds: number | null; rescued: number };
  by_day: Record<string, number>;
  seconds_by_day: Record<string, number>;
  by_agent: Array<{ id: string; name: string; calls: number; seconds: number }>;
  by_reason: Array<{ reason: string; calls: number }>;
  topics: Array<{ topic: string; calls: number }>;
  total: number;
  page: number;
  per_page: number;
  rows: Call[];
};

/** result is "outcome:transfer" or "after:missed". The report sets these when a part of a chart is clicked. */
export type CallFilter = Dates & { agent: string; result: string; grade: string; q: string };

export const ALL_CALLS: CallFilter = { days: '30', from: '', to: '', agent: '', result: '', grade: '', q: '' };

export const OUTCOMES = ['finished', 'transfer', 'else', 'blocked'] as const;
export const AFTER = ['answered', 'voicemail', 'missed', 'left'] as const;

export function callsUrl(f: CallFilter, page: number, size = 25): string {
  const [kind, value = ''] = f.result.split(':');
  const query = new URLSearchParams({ days: f.days, from: f.from, to: f.to, agent: f.agent, outcome: kind === 'outcome' ? value : '', after: kind === 'after' ? value : '', grade: f.grade, q: f.q, page: String(page), per_page: String(size) });
  return `/api/v1/captainai/tenant/agents/calls?${query.toString()}`;
}

/** Keeps every agent in the choice while one is chosen, also agents that were deleted. */
export function useAgentNames(report: AgentReportData | null): Array<{ id: string; name: string }> {
  const [names, setNames] = useState<Array<{ id: string; name: string }>>([]);
  useEffect(() => {
    if (report) setNames((old) => [...report.by_agent, ...old.filter((o) => !report.by_agent.some((a) => a.id === o.id))].sort((a, b) => a.name.localeCompare(b.name)));
  }, [report]);
  return names;
}

export function AgentSelect({ value, names, onChange }: { value: string; names: Array<{ id: string; name: string }>; onChange: (id: string) => void }) {
  const t = useT('captainai');
  return (
    <Field name="calls_agent" label={t('agent.name')} help={t('help.calls.agent')}>
      <select value={value} onChange={(e) => onChange(e.target.value)}>
        <option value="">{t('calls.all_agents')}</option>
        {names.map((a) => (
          <option key={a.id} value={a.id}>
            {a.name}
          </option>
        ))}
      </select>
    </Field>
  );
}

/** Every call an agent took, newest first. */
export function AgentCalls({ filter, onFilter }: { filter: CallFilter; onFilter: (f: CallFilter) => void }) {
  const t = useT('captainai');
  const code = useCode();
  const [open, setOpen] = useState('');
  const [page, setPage] = useState(1);
  const [size, setSize] = useState(25);
  const [report, setReport] = useState<AgentReportData | null>(null);
  const [error, setError] = useState('');
  const names = useAgentNames(report);

  function change(patch: Partial<CallFilter>): void {
    setPage(1);
    onFilter({ ...filter, ...patch });
  }

  useEffect(() => {
    let current = true;
    void api('GET', callsUrl(filter, page, size)).then((res) => {
      if (!current) return;
      setError(res.ok ? '' : formatApiError(res.data, t('calls.load_failed')));
      if (res.ok) setReport(res.data as AgentReportData);
    });
    return () => {
      current = false;
    };
  }, [filter, page, size]);

  const narrowed = filter.q !== '' || filter.agent !== '' || filter.result !== '' || filter.grade !== '' || filter.from !== '' || filter.to !== '';
  return (
    <>
      <Filters active={narrowed || filter.days !== ALL_CALLS.days} onClear={() => change(ALL_CALLS)}>
        <Search value={filter.q} label={t('calls.search')} help={t('help.calls.search')} hint={t('calls.search_hint')} onChange={(q) => change({ q })} />
        <Period value={filter} onChange={({ days, from, to }) => change({ days, from, to })} />
        <AgentSelect value={filter.agent} names={names} onChange={(agent) => change({ agent })} />
        <Field name="calls_result" label={t('usage.result')} help={t('help.calls.result')}>
          <select value={filter.result} onChange={(e) => change({ result: e.target.value })}>
            <option value="">{t('usage.all')}</option>
            <optgroup label={t('calls.with_agent')}>
              {OUTCOMES.map((k) => (
                <option key={k} value={`outcome:${k}`}>
                  {t(`outcome.${k}`)}
                </option>
              ))}
            </optgroup>
            <optgroup label={t('after.title')}>
              {AFTER.map((k) => (
                <option key={k} value={`after:${k}`}>
                  {t(`after.${k}`)}
                </option>
              ))}
            </optgroup>
          </select>
        </Field>
        <Field name="calls_grade" label={t('quality.col')} help={t('help.quality.col')}>
          <select value={filter.grade} onChange={(e) => change({ grade: e.target.value })}>
            <option value="">{t('usage.all')}</option>
            {GRADES.map((g) => (
              <option key={g} value={g}>
                {t(`quality.${g}`)}
              </option>
            ))}
          </select>
        </Field>
      </Filters>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {!report ? (
        error ? null : <Spinner block />
      ) : report.rows.length === 0 ? (
        <EmptyState title={t(narrowed ? 'calls.no_match' : 'calls.empty')}>{t(narrowed ? 'transcripts.no_match_help' : 'calls.empty_help')}</EmptyState>
      ) : (
        <>
          <CallRows
            other="agent"
            onOpen={setOpen}
            rows={report.rows.map((c) => ({
              id: c.id,
              caller: c.caller_name || c.caller || t('calls.hidden'),
              number: c.caller_name ? c.caller : '',
              other: c.agent,
              topic: c.topic,
              text: c.summary || t('calls.no_summary'),
              badges: (
                <>
                  {c.urgency === 'high' ? <Badge tone="bad">{t('calls.urgent')}</Badge> : null}
                  <Badge tone={c.outcome === 'else' || c.outcome === 'blocked' ? 'warn' : 'ok'}>{c.outcome === 'else' ? code('reason', c.reason) : t(`outcome.${c.outcome}`)}</Badge>
                  {c.after ? <Badge tone={c.after === 'missed' || c.after === 'left' ? 'warn' : 'muted'}>{t(`after.${c.after}`)}</Badge> : null}
                  {c.quality.grade === 'fair' || c.quality.grade === 'poor' ? <Badge tone={QUALITY_BADGES[c.quality.grade]}>{t('quality.badge', { grade: t(`quality.${c.quality.grade}`) })}</Badge> : null}
                </>
              ),
              at: when(c.at),
              length: clock(c.seconds),
            }))}
          />
          <ListFooter
            page={report.page}
            size={size}
            total={report.total}
            onPage={setPage}
            onSize={(n) => {
              setPage(1);
              setSize(n);
            }}
          />
        </>
      )}
      {open ? <CallDetails id={open} onClose={() => setOpen('')} /> : null}
    </>
  );
}
