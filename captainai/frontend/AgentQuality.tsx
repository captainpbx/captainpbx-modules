import { useT } from '@captaincore/i18n';
import { Badge, ColHelp, Panel, Table } from '@captaincore/ui';
import { BarChart } from './BarChart';

export const GRADES = ['good', 'fair', 'poor'] as const;
const TONE: Record<string, 'ok' | 'warn' | 'bad'> = { good: 'ok', fair: 'warn', poor: 'bad' };
const FILL: Record<string, string> = { good: 'positive', fair: 'neutral', poor: 'negative' };

export type QualityReport = {
  calls: number;
  graded: number;
  grades: Record<string, number>;
  reply: number | null;
  reply_p95: number | null;
  first: number | null;
  parts: { stt: number | null; llm: number | null; tts: number | null };
  rtt: number | null;
  jitter: number | null;
  mos: number | null;
  broken: number;
  issues: Array<{ issue: string; calls: number }>;
  by_day: Record<string, number>;
  rows: Array<{ agent: string; vendor: string; model: string; calls: number; reply: number | null; first: number | null; mos: number | null; good_pct: number | null }>;
};

export type ShortQuality = { grade: string; issues: string[]; reply: number | null };

type Measured = Record<string, unknown> & { line?: { mos_x100: number; jitter_ms: number; lost_x100: number; rtt_ms: number }; warnings?: string[]; error?: string };

const sec = (n: number | null | undefined): string => (n === null || n === undefined ? '—' : `${(n / 1000).toFixed(1)} s`);
const ms = (n: number | null | undefined): string => (n === null || n === undefined ? '—' : `${n} ms`);
const mos = (n: number | null | undefined): string => (n ? (n / 100).toFixed(2) : '—');

export function QualityBadge({ quality }: { quality: ShortQuality }) {
  const t = useT('captainai');
  if (!quality.grade) return <>—</>;
  return (
    <>
      <Badge tone={TONE[quality.grade] ?? 'ok'}>{t(`quality.${quality.grade}`)}</Badge>
      {quality.reply !== null ? <div className="cai-usage-id">{t('quality.reply_n', { n: sec(quality.reply) })}</div> : null}
    </>
  );
}

function Kpis({ items }: { items: Array<[string, string]> }) {
  const t = useT('captainai');
  return (
    <div className="cai-kpis">
      {items.map(([key, value]) => (
        <div key={key} className="cai-kpi">
          <div className="cai-kpi__label">
            <ColHelp label={t(`quality.${key}`)} help={t(`help.quality.${key}`)} />
          </div>
          <div className="cai-kpi__value">{value}</div>
        </div>
      ))}
    </div>
  );
}

/** How fast and how clean the calls of the chosen period were. */
export function QualityPanel({ report, days, dayLabel, grade, onGrade }: {
  report: QualityReport;
  days: string[];
  dayLabel: (d: string) => string;
  grade: string;
  onGrade: (g: string | null) => void;
}) {
  const t = useT('captainai');
  if (report.graded === 0) {
    return (
      <Panel title={t('quality.title')}>
        <p className="cai-hint">{t('quality.none')}</p>
      </Panel>
    );
  }
  const parts = (['stt', 'llm', 'tts'] as const).filter((k) => report.parts[k] !== null);
  const top = Math.max(1, ...Object.values(report.by_day));
  return (
    <Panel title={t('quality.title')}>
      <p className="cai-hint">{t('quality.hint', { n: report.graded, all: report.calls })}</p>
      <Kpis
        items={[
          ['good_share', `${Math.round(((report.grades.good ?? 0) / report.graded) * 100)}%`],
          ['reply', sec(report.reply)],
          ['reply_p95', sec(report.reply_p95)],
          ['first', sec(report.first)],
          ['mos', mos(report.mos)],
          ['rtt', ms(report.rtt)],
          ['jitter', ms(report.jitter)],
          ['broken', String(report.broken)],
        ]}
      />
      <div className="cai-charts cai-calls">
        <section className="cai-chart cai-chart--wide">
          <header className="cai-chart__head">
            <ColHelp label={t('quality.by_day')} help={t('help.quality.by_day')} />
          </header>
          <div className="cai-days" role="img" aria-label={t('quality.by_day_text', { max: sec(top) })}>
            {days.map((d) => {
              const n = report.by_day[d];
              return <span key={d} className="cai-days__bar" title={`${dayLabel(d)}: ${sec(n)}`} style={{ height: n ? `${Math.max(4, (n / top) * 100)}%` : '1px' }} />;
            })}
          </div>
          <div className="cai-days__ends">
            <span>{dayLabel(days[0])}</span>
            <span>{dayLabel(days[days.length - 1])}</span>
          </div>
        </section>
        <BarChart
          title={t('quality.by_grade')}
          help={t('help.quality.by_grade')}
          items={GRADES.map((g) => ({ key: g, label: t(`quality.${g}`), value: report.grades[g] ?? 0 }))}
          activeKey={grade || null}
          onSelect={onGrade}
          toneFor={(g) => FILL[g] ?? 'default'}
        />
        {report.issues.length > 0 ? (
          <BarChart
            title={t('quality.issues')}
            help={t('help.quality.issues')}
            items={report.issues.slice(0, 6).map((x) => ({ key: x.issue, label: t(`issue.${x.issue}`), value: x.calls }))}
          />
        ) : null}
        {parts.length > 0 ? (
          <BarChart title={t('quality.parts')} help={t('help.quality.parts')} items={parts.map((k) => ({ key: k, label: t(`quality.${k}`), value: report.parts[k] ?? 0 }))} />
        ) : null}
      </div>
      <Table
        columns={[
          { key: 'agent', header: <ColHelp label={t('agent.name')} help={t('help.agent.name')} /> },
          { key: 'vendor', header: <ColHelp label={t('quality.vendor')} help={t('help.quality.vendor')} /> },
          { key: 'calls', header: <ColHelp label={t('calls.count')} help={t('help.calls.count')} /> },
          { key: 'good', header: <ColHelp label={t('quality.good_share')} help={t('help.quality.good_share')} /> },
          { key: 'reply', header: <ColHelp label={t('quality.reply')} help={t('help.quality.reply')} /> },
          { key: 'first', header: <ColHelp label={t('quality.first')} help={t('help.quality.first')} /> },
          { key: 'mos', header: <ColHelp label={t('quality.mos')} help={t('help.quality.mos')} /> },
        ]}
        rows={report.rows.map((r, i) => ({
          key: String(i),
          agent: r.agent,
          vendor: [r.vendor, r.model].filter(Boolean).join(' · '),
          calls: r.calls,
          good: r.good_pct === null ? '—' : `${r.good_pct}%`,
          reply: sec(r.reply),
          first: sec(r.first),
          mos: mos(r.mos),
        }))}
      />
    </Panel>
  );
}

/** Everything measured on one call. */
export function QualityDetails({ quality, measured }: { quality: ShortQuality; measured: Measured | null }) {
  const t = useT('captainai');
  if (!measured) return <p className="cai-hint">{quality.grade ? t('issue.ai_failed') : t('quality.not_measured')}</p>;
  const n = (k: string): number | null => (typeof measured[k] === 'number' ? (measured[k] as number) : null);
  const pct = (v: number | null, d = 1): string => (v === null ? '—' : `${(v / d).toFixed(d > 1 ? 1 : 0)}%`);
  const codes = [...(measured.warnings ?? []), measured.error ?? ''].filter(Boolean);
  return (
    <>
      <p>
        {quality.grade ? <Badge tone={TONE[quality.grade] ?? 'ok'}>{t(`quality.${quality.grade}`)}</Badge> : null} {quality.issues.map((i) => t(`issue.${i}`)).join(', ')}
      </p>
      <h4>{t('quality.speed')}</h4>
      <Kpis items={[['first', sec(n('first_ms'))], ['reply', sec(n('reply_ms'))], ['reply_max', sec(n('reply_max_ms'))], ['turns', String(n('turns') ?? 0)], ['stt', ms(n('stt_ms'))], ['llm', ms(n('llm_ms'))], ['tts', ms(n('tts_ms'))]]} />
      <h4>{t('quality.connection')}</h4>
      <Kpis items={[['claim', ms(n('claim_ms'))], ['ready', ms(n('ready_ms'))], ['tries', String(n('tries') ?? 0)], ['rtt', ms(n('rtt_ms'))], ['rtt_max', ms(n('rtt_max_ms'))]]} />
      <h4>{t('quality.audio')}</h4>
      <Kpis
        items={[
          ['mos', mos(measured.line?.mos_x100)],
          ['lost', measured.line ? pct(measured.line.lost_x100, 100) : '—'],
          ['line_jitter', ms(measured.line?.jitter_ms)],
          ['line_rtt', ms(measured.line?.rtt_ms)],
          ['jitter', ms(n('jitter_ms'))],
          ['received', pct(n('received_pct'))],
          ['level', n('level_db') === null ? '—' : `${n('level_db')} dB`],
          ['clipping', pct(n('clip_permille'), 10)],
          ['pauses', String(n('pauses') ?? 0)],
          ['interrupts', String(n('interrupts') ?? 0)],
          ['talk', `${sec(n('caller_talk_ms'))} / ${sec(n('agent_talk_ms'))}`],
        ]}
      />
      {codes.length > 0 ? <p className="cai-hint">{t('quality.codes', { list: codes.join(', ') })}</p> : null}
    </>
  );
}
