import { useT } from '@captaincore/i18n';
import { Alert, Badge, ColHelp, Table } from '@captaincore/ui';
import { Card, DayChart, Ranking, Split, Tiles, type Tile, type Tone } from './ReportParts';

export const GRADES = ['good', 'fair', 'poor'] as const;
export const QUALITY_BADGES: Record<string, 'ok' | 'warn' | 'bad'> = { good: 'ok', fair: 'warn', poor: 'bad' };
const FILL: Record<string, Tone> = { good: 'good', fair: 'warn', poor: 'bad' };

/** A check behind the grade; the limits come from the server, so the texts cannot differ from what is done. */
type Rule = { issue: string; number: string; fair: number | null; poor: number | null; below: boolean };

export type QualityReport = {
  rules: Rule[];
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

type Measured = Record<string, unknown> & { line?: { mos_x100: number; jitter_ms: number; lost_x100: number; rtt_ms: number }; warnings?: string[]; error?: string; rules: Rule[] };

const sec = (n: number | null | undefined): string => (n === null || n === undefined ? '—' : `${(n / 1000).toFixed(1)} s`);
const ms = (n: number | null | undefined): string => (n === null || n === undefined ? '—' : `${n} ms`);
const mos = (n: number | null | undefined): string => (n ? (n / 100).toFixed(2) : '—');

/** A measured number the way people read it: 1.8 s, 300 ms, 4.00, 1%. The unit stays on the same line. */
function amount(number: string, n: number): string {
  if (number === 'mos') return mos(n);
  if (number === 'level_db') return `${n}\u00a0dB`;
  if (number === 'clip_permille') return `${n / 10}%`;
  if (['reply_ms', 'reply_p95_ms', 'first_ms'].includes(number)) return sec(n).replace(' ', '\u00a0');
  return number.endsWith('_ms') ? ms(n).replace(' ', '\u00a0') : String(n);
}

function gradeOf(rule: Rule, n: number): string {
  const over = (limit: number | null): boolean => limit !== null && (rule.below ? n < limit : n >= limit);
  return over(rule.poor) ? 'poor' : over(rule.fair) ? 'fair' : 'good';
}

/** A tile note that says how good a number is and why. */
function useVerdict(rules: Rule[]) {
  const t = useT('captainai');
  return (number: string, n: number | null | undefined): Tile['note'] => {
    const rule = rules.find((r) => r.number === number);
    if (!rule || rule.fair === null || n === null || n === undefined || (number === 'mos' && n === 0)) return undefined;
    const grade = gradeOf(rule, n);
    return (
      <>
        <Badge tone={QUALITY_BADGES[grade]}>{t(`quality.${grade}`)}</Badge> {t(rule.below ? 'rules.good_from' : 'rules.good_under', { n: amount(number, rule.fair) })}
      </>
    );
  };
}

/** Every check behind Good, Fair and Poor, with its limits and, for one call, what was measured. */
function QualityRules({ rules, value }: { rules: Rule[]; value?: (number: string) => number | null }) {
  const t = useT('captainai');
  const limit = (r: Rule, n: number | null): string => (n === null ? '—' : t(r.below ? 'rules.below' : 'rules.from', { n: amount(r.number, n) }));
  return (
    <details className="cai-call__more cai-rules">
      <summary>
        <strong>{t('rules.title')}</strong>
        <span>{t('rules.hint')}</span>
      </summary>
      <ul className="cai-outcomes">
        {['worst', 'failed', 'not', 'latency'].map((k) => (
          <li key={k}>{t(`rules.about_${k}`)}</li>
        ))}
      </ul>
      <Table
        columns={[
          { key: 'check', header: t('rules.check') },
          ...(value ? [{ key: 'now', header: t('rules.now') }] : []),
          { key: 'good', header: t('quality.good') },
          { key: 'fair', header: t('quality.fair') },
          { key: 'poor', header: t('quality.poor') },
        ]}
        rows={rules.map((r) => {
          const n = value?.(r.number) ?? null;
          return {
            key: r.issue,
            check: (
              <span className="cai-rule">
                <strong>{t(`rule.${r.issue}`)}</strong>
                <span>{t(`help.rule.${r.issue}`)}</span>
              </span>
            ),
            now: n === null ? t('rules.unknown') : <Badge tone={QUALITY_BADGES[gradeOf(r, n)]}>{amount(r.number, n)}</Badge>,
            good: r.fair === null ? '—' : t(r.below ? 'rules.from' : 'rules.below', { n: amount(r.number, r.fair) }),
            fair: limit(r, r.fair),
            poor: limit(r, r.poor),
          };
        })}
      />
    </details>
  );
}

function Kpis({ items }: { items: Array<[string, string, Tile['note']?]> }) {
  const t = useT('captainai');
  return <Tiles items={items.map(([key, value, note]) => ({ label: t(`quality.${key}`), help: t(`help.quality.${key}`), value, note }))} />;
}

/** How fast and how clean the calls of the chosen period were. The numbers for technicians are folded away. */
export function QualitySection({ report, days, onGrade }: { report: QualityReport; days: string[]; onGrade: (g: string) => void }) {
  const t = useT('captainai');
  const verdict = useVerdict(report.rules);
  if (report.graded === 0) return <p className="cai-hint">{t('quality.none')}</p>;
  const parts = (['stt', 'llm', 'tts'] as const).filter((k) => report.parts[k] !== null);
  return (
    <section className="cai-part-report">
      <header>
        <h2>{t('quality.heading')}</h2>
        <p className="cai-hint">{t('quality.hint', { n: report.graded, all: report.calls })}</p>
      </header>
      <Kpis
        items={[
          ['reply', sec(report.reply), verdict('reply_ms', report.reply)],
          ['reply_p95', sec(report.reply_p95), verdict('reply_ms', report.reply_p95)],
          ['first', sec(report.first), verdict('first_ms', report.first)],
          ['good_share', `${Math.round(((report.grades.good ?? 0) / report.graded) * 100)}%`, t('report.n_of', { n: report.grades.good ?? 0, all: report.graded })],
          ['mos', mos(report.mos), verdict('mos', report.mos)],
        ]}
      />
      <div className="cai-cards">
        <Card title={t('quality.by_day')} help={t('help.quality.by_day')}>
          <DayChart label={t('quality.by_day')} days={days} series={[{ key: 'reply', label: t('quality.reply'), tone: 'a', values: Object.fromEntries(days.map((d) => [d, report.by_day[d] ? report.by_day[d] / 1000 : null])) }]} format={(n) => `${n.toLocaleString(undefined, { maximumFractionDigits: 1 })} s`} />
        </Card>
        <Card title={t('quality.by_grade')} help={t('help.quality.by_grade')}>
          <Split items={GRADES.map((g) => ({ key: g, label: t(`quality.${g}`), value: report.grades[g] ?? 0, tone: FILL[g] }))} onOpen={onGrade} />
        </Card>
        <Card title={t('quality.issues')} help={t('help.quality.issues')}>
          <Ranking items={report.issues.slice(0, 6).map((x) => ({ key: x.issue, label: t(`issue.${x.issue}`), value: x.calls }))} empty={t('quality.no_issues')} />
        </Card>
        {parts.length > 0 ? (
          <Card title={t('quality.parts')} help={t('help.quality.parts')}>
            <Ranking items={parts.map((k) => ({ key: k, label: t(`quality.${k}`), value: report.parts[k] ?? 0, text: ms(report.parts[k]) }))} empty="" />
          </Card>
        ) : null}
      </div>
      <QualityRules rules={report.rules} />
      <details className="cai-call__more">
        <summary>
          <strong>{t('quality.more')}</strong>
          <span>{t('quality.more_hint')}</span>
        </summary>
        <Kpis
          items={[
            ['rtt', ms(report.rtt), verdict('rtt_ms', report.rtt)],
            ['jitter', ms(report.jitter), verdict('jitter_ms', report.jitter)],
            ['broken', String(report.broken)],
          ]}
        />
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
      </details>
    </section>
  );
}

/** Everything measured on one call. */
export function QualityDetails({ quality, measured }: { quality: ShortQuality; measured: Measured | null }) {
  const t = useT('captainai');
  const verdict = useVerdict(measured?.rules ?? []);
  if (!measured) return <p className="cai-hint">{quality.grade ? t('issue.ai_failed') : t('quality.not_measured')}</p>;
  const n = (k: string): number | null => (typeof measured[k] === 'number' ? (measured[k] as number) : null);
  const pct = (v: number | null, d = 1): string => (v === null ? '—' : `${(v / d).toFixed(d > 1 ? 1 : 0)}%`);
  const value = (k: string): number | null => (k === 'mos' ? measured.line?.mos_x100 || null : n(k));
  const why = quality.issues.map((issue) => {
    const rule = measured.rules.find((r) => r.issue === issue);
    const v = rule ? value(rule.number) : null;
    return rule && rule.fair !== null && v !== null && gradeOf(rule, v) !== 'good'
      ? `${t(`issue.${issue}`)}: ${amount(rule.number, v)} (${t(rule.below ? 'rules.good_from' : 'rules.good_under', { n: amount(rule.number, rule.fair) })})`
      : t(`issue.${issue}`);
  });
  const codes = [...(measured.warnings ?? []), measured.error ?? ''].filter(Boolean);
  return (
    <>
      {quality.grade ? (
        <Alert tone={quality.grade === 'good' ? 'success' : quality.grade === 'fair' ? 'warning' : 'danger'}>
          <strong>{t(`quality.${quality.grade}`)}.</strong> {why.length > 0 ? why.join('; ') : t('rules.all_good')}
        </Alert>
      ) : null}
      <h4>{t('quality.speed')}</h4>
      <Kpis items={[['reply', sec(n('reply_ms')), verdict('reply_ms', n('reply_ms'))], ['first', sec(n('first_ms')), verdict('first_ms', n('first_ms'))], ['reply_max', sec(n('reply_max_ms'))], ['turns', String(n('turns') ?? 0)], ...(['stt', 'llm', 'tts'] as const).filter((k) => n(`${k}_ms`) !== null).map((k): [string, string] => [k, ms(n(`${k}_ms`))])]} />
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
      <QualityRules rules={measured.rules} value={value} />
      {codes.length > 0 ? <p className="cai-hint">{t('quality.codes', { list: codes.join(', ') })}</p> : null}
    </>
  );
}
