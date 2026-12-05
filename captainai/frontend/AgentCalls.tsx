import { useEffect, useState } from 'react';
import { api, formatApiError } from '@captaincore/api';
import { useT } from '@captaincore/i18n';
import { Alert, Badge, Button, ColHelp, Field, Fields, Pagination, Panel, Spinner, Table } from '@captaincore/ui';
import { GRADES, QualityBadge, QualityPanel, type QualityReport, type ShortQuality } from './AgentQuality';
import { BarChart } from './BarChart';
import { CallDetails } from './CallDetails';

type Call = {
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
};

type Report = {
  totals: Record<string, number>;
  seconds: number;
  returning: number;
  quality: QualityReport;
  by_day: Record<string, number>;
  by_agent: Array<{ id: string; name: string; calls: number; seconds: number }>;
  by_reason: Array<{ reason: string; calls: number }>;
  topics: Array<{ topic: string; calls: number }>;
  total: number;
  page: number;
  per_page: number;
  rows: Call[];
};

const OUTCOMES = ['transfer', 'finished', 'blocked', 'else'] as const;
const TONES: Record<string, string> = { transfer: 'call', finished: 'positive', blocked: 'negative', else: 'neutral' };

export function AgentCalls() {
  const t = useT('captainai');
  const [days, setDays] = useState('30');
  const [agent, setAgent] = useState('');
  const [outcome, setOutcome] = useState('');
  const [grade, setGrade] = useState('');
  const [q, setQ] = useState('');
  const [search, setSearch] = useState('');
  const [open, setOpen] = useState('');
  const [page, setPage] = useState(1);
  const [report, setReport] = useState<Report | null>(null);
  const [names, setNames] = useState<Array<{ id: string; name: string }>>([]);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    const timer = setTimeout(() => {
      if (search !== q) {
        setPage(1);
        setQ(search);
      }
    }, 300);
    return () => clearTimeout(timer);
  }, [search]);

  useEffect(() => {
    let current = true;
    const query = new URLSearchParams({ days, agent, outcome, grade, q, page: String(page) });
    setBusy(true);
    void api('GET', `/api/v1/captainai/tenant/agents/calls?${query.toString()}`).then((res) => {
      if (!current) return;
      setBusy(false);
      if (!res.ok) {
        setError(formatApiError(res.data, t('calls.load_failed')));
        return;
      }
      const data = res.data as Report;
      setError('');
      setReport(data);
      // Every agent stays in the list while one is chosen, also agents that were deleted.
      setNames((old) => [...data.by_agent, ...old.filter((o) => !data.by_agent.some((a) => a.id === o.id))].sort((a, b) => a.name.localeCompare(b.name)));
    });
    return () => {
      current = false;
    };
  }, [days, agent, outcome, grade, q, page]);

  function choose(set: (v: string) => void): (v: string | null) => void {
    return (v) => {
      setPage(1);
      set(v ?? '');
    };
  }

  const reason = (r: string): string => {
    const label = t(`reason.${r}`);
    return label === `reason.${r}` ? r.replace(/_/g, ' ') : label;
  };

  if (!report) return error ? <Alert tone="danger">{error}</Alert> : <Spinner block />;

  const calls = OUTCOMES.reduce((n, k) => n + (report.totals[k] ?? 0), 0);
  const handled = calls > 0 ? Math.round((((report.totals.transfer ?? 0) + (report.totals.finished ?? 0)) / calls) * 100) : 0;
  const average = calls > 0 ? Math.round(report.seconds / calls) : 0;
  const clock = (s: number): string => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
  const kpis: Array<[string, string]> = [
    ['calls.count', String(calls)],
    ['calls.handled', calls > 0 ? `${handled}%` : '—'],
    ['calls.returning', String(report.returning)],
    ['calls.minutes', (report.seconds / 60).toFixed(1)],
    ['calls.average', calls > 0 ? clock(average) : '—'],
  ];
  const daily = Object.entries(report.by_day);
  const top = Math.max(1, ...daily.map(([, n]) => n));
  const dayLabel = (d: string): string => new Date(`${d}T12:00:00Z`).toLocaleDateString(undefined, { month: 'short', day: 'numeric', timeZone: 'UTC' });

  return (
    <>
      <Panel title={t('calls.analysis')}>
        <p className="cai-hint">{t('calls.analysis_hint')}</p>
        {error ? <Alert tone="danger">{error}</Alert> : null}
        <div className="cai-filters">
          <Fields>
            <Field name="calls_days" label={t('calls.period')} help={t('help.calls.period')}>
              <select value={days} onChange={(e) => choose(setDays)(e.target.value)}>
                {['7', '30', '90'].map((n) => (
                  <option key={n} value={n}>
                    {t('calls.days', { n })}
                  </option>
                ))}
              </select>
            </Field>
            <Field name="calls_agent" label={t('agent.name')} help={t('help.calls.agent')}>
              <select value={agent} onChange={(e) => choose(setAgent)(e.target.value)}>
                <option value="">{t('usage.all')}</option>
                {names.map((a) => (
                  <option key={a.id} value={a.id}>
                    {a.name}
                  </option>
                ))}
              </select>
            </Field>
          </Fields>
        </div>
        <div className="cai-kpis">
          {kpis.map(([key, value]) => (
            <div key={key} className="cai-kpi">
              <div className="cai-kpi__label">
                <ColHelp label={t(key)} help={t(`help.${key}`)} />
              </div>
              <div className="cai-kpi__value">{value}</div>
            </div>
          ))}
        </div>
        {calls > 0 ? (
          <div className={`cai-charts cai-calls${busy ? ' is-loading' : ''}`}>
            <section className="cai-chart cai-chart--wide">
              <header className="cai-chart__head">
                <ColHelp label={t('calls.by_day')} help={t('help.calls.by_day')} />
              </header>
              <div className="cai-days" role="img" aria-label={t('calls.by_day_text', { n: calls, max: top })}>
                {daily.map(([d, n]) => (
                  <span key={d} className="cai-days__bar" title={`${dayLabel(d)}: ${n}`} style={{ height: n > 0 ? `${Math.max(4, (n / top) * 100)}%` : '1px' }} />
                ))}
              </div>
              <div className="cai-days__ends">
                <span>{dayLabel(daily[0][0])}</span>
                <span>{dayLabel(daily[daily.length - 1][0])}</span>
              </div>
            </section>
            <BarChart
              title={t('calls.by_outcome')}
              help={t('help.calls.by_outcome')}
              items={OUTCOMES.map((k) => ({ key: k, label: t(`outcome.${k}`), value: report.totals[k] ?? 0 }))}
              activeKey={outcome || null}
              onSelect={choose(setOutcome)}
              toneFor={(k) => TONES[k] ?? 'default'}
            />
            <BarChart
              title={t('calls.by_reason')}
              help={t('help.calls.by_reason')}
              items={report.by_reason.slice(0, 6).map((r) => ({ key: r.reason, label: reason(r.reason), value: r.calls }))}
            />
            <BarChart
              title={t('calls.by_agent')}
              help={t('help.calls.by_agent')}
              items={report.by_agent.slice(0, 6).map((a) => ({ key: a.id, label: a.name, value: a.calls }))}
              activeKey={agent || null}
              onSelect={choose(setAgent)}
            />
            {report.topics.length > 0 ? (
              <BarChart
                title={t('calls.by_topic')}
                help={t('help.calls.by_topic')}
                items={report.topics.map((x) => ({ key: x.topic, label: x.topic, value: x.calls }))}
              />
            ) : null}
          </div>
        ) : null}
      </Panel>

      {calls > 0 ? <QualityPanel report={report.quality} days={daily.map(([d]) => d)} dayLabel={dayLabel} grade={grade} onGrade={choose(setGrade)} /> : null}

      <Panel title={t('calls.title')}>
        <p className="cai-hint">{t('calls.hint')}</p>
        <div className="cai-filters">
          <Fields>
            <Field name="calls_search" label={t('calls.search')} help={t('help.calls.search')}>
              <input value={search} maxLength={64} onChange={(e) => setSearch(e.target.value)} />
            </Field>
          </Fields>
        </div>
        <div className="cai-template-row" role="group" aria-label={t('usage.result')}>
          {['', ...OUTCOMES].map((k) => (
            <button key={k} type="button" className={`cai-chip ax-view-ok${outcome === k ? ' is-active' : ''}`} aria-pressed={outcome === k} title={k ? t(`help.outcome.${k}`) : undefined} onClick={() => choose(setOutcome)(k)}>
              {k ? t(`outcome.${k}`) : t('usage.all')}
            </button>
          ))}
        </div>
        <div className="cai-template-row" role="group" aria-label={t('quality.title')}>
          {['', ...GRADES].map((g) => (
            <button key={g} type="button" className={`cai-chip ax-view-ok${grade === g ? ' is-active' : ''}`} aria-pressed={grade === g} onClick={() => choose(setGrade)(g)}>
              {g ? t(`quality.${g}`) : t('quality.any')}
            </button>
          ))}
        </div>
        <Table
          columns={[
            { key: 'at', header: <ColHelp label={t('col.when')} help={t('help.calls.when')} /> },
            { key: 'agent', header: <ColHelp label={t('agent.name')} help={t('help.agent.name')} /> },
            { key: 'caller', header: <ColHelp label={t('party.caller')} help={t('help.calls.caller')} /> },
            { key: 'summary', header: <ColHelp label={t('label.summary')} help={t('help.calls.summary')} /> },
            { key: 'outcome', header: <ColHelp label={t('usage.result')} help={t('help.calls.outcome')} /> },
            { key: 'quality', header: <ColHelp label={t('quality.col')} help={t('help.quality.col')} /> },
            { key: 'time', header: <ColHelp label={t('calls.time')} help={t('help.calls.time')} /> },
            { key: 'actions', header: '' },
          ]}
          rows={report.rows.map((c) => ({
            key: c.id,
            at: new Date(`${c.at.slice(0, 19).replace(' ', 'T')}Z`).toLocaleString(),
            agent: c.agent,
            caller: (
              <>
                {[c.caller_name, c.caller].filter(Boolean).join(' · ') || t('calls.hidden')}
                {c.history > 0 ? <div className="cai-usage-id">{t('calls.history_n', { n: c.history })}</div> : null}
                {c.called ? <div className="cai-usage-id">{t('calls.called_n', { n: c.called })}</div> : null}
              </>
            ),
            summary: (
              <>
                {c.urgency === 'high' ? <Badge tone="warn">{t('calls.urgent')}</Badge> : null}
                {c.topic ? <strong>{c.topic}</strong> : null}
                <div className="cai-call-summary">{c.summary || '—'}</div>
              </>
            ),
            outcome: (
              <>
                <Badge tone={c.outcome === 'else' || c.outcome === 'blocked' ? 'warn' : 'ok'}>{t(`outcome.${c.outcome}`)}</Badge>
                <div className="cai-usage-id">{reason(c.reason)}</div>
              </>
            ),
            quality: <QualityBadge quality={c.quality} />,
            time: clock(c.seconds),
            actions: (
              <Button variant="ghost" viewOk onClick={() => setOpen(c.id)}>
                {t('calls.open')}
              </Button>
            ),
          }))}
          empty={report.rows.length === 0 ? t('calls.empty') : undefined}
        />
        {report.total > report.per_page ? (
          <Pagination page={report.page} perPage={report.per_page} total={report.total} pageCount={Math.ceil(report.total / report.per_page)} onPage={setPage} />
        ) : null}
      </Panel>
      {open ? <CallDetails id={open} onClose={() => setOpen('')} /> : null}
    </>
  );
}
